<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\HttpRequestContext;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CustomAdminDxIntegrationTest extends TestCase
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

    public function testCustomAdminPageWithAdminRouteRequestContextResponderInterfaceAndUiMacros(): void
    {
        $templatesDir = $this->createTempDir();

        file_put_contents(
            $templatesDir . '/tools.html.twig',
            <<<'TWIG'
            {% extends 'layout.html.twig' %}
            {% import 'macros/ui.html.twig' as ui %}

            {% block content %}
                {{ ui.alert(untrusted_message, 'warning', untrusted_title, [untrusted_item]) }}

                <section class="kpi-grid">
                    {{ ui.kpi('Runs', run_count, '/admin/acme/tools', 'Refresh', untrusted_hint, 'clock') }}
                    {{ ui.kpi('Unsafe Link', 0, 'javascript:alert(1)', 'Should Not Render') }}
                </section>

                {% set card_body %}
                    <p>Correlation: <code>{{ correlation_id }}</code></p>
                    <p>Status: {{ ui.badge(untrusted_badge, 'success', 'check') }}</p>
                    <p>Last run: {{ ui.time(last_run_at, untrusted_time_label) }}</p>
                    <p>Empty time: {{ ui.time(null) }}</p>
                    {{ ui.action_menu('Row Actions', [
                        { label: 'Inspect', href: '/admin/acme/tools?view=1' },
                        { label: 'Docs', href: 'https://example.test/docs', external: true },
                        { label: 'Evil Link', href: 'javascript:alert(2)' },
                        { label: 'Backslash Link', href: '/\\evil.example' },
                        { label: 'Newline Link', href: "/admin/acme/tools\n" },
                        { label: 'Rebuild Now', action: '/admin/acme/tools/rebuild', fields: { reason: 'quick' }, confirm: 'Trigger rebuild?' },
                        { label: 'External Post', action: 'https://evil.example/steal-csrf' },
                        { label: 'Evil Post', action: 'javascript:alert(3)' },
                    ], csrf_token) }}
                    {{ ui.empty_state(untrusted_empty_title, untrusted_empty_desc, '/admin/acme/tools/new', 'Create Tool', 'folder') }}
                    {{ ui.pagination({
                        has_prev: true,
                        has_next: true,
                        prev_url: '/admin/acme/tools?page=1',
                        next_url: '/admin/acme/tools?page=3',
                        showing_from: 11,
                        showing_to: 20,
                        total: 35,
                    }) }}
                {% endset %}

                {{ ui.card(untrusted_card_title, card_body, '', 'acme-tools-card') }}
                {{ ui.card('Plain String Card', untrusted_raw_string) }}
            {% endblock %}
            TWIG,
        );

        $customModule = self::createCustomToolsModule($templatesDir);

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

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        // 1. Unauthenticated GET redirects to /admin/login (even though route passed public => true in meta)
        $unauth = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/acme/tools'),
        );
        self::assertSame(302, $unauth->getStatusCode());
        self::assertSame('/admin/login', $unauth->getHeaderLine('Location'));

        // 2. Authenticated user lacking permission gets 403 via AdminResponderInterface::forbidden()
        $viewerSession = $this->seedUserSession($kernel, 'viewer', 'role_viewer', ['entity.read']);
        $forbiddenResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/acme/tools')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $viewerSession['token']]),
        );
        self::assertSame(403, $forbiddenResp->getStatusCode());
        self::assertStringContainsString('403 — Permission Denied', (string) $forbiddenResp->getBody());

        // 3. Authenticated ops user gets 200 with all ui.* macros, breadcrumbs, page_actions, and strict auto-escaping
        $opsSession = $this->seedUserSession($kernel, 'ops', 'role_ops', ['acme.tools.manage']);
        $pageResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/acme/tools')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $opsSession['token']]),
        );
        self::assertSame(200, $pageResp->getStatusCode());
        $html = (string) $pageResp->getBody();

        // Topbar breadcrumbs & page_actions
        self::assertStringContainsString('aria-label="Breadcrumb"', $html);
        self::assertStringContainsString('<a href="/admin">Dashboard</a>', $html);
        self::assertStringContainsString('<span aria-current="page">Tools</span>', $html);
        self::assertStringContainsString('href="/admin/acme/tools/export"', $html);

        // All ui.* macro outputs present
        self::assertStringContainsString('class="alert alert-warning" role="alert"', $html);
        self::assertStringContainsString('class="kpi-card"', $html);
        self::assertStringContainsString('class="badge badge-success"', $html);
        self::assertStringContainsString('datetime="2026-12-01T10:00:00Z"', $html);
        self::assertStringContainsString('class="ui-action-menu"', $html);
        self::assertStringContainsString('rel="noopener noreferrer"', $html);
        self::assertStringContainsString('data-confirm="Trigger rebuild?"', $html);
        self::assertStringContainsString('name="_csrf" value="' . $opsSession['csrf'] . '"', $html);
        self::assertStringContainsString('class="ui-empty-state"', $html);
        self::assertStringContainsString('Showing 11–20 of 35', $html);
        self::assertStringContainsString('href="/admin/acme/tools?page=1"', $html);
        self::assertStringContainsString('href="/admin/acme/tools?page=3"', $html);

        // XSS & unsafe scheme neutralization (zero unescaped <script>, zero javascript: hrefs)
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('javascript:alert', $html);
        self::assertStringNotContainsString('Should Not Render', $html);
        self::assertStringNotContainsString('Evil Link', $html);
        self::assertStringNotContainsString('Backslash Link', $html);
        self::assertStringNotContainsString('Newline Link', $html);
        self::assertStringNotContainsString('External Post', $html);
        self::assertStringNotContainsString('Evil Post', $html);

        // 4. POST without CSRF fails with 403
        $missingCsrf = $httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/acme/tools/rebuild')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $opsSession['token']])
                ->withParsedBody(['reason' => 'nightly']),
        );
        self::assertSame(403, $missingCsrf->getStatusCode());

        // 5. POST with valid CSRF succeeds with 302 redirect
        $validPost = $httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/acme/tools/rebuild')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $opsSession['token']])
                ->withParsedBody([
                    '_csrf' => $opsSession['csrf'],
                    'reason' => 'nightly',
                ]),
        );
        self::assertSame(302, $validPost->getStatusCode());
        self::assertSame('/admin/acme/tools?rebuilt=1', $validPost->getHeaderLine('Location'));
    }

    public function testCustomThemeCanOverrideUiMacrosWithoutChangingModuleTemplates(): void
    {
        $moduleTemplatesDir = $this->createTempDir();
        $themeTemplatesDir = $this->createTempDir();
        mkdir($themeTemplatesDir . '/macros', 0o777, true);

        file_put_contents(
            $moduleTemplatesDir . '/badge_page.html.twig',
            <<<'TWIG'
            {% extends 'layout.html.twig' %}
            {% import 'macros/ui.html.twig' as ui %}

            {% block content %}
                {{ ui.badge('Healthy', 'success') }}
            {% endblock %}
            TWIG,
        );

        file_put_contents(
            $themeTemplatesDir . '/macros/ui.html.twig',
            <<<'TWIG'
            {% macro badge(label, variant = 'neutral', icon = null) %}
                <span class="custom-theme-pill" data-variant="{{ variant }}">{{ label }}</span>
            {% endmacro %}
            {% macro breadcrumbs(items) %}{% endmacro %}
            {% macro icon(name, class = 'admin-icon') %}{% endmacro %}
            TWIG,
        );

        $customTheme = new class ($themeTemplatesDir) implements AdminThemeInterface {
            public function __construct(private readonly string $templatesDir) {}

            public function id(): string
            {
                return 'custom_macros_theme';
            }

            public function label(): string
            {
                return 'Custom Macros Theme';
            }

            public function templatePaths(): array
            {
                return [$this->templatesDir];
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/admin/assets/admin.css'];
            }

            public function scripts(): array
            {
                return ['/admin/assets/admin.js'];
            }

            public function variables(): array
            {
                return [];
            }
        };

        $themeAndPageModule = new class ($moduleTemplatesDir, $customTheme) implements ModuleInterface {
            public function __construct(
                private readonly string $moduleTemplatesDir,
                private readonly AdminThemeInterface $theme,
            ) {}

            public function name(): string
            {
                return 'test.custom_ui_macros_theme';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $theme = $this->theme;
                $dir = $this->moduleTemplatesDir;

                $builder->singleton(
                    'test.custom_ui_macros_theme.theme',
                    static fn(): AdminThemeInterface => $theme,
                    [AdminThemeInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.custom_ui_macros_theme.ns',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($dir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $dir) {}

                        public function namespaces(): array
                        {
                            return ['acme_override' => $this->dir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'test.custom_ui_macros_theme.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $routes->add(AdminRoute::get(
                                name: 'acme.override.badge',
                                path: '/admin/acme/override',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(AdminResponderInterface::class);
                                    assert($responder instanceof AdminResponderInterface);

                                    return $responder->renderPage(
                                        request: $request,
                                        template: '@acme_override/badge_page.html.twig',
                                        pageTitle: 'Override Test',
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

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(activeTheme: 'custom_macros_theme'),
            $themeAndPageModule,
        ]);
        $kernel->boot();

        $session = $this->seedUserSession($kernel, 'admin', 'role_admin', ['*']);
        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $response = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/acme/override')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session['token']]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('<span class="custom-theme-pill" data-variant="success">Healthy</span>', $html);
    }

    private static function createCustomToolsModule(string $templatesDir): ModuleInterface
    {
        return new class ($templatesDir) implements ModuleInterface {
            public function __construct(private readonly string $templatesDir) {}

            public function name(): string
            {
                return 'acme.tools';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $dir = $this->templatesDir;

                $builder->singleton(
                    'acme.tools.namespaces',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($dir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $dir) {}

                        public function namespaces(): array
                        {
                            return ['acme_tools' => $this->dir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                $builder->singleton(
                    'acme.tools.routes',
                    static fn(ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                        public function __construct(private readonly ContainerInterface $container) {}

                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $routes->add(AdminRoute::get(
                                name: 'acme.tools.index',
                                path: '/admin/acme/tools',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(AdminResponderInterface::class);
                                    $policy = $this->container->get(PolicyEnforcerInterface::class);
                                    assert($responder instanceof AdminResponderInterface);
                                    assert($policy instanceof PolicyEnforcerInterface);

                                    $reqCtx = HttpRequestContext::fromRequest($request, 'acme-tools-index');

                                    try {
                                        $policy->assertAllowed($reqCtx->actor, 'acme.tools.view', ['acme.tools.manage']);
                                    } catch (AuthorizationException $exception) {
                                        return $responder->forbidden($request, $exception->getMessage());
                                    }

                                    $xss = '<script>alert("xss")</script>';

                                    return $responder->renderPage(
                                        request: $request,
                                        template: '@acme_tools/tools.html.twig',
                                        pageTitle: 'Maintenance Tools',
                                        context: [
                                            'correlation_id' => $reqCtx->toExecutionContext()->correlationId,
                                            'run_count' => 7,
                                            'last_run_at' => '2026-12-01T10:00:00Z',
                                            'untrusted_message' => $xss,
                                            'untrusted_title' => 'Alert ' . $xss,
                                            'untrusted_item' => 'Item ' . $xss,
                                            'untrusted_hint' => 'Hint ' . $xss,
                                            'untrusted_badge' => 'Badge ' . $xss,
                                            'untrusted_time_label' => 'Time ' . $xss,
                                            'untrusted_empty_title' => 'Empty ' . $xss,
                                            'untrusted_empty_desc' => 'Desc ' . $xss,
                                            'untrusted_card_title' => 'Card ' . $xss,
                                            'untrusted_raw_string' => $xss,
                                        ],
                                        breadcrumbs: [
                                            ['label' => 'Dashboard', 'href' => '/admin'],
                                            ['label' => 'Tools'],
                                        ],
                                        pageActions: [
                                            ['label' => 'Export', 'href' => '/admin/acme/tools/export', 'variant' => 'primary'],
                                        ],
                                    );
                                },
                                // Intentionally pass public => true to prove AdminRoute strips it.
                                meta: ['public' => true],
                            ));

                            $routes->add(AdminRoute::post(
                                name: 'acme.tools.rebuild',
                                path: '/admin/acme/tools/rebuild',
                                handler: function (ServerRequestInterface $request): ResponseInterface {
                                    $responder = $this->container->get(AdminResponderInterface::class);
                                    $policy = $this->container->get(PolicyEnforcerInterface::class);
                                    assert($responder instanceof AdminResponderInterface);
                                    assert($policy instanceof PolicyEnforcerInterface);

                                    $reqCtx = HttpRequestContext::fromRequest($request, 'acme-tools-rebuild');

                                    try {
                                        $policy->assertAllowed($reqCtx->actor, 'acme.tools.rebuild', ['acme.tools.manage']);
                                    } catch (AuthorizationException $exception) {
                                        return $responder->forbidden($request, $exception->getMessage());
                                    }

                                    return $responder->redirect('/admin/acme/tools?rebuilt=1');
                                },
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
     * @param list<string> $permissions
     *
     * @return array{token: string, csrf: string}
     */
    private function seedUserSession(Kernel $kernel, string $username, string $roleId, array $permissions): array
    {
        $container = $kernel->container();
        $roleRepo = $container->get(RoleRepositoryInterface::class);
        $userRepo = $container->get(UserRepositoryInterface::class);
        $sessions = $container->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $sessions);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $roleRepo->save(new Role(
            id: $roleId,
            name: $roleId,
            label: ucfirst($username),
            permissions: $permissions,
        ));

        $user = new User(
            id: 'usr_' . $username,
            username: $username,
            email: $username . '@example.test',
            passwordHash: TestPasswordHasher::hash('test-password-123'),
            roleIds: [$roleId],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        );
        $userRepo->save($user);

        $issued = $sessions->loginWithPassword($username, 'test-password-123');

        return [
            'token' => $issued->plaintextToken,
            'csrf' => $issued->session->csrfToken,
        ];
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_dx_' . bin2hex(random_bytes(8));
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
            if (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
