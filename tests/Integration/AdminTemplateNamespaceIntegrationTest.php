<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

final class AdminTemplateNamespaceIntegrationTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testCustomModuleRendersNamespacedTemplatesThroughAdminResponderAndSupportsProjectOverrides(): void
    {
        $moduleTemplatesDir = $this->createTempDir();
        $projectOverrideDir = $this->createTempDir();

        file_put_contents(
            $moduleTemplatesDir . '/_badge.html.twig',
            '<span class="mod-badge">Module Badge: {{ badge_label }}</span>',
        );
        file_put_contents(
            $moduleTemplatesDir . '/dashboard.html.twig',
            <<<'TWIG'
            {% extends 'layout.html.twig' %}

            {% block content %}
                <section data-source="module-default">
                    <h1>{{ heading }}</h1>
                    {% include '@my_module/_badge.html.twig' %}
                </section>
            {% endblock %}
            TWIG,
        );
        file_put_contents(
            $moduleTemplatesDir . '/base_page.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/layout.html.twig' %}

            {% block content %}
                <section data-source="module-base">
                    <p>{{ heading }}</p>
                    {% include '@my_module/_badge.html.twig' %}
                </section>
            {% endblock %}
            TWIG,
        );

        $customModule = self::createCustomAdminModule($moduleTemplatesDir);

        // 1. Without project override: renders module's own templates via AdminResponder::renderPage()
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $customModule,
        ]);
        $kernel->boot();

        $sessionToken = $this->seedAdminSession($kernel);
        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        // Unauthenticated access redirects to /admin/login
        $unauthResponse = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/my-module'),
        );
        self::assertSame(302, $unauthResponse->getStatusCode());
        self::assertSame('/admin/login', $unauthResponse->getHeaderLine('Location'));

        // Authenticated request renders @my_module/dashboard.html.twig extending layout.html.twig
        $response = $httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/my-module')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $response->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY, $response->getHeaderLine('Content-Security-Policy'));
        self::assertSame(AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS, $response->getHeaderLine('X-Frame-Options'));
        self::assertSame(AdminSecurityHeadersMiddleware::X_CONTENT_TYPE_OPTIONS, $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(AdminSecurityHeadersMiddleware::REFERRER_POLICY, $response->getHeaderLine('Referrer-Policy'));
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $response->getHeaderLine('Cache-Control'));

        $html = (string) $response->getBody();
        self::assertStringContainsString('<title>My Module — PhrameCMS Admin</title>', $html);
        self::assertStringContainsString('data-source="module-default"', $html);
        self::assertStringContainsString('Module Badge: v1', $html);
        self::assertStringContainsString('<span title="user_admin">admin</span>', $html);
        self::assertStringContainsString('href="/admin"', $html);
        // XSS payload is strictly HTML auto-escaped
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);

        // 2. With project override in <templatesOverride>/modules/my_module/dashboard.html.twig:
        //    dashboard.html.twig is overridden while _badge.html.twig and base_page.html.twig fall back to module dir
        mkdir($projectOverrideDir . '/modules/my_module', 0o777, true);
        file_put_contents(
            $projectOverrideDir . '/modules/my_module/dashboard.html.twig',
            <<<'TWIG'
            {% extends 'layout.html.twig' %}

            {% block content %}
                <section data-source="project-override">
                    <h1>Override: {{ heading }}</h1>
                    {% include '@my_module/_badge.html.twig' %}
                </section>
            {% endblock %}
            TWIG,
        );

        $overrideKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(templateOverridePaths: [$projectOverrideDir]),
            $customModule,
        ]);
        $overrideKernel->boot();

        $overrideToken = $this->seedAdminSession($overrideKernel);
        $overrideHttp = $overrideKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $overrideHttp);

        $overriddenResp = $overrideHttp->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/my-module')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $overrideToken]),
        );
        self::assertSame(200, $overriddenResp->getStatusCode());
        $overriddenHtml = (string) $overriddenResp->getBody();
        self::assertStringContainsString('data-source="project-override"', $overriddenHtml);
        self::assertStringNotContainsString('data-source="module-default"', $overriddenHtml);
        // Un-overridden partial still resolves from the module's own directory
        self::assertStringContainsString('Module Badge: v1', $overriddenHtml);

        // Un-overridden @my_module/base_page.html.twig extending @admin_base/layout.html.twig falls back cleanly
        $baseResp = $overrideHttp->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/my-module/base')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $overrideToken]),
        );
        self::assertSame(200, $baseResp->getStatusCode());
        $baseHtml = (string) $baseResp->getBody();
        self::assertStringContainsString('data-source="module-base"', $baseHtml);
        self::assertStringContainsString('Module Badge: v1', $baseHtml);
    }

    public function testInvalidTaggedNamespaceProviderThrowsAdminException(): void
    {
        $brokenKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new class implements ModuleInterface {
                public function name(): string
                {
                    return 'test.broken_namespace_provider';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'test.broken_namespace_provider.invalid',
                        static fn(): stdClass => new stdClass(),
                        [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $brokenKernel->boot();

        try {
            $brokenKernel->container()->get(AdminModule::RENDERER_SERVICE);
            self::fail('Expected ContainerException wrapping AdminException for invalid tagged namespace provider.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertStringContainsString(
                'Service tagged "phrame.admin_template_namespace" must implement',
                $exception->getMessage(),
            );
        }
    }

    public function testDuplicateAndInvalidTaggedNamespacesFailFastWithTemplateException(): void
    {
        $dirA = $this->createTempDir();
        $dirB = $this->createTempDir();

        // Duplicate namespace across two tagged providers
        $duplicateKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createNamespaceOnlyModule('test.mod_a', ['shared_ns' => $dirA]),
            self::createNamespaceOnlyModule('test.mod_b', ['shared_ns' => $dirB]),
        ]);
        $duplicateKernel->boot();

        try {
            $duplicateKernel->container()->get(AdminModule::RENDERER_SERVICE);
            self::fail('Expected ContainerException wrapping TemplateException for duplicate namespace.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(TemplateException::class, $exception->getPrevious());
            self::assertStringContainsString('Duplicate template namespace "shared_ns".', $exception->getMessage());
        }

        // Reserved admin_base namespace
        $reservedKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createNamespaceOnlyModule('test.reserved_ns', ['admin_base' => $dirA]),
        ]);
        $reservedKernel->boot();

        try {
            $reservedKernel->container()->get(AdminModule::RENDERER_SERVICE);
            self::fail('Expected ContainerException wrapping TemplateException for reserved namespace.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(TemplateException::class, $exception->getPrevious());
            self::assertStringContainsString('Template namespace "admin_base" is reserved.', $exception->getMessage());
        }

        // Missing directory
        $missingKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createNamespaceOnlyModule('test.missing_dir', ['ghost_mod' => '/nonexistent/phrame/ghost']),
        ]);
        $missingKernel->boot();

        try {
            $missingKernel->container()->get(AdminModule::RENDERER_SERVICE);
            self::fail('Expected ContainerException wrapping TemplateException for missing namespace directory.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(TemplateException::class, $exception->getPrevious());
            self::assertStringContainsString('must be an existing directory.', $exception->getMessage());
        }
    }

    private function seedAdminSession(Kernel $kernel): string
    {
        $container = $kernel->container();
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $authenticator = $container->get(SessionAuthenticatorInterface::class);

        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $now = new DateTimeImmutable('2026-11-25T12:00:00Z', new DateTimeZone('UTC'));
        $users->save(new User(
            id: 'user_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('secret'),
        ));

        return $authenticator->loginWithPassword('admin', 'secret')->plaintextToken;
    }

    private static function createCustomAdminModule(string $templatesDir): ModuleInterface
    {
        return new class ($templatesDir) implements ModuleInterface {
            public function __construct(private readonly string $templatesDir) {}

            public function name(): string
            {
                return 'test.my_module';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $templatesDir = $this->templatesDir;

                $builder->singleton(
                    'test.my_module.template_namespaces',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($templatesDir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $templatesDir) {}

                        public function namespaces(): array
                        {
                            return ['my_module' => $this->templatesDir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.my_module.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $routes->add(new Route(
                                name: 'test.my_module.dashboard',
                                methods: ['GET'],
                                path: '/admin/my-module',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(AdminResponder::class);
                                    assert($responder instanceof AdminResponder);

                                    return $responder->renderPage(
                                        $request,
                                        '@my_module/dashboard.html.twig',
                                        'My Module',
                                        [
                                            'heading' => '<script>alert(1)</script>',
                                            'badge_label' => 'v1',
                                        ],
                                    );
                                },
                                middlewares: [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE],
                                meta: ['auth' => 'session'],
                            ));

                            $routes->add(new Route(
                                name: 'test.my_module.base',
                                methods: ['GET'],
                                path: '/admin/my-module/base',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(AdminResponder::class);
                                    assert($responder instanceof AdminResponder);

                                    return $responder->renderPage(
                                        $request,
                                        '@my_module/base_page.html.twig',
                                        'My Module Base',
                                        [
                                            'heading' => 'Base Extension',
                                            'badge_label' => 'v1',
                                        ],
                                    );
                                },
                                middlewares: [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE],
                                meta: ['auth' => 'session'],
                            ));
                        }
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };
    }

    /**
     * @param array<string, string> $namespaces
     */
    private static function createNamespaceOnlyModule(string $moduleName, array $namespaces): ModuleInterface
    {
        return new class ($moduleName, $namespaces) implements ModuleInterface {
            /**
             * @param array<string, string> $namespaces
             */
            public function __construct(
                private readonly string $moduleName,
                private readonly array $namespaces,
            ) {}

            public function name(): string
            {
                return $this->moduleName;
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $namespaces = $this->namespaces;

                $builder->singleton(
                    $this->moduleName . '.namespaces',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($namespaces) implements AdminTemplateNamespaceProviderInterface {
                        /**
                         * @param array<string, string> $namespaces
                         */
                        public function __construct(private readonly array $namespaces) {}

                        public function namespaces(): array
                        {
                            return $this->namespaces;
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_ns_' . bin2hex(random_bytes(8));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                unlink($path);
            } else {
                self::removeDirectory($path);
            }
        }

        rmdir($dir);
    }
}
