<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Http\AdminLoggingMiddleware;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Admin\Tests\Support\RecordingLoggerChannelFactory;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\IssuedOneTimeLoginToken;
use PhrameCms\User\Model\OneTimeLoginPurpose;
use PhrameCms\User\Model\OneTimeLoginToken;
use PhrameCms\User\Model\RedeemedOneTimeLogin;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use SensitiveParameter;

final class AdminLoggingIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private Psr17Factory $psr17;
    private RecordingLoggerChannelFactory $loggerFactory;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->loggerFactory = new RecordingLoggerChannelFactory();
        $loggerFactory = $this->loggerFactory;

        $testSupportModule = new class ($loggerFactory) implements ModuleInterface {
            public function __construct(private readonly RecordingLoggerChannelFactory $loggerFactory) {}

            public function name(): string
            {
                return 'test.admin_logging_support';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $loggerFactory = $this->loggerFactory;
                $builder->singleton(
                    RecordingLoggerChannelFactory::class,
                    static fn(): RecordingLoggerChannelFactory => $loggerFactory,
                );
                $builder->alias(LoggerChannelFactoryInterface::class, RecordingLoggerChannelFactory::class);

                $builder->singleton(
                    'test.admin_logging_support.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $routes->add(AdminRoute::get(
                                name: 'test.admin.boom_controller',
                                path: '/admin/test-boom-controller',
                                handler: static function (ServerRequestInterface $request): ResponseInterface {
                                    throw new RuntimeException('Simulated unhandled admin controller crash.');
                                },
                            ));

                            $routes->add(AdminRoute::get(
                                name: 'test.admin.boom_template',
                                path: '/admin/test-boom-template',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(AdminResponderInterface::class);
                                    if (!$responder instanceof AdminResponderInterface) {
                                        throw new RuntimeException('Responder missing.');
                                    }

                                    return $responder->renderPage(
                                        $request,
                                        'definitely_missing_template.html.twig',
                                        'Broken Template',
                                    );
                                },
                            ));
                        }
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $testSupportModule,
        ]);
        $this->kernel->boot();

        $httpKernel = $this->kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->httpKernel = $httpKernel;

        $this->seedUsersAndRoles();
    }

    public function testAdminModuleWiresAdminLoggingMiddlewareIntoContainer(): void
    {
        self::assertInstanceOf(
            AdminLoggingMiddleware::class,
            $this->kernel->container()->get(AdminLoggingMiddleware::class),
        );
    }

    public function testLoginCsrfMismatchLogsWarningOnAdminChannelWithoutLeakingTokens(): void
    {
        $getLogin = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $getLogin->getStatusCode());

        $cookieToken = self::extractCookieValue(
            $getLogin->getHeaderLine('Set-Cookie'),
            CsrfMiddleware::DEFAULT_COOKIE_NAME,
        );
        $wrongToken = 'wrong-submitted-login-csrf-token-secret';

        $this->loggerFactory->clear();
        $postLogin = $this->httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $cookieToken])
                ->withParsedBody([
                    '_csrf' => $wrongToken,
                    'username' => 'admin',
                    'password' => 'admin-password',
                ]),
        );

        self::assertSame(403, $postLogin->getStatusCode());
        self::assertStringContainsString('Invalid or missing CSRF token.', (string) $postLogin->getBody());

        $adminLogs = $this->loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $adminLogs);
        self::assertSame('warning', $adminLogs[0]['level']);
        self::assertSame('Admin CSRF validation rejected.', $adminLogs[0]['message']);
        self::assertSame(
            [
                'http_method' => 'POST',
                'http_path' => '/admin/login',
                'route' => 'admin.login.submit',
            ],
            $adminLogs[0]['context'],
        );

        $serialized = json_encode($adminLogs[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($cookieToken, $serialized);
        self::assertStringNotContainsString($wrongToken, $serialized);

        // Browser HTML CSRF rejection also emits a single warning without leaking tokens
        $this->loggerFactory->clear();
        $browserPostLogin = $this->httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/login')
                ->withHeader('Accept', 'text/html,application/xhtml+xml,*/*;q=0.8')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $cookieToken])
                ->withParsedBody([
                    '_csrf' => $wrongToken,
                    'username' => 'admin',
                    'password' => 'admin-password',
                ]),
        );

        self::assertSame(403, $browserPostLogin->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $browserPostLogin->getHeaderLine('Content-Type'));
        $browserLogs = $this->loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $browserLogs);
        self::assertSame('warning', $browserLogs[0]['level']);
        self::assertSame('Admin CSRF validation rejected.', $browserLogs[0]['message']);
        $serializedBrowser = json_encode($browserLogs[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($cookieToken, $serializedBrowser);
        self::assertStringNotContainsString($wrongToken, $serializedBrowser);
    }

    public function testAuthenticatedSessionCsrfMismatchLogsWarningWithoutLeakingSessionCookieOrCsrf(): void
    {
        [$sessionCookie, $validCsrf] = $this->login('admin', 'admin-password');
        $wrongCsrf = 'forged-session-csrf-token-secret';

        $this->loggerFactory->clear();
        $response = $this->httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/roles/create')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
                ->withParsedBody([
                    '_csrf' => $wrongCsrf,
                    'name' => 'should_not_create',
                    'label' => 'Should Not Create',
                ]),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Invalid or missing CSRF token.', (string) $response->getBody());

        $adminLogs = $this->loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $adminLogs);
        self::assertSame('warning', $adminLogs[0]['level']);
        self::assertSame('Admin CSRF validation rejected.', $adminLogs[0]['message']);
        self::assertSame(
            [
                'http_method' => 'POST',
                'http_path' => '/admin/roles/create',
                'route' => 'admin.roles.create',
            ],
            $adminLogs[0]['context'],
        );

        $serialized = json_encode($adminLogs[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($sessionCookie, $serialized);
        self::assertStringNotContainsString($validCsrf, $serialized);
        self::assertStringNotContainsString($wrongCsrf, $serialized);
    }

    public function testRbacForbiddenHtmlResponseDoesNotLogCsrfWarning(): void
    {
        [$limitedCookie, $limitedCsrf] = $this->login('limited', 'limited-password');

        $this->loggerFactory->clear();
        $response = $this->httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/roles/create')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $limitedCookie])
                ->withParsedBody([
                    '_csrf' => $limitedCsrf,
                    'name' => 'unauthorized_role',
                    'label' => 'Unauthorized Role',
                ]),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->loggerFactory->recordsForChannel('admin'));
    }

    public function testUnhandledAdminControllerExceptionLogsErrorOnAdminChannel(): void
    {
        [$sessionCookie] = $this->login('admin', 'admin-password');

        $this->loggerFactory->clear();
        $response = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/test-boom-controller')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );

        self::assertSame(500, $response->getStatusCode());

        $adminLogs = $this->loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $adminLogs);
        self::assertSame('error', $adminLogs[0]['level']);
        self::assertSame('Unhandled exception in admin controller.', $adminLogs[0]['message']);
        self::assertInstanceOf(RuntimeException::class, $adminLogs[0]['context']['exception'] ?? null);
        self::assertSame('Simulated unhandled admin controller crash.', $adminLogs[0]['context']['exception']->getMessage());
        self::assertSame('GET', $adminLogs[0]['context']['http_method'] ?? null);
        self::assertSame('/admin/test-boom-controller', $adminLogs[0]['context']['http_path'] ?? null);
        self::assertSame('test.admin.boom_controller', $adminLogs[0]['context']['route'] ?? null);
        self::assertSame('test.admin.boom_controller', $adminLogs[0]['context']['controller'] ?? null);
    }

    public function testAdminTwigTemplateExceptionLogsSingleErrorOnAdminChannelWithoutSecrets(): void
    {
        [$sessionCookie, $csrfToken] = $this->login('admin', 'admin-password');

        $this->loggerFactory->clear();
        $response = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/test-boom-template')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );

        self::assertSame(500, $response->getStatusCode());

        $adminLogs = $this->loggerFactory->recordsForChannel('admin');
        // Must log exactly once (AdminResponder logs with template identifier; middleware must not duplicate)
        self::assertCount(1, $adminLogs);
        self::assertSame('error', $adminLogs[0]['level']);
        self::assertSame('Failed to render admin template.', $adminLogs[0]['message']);
        self::assertInstanceOf(TemplateException::class, $adminLogs[0]['context']['exception'] ?? null);
        self::assertSame('definitely_missing_template.html.twig', $adminLogs[0]['context']['template'] ?? null);
        self::assertSame('/admin/test-boom-template', $adminLogs[0]['context']['http_path'] ?? null);
        self::assertSame('test.admin.boom_template', $adminLogs[0]['context']['route'] ?? null);

        $safeFields = json_encode([
            'message' => $adminLogs[0]['message'],
            'template' => $adminLogs[0]['context']['template'] ?? null,
            'http_path' => $adminLogs[0]['context']['http_path'] ?? null,
            'route' => $adminLogs[0]['context']['route'] ?? null,
            'keys' => array_keys($adminLogs[0]['context']),
        ], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($sessionCookie, $safeFields);
        self::assertStringNotContainsString($csrfToken, $safeFields);
    }

    public function testOneTimeLoginUnhandledControllerExceptionRedactsTokenInAdminLogContext(): void
    {
        $secretToken = 'phm_otl_integration_secret_controller_777';
        $loggerFactory = new RecordingLoggerChannelFactory();

        $throwingOneTimeManager = new class implements OneTimeLoginManagerInterface {
            public function issue(
                string $userId,
                OneTimeLoginPurpose $purpose = OneTimeLoginPurpose::Login,
                int $ttlSeconds = 900,
                ?string $redirectPath = null,
            ): IssuedOneTimeLoginToken {
                throw new RuntimeException('Not implemented.');
            }

            public function peek(#[SensitiveParameter] string $plaintextToken): OneTimeLoginToken
            {
                throw new RuntimeException('Simulated token store failure.');
            }

            public function redeem(
                #[SensitiveParameter]
                string $plaintextToken,
                int $sessionTtlSeconds = 3600,
            ): RedeemedOneTimeLogin {
                throw new RuntimeException('Not implemented.');
            }

            public function revokeAllForUser(string $userId, ?OneTimeLoginPurpose $purpose = null): void {}

            public function purgeExpired(): int
            {
                return 0;
            }
        };

        $supportModule = new class ($loggerFactory, $throwingOneTimeManager) implements ModuleInterface {
            public function __construct(
                private readonly RecordingLoggerChannelFactory $loggerFactory,
                private readonly OneTimeLoginManagerInterface $oneTimeLoginManager,
            ) {}

            public function name(): string
            {
                return 'test.one_time_logging_controller_boom';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $loggerFactory = $this->loggerFactory;
                $oneTimeLoginManager = $this->oneTimeLoginManager;

                $builder->singleton(
                    RecordingLoggerChannelFactory::class,
                    static fn(): RecordingLoggerChannelFactory => $loggerFactory,
                );
                $builder->alias(LoggerChannelFactoryInterface::class, RecordingLoggerChannelFactory::class);
                $builder->singleton(
                    OneTimeLoginManagerInterface::class,
                    static fn(): OneTimeLoginManagerInterface => $oneTimeLoginManager,
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $supportModule,
        ]);
        $kernel->boot();

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $response = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $secretToken),
        );

        self::assertSame(500, $response->getStatusCode());

        $adminLogs = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $adminLogs);
        self::assertSame('error', $adminLogs[0]['level']);
        self::assertSame('Unhandled exception in admin controller.', $adminLogs[0]['message']);
        self::assertSame('GET', $adminLogs[0]['context']['http_method'] ?? null);
        self::assertSame('/admin/login/one-time/{token}', $adminLogs[0]['context']['http_path'] ?? null);
        self::assertSame('admin.login.one_time.form', $adminLogs[0]['context']['route'] ?? null);

        $serializedContext = json_encode([
            'message' => $adminLogs[0]['message'],
            'http_method' => $adminLogs[0]['context']['http_method'] ?? null,
            'http_path' => $adminLogs[0]['context']['http_path'] ?? null,
            'route' => $adminLogs[0]['context']['route'] ?? null,
            'controller' => $adminLogs[0]['context']['controller'] ?? null,
        ], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secretToken, $serializedContext);
    }

    public function testOneTimeLoginTwigTemplateExceptionNeverEmitsTokenInAdminLogContext(): void
    {
        $secretToken = 'phm_otl_integration_secret_twig_888';
        $loggerFactory = new RecordingLoggerChannelFactory();
        $overrideDir = sys_get_temp_dir() . '/phrame_admin_otl_log_' . bin2hex(random_bytes(8));
        mkdir($overrideDir, 0o777, true);
        file_put_contents($overrideDir . '/login_one_time.html.twig', '{{ undefined_variable_triggers_twig_error }}');

        try {
            $supportModule = new class ($loggerFactory) implements ModuleInterface {
                public function __construct(private readonly RecordingLoggerChannelFactory $loggerFactory) {}

                public function name(): string
                {
                    return 'test.one_time_logging_twig_boom';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $loggerFactory = $this->loggerFactory;
                    $builder->singleton(
                        RecordingLoggerChannelFactory::class,
                        static fn(): RecordingLoggerChannelFactory => $loggerFactory,
                    );
                    $builder->alias(LoggerChannelFactoryInterface::class, RecordingLoggerChannelFactory::class);
                }

                public function boot(ContainerInterface $container): void {}
            };

            $kernel = new Kernel([
                new DatabaseModule('memory'),
                new ConfigModule(),
                new RoutingModule(),
                new UserModule(),
                new EntityModule(),
                new ThemeModule(),
                new FormModule(),
                new AdminModule(templateOverridePaths: [$overrideDir]),
                $supportModule,
            ]);
            $kernel->boot();

            $httpKernel = $kernel->container()->get(HttpKernel::class);
            self::assertInstanceOf(HttpKernel::class, $httpKernel);

            $response = $httpKernel->handle(
                $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $secretToken),
            );

            self::assertSame(500, $response->getStatusCode());

            $adminLogs = $loggerFactory->recordsForChannel('admin');
            self::assertCount(1, $adminLogs);
            self::assertSame('error', $adminLogs[0]['level']);
            self::assertSame('Failed to render admin template.', $adminLogs[0]['message']);
            self::assertInstanceOf(TemplateException::class, $adminLogs[0]['context']['exception'] ?? null);
            self::assertSame('login_one_time.html.twig', $adminLogs[0]['context']['template'] ?? null);

            $serialized = json_encode([
                'message' => $adminLogs[0]['message'],
                'template' => $adminLogs[0]['context']['template'] ?? null,
                'http_path' => $adminLogs[0]['context']['http_path'] ?? null,
                'route' => $adminLogs[0]['context']['route'] ?? null,
                'exception_message' => $adminLogs[0]['context']['exception']->getMessage(),
                'keys' => array_keys($adminLogs[0]['context']),
            ], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($secretToken, $serialized);
        } finally {
            @unlink($overrideDir . '/login_one_time.html.twig');
            @rmdir($overrideDir);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username, string $password): array
    {
        $getLogin = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $getLogin->getStatusCode());

        $loginCsrf = self::extractCookieValue(
            $getLogin->getHeaderLine('Set-Cookie'),
            CsrfMiddleware::DEFAULT_COOKIE_NAME,
        );

        $postLogin = $this->httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrf])
                ->withParsedBody([
                    '_csrf' => $loginCsrf,
                    'username' => $username,
                    'password' => $password,
                ]),
        );
        self::assertSame(302, $postLogin->getStatusCode());

        $sessionCookie = self::extractCookieValue(
            implode("\n", $postLogin->getHeader('Set-Cookie')),
            SessionCookie::DEFAULT_NAME,
        );

        $dashboard = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );
        self::assertSame(200, $dashboard->getStatusCode());

        $matched = preg_match('/name="_csrf" value="([^"]+)"/', (string) $dashboard->getBody(), $matches);
        self::assertSame(1, $matched);

        return [$sessionCookie, $matches[1]];
    }

    private static function extractCookieValue(string $setCookieHeader, string $cookieName): string
    {
        $matched = preg_match('/(?:^|\n)' . preg_quote($cookieName, '/') . '=([^;]+)/', $setCookieHeader, $matches);
        self::assertSame(1, $matched, sprintf('Cookie "%s" not found in Set-Cookie header.', $cookieName));

        return $matches[1];
    }

    private function seedUsersAndRoles(): void
    {
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $now = new DateTimeImmutable('2026-12-13T10:00:00Z', new DateTimeZone('UTC'));

        $roleRepo->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roleRepo->save(new Role(id: 'role_limited', name: 'limited', label: 'Limited', permissions: ['schema.read']));

        $userRepo->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('admin-password'),
        ));
        $userRepo->save(new User(
            id: 'usr_limited',
            username: 'limited',
            email: 'limited@example.test',
            active: true,
            roleIds: ['role_limited'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('limited-password'),
        ));
    }
}
