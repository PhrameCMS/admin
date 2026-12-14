<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Admin\Tests\Support\CountingConfigStorage;
use PhrameCms\Admin\Tests\Support\RecordingLoggerChannelFactory;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Admin\View\AdminPresenterFilterProvider;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Http\SessionAuthMiddleware;
use PhrameCms\User\Model\UserSession;
use Psr\Http\Message\ResponseInterface;

final class AdminResponderTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testHtmlRenderPageAndErrorReadAdminSettingsOncePerRenderAndReflectLiveChanges(): void
    {
        $darkTemplates = $this->createTempDir();
        file_put_contents(
            $darkTemplates . '/layout.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/layout.html.twig' %}

            {% block brand %}
                <a class="admin-brand-link" href="/admin" data-theme-brand="custom_dark">{{ theme.brand_name }} (Dark)</a>
            {% endblock %}
            TWIG,
        );

        $defaultTheme = new DefaultAdminTheme();
        $darkTheme = self::createTheme(
            id: 'custom_dark',
            label: 'Custom Dark',
            templatePaths: [$darkTemplates],
            stylesheets: ['/admin/assets/admin.css', '/admin/assets/custom_dark.css'],
        );

        $spyStorage = new CountingConfigStorage();
        $resolver = new AdminSettingsResolver(
            themeRegistry: new ThemeRegistry([$defaultTheme, $darkTheme], fallbackTheme: $defaultTheme),
            configStorage: $spyStorage,
        );
        $renderer = new TwigTemplateRenderer(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            activeThemePathsResolver: static fn(): array => $resolver->activeTheme()->templatePaths(),
            filterProviders: [new AdminPresenterFilterProvider()],
        );
        $psr17 = new Psr17Factory();
        $responder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
            theme: $defaultTheme,
            settingsResolver: $resolver,
        );

        // 1. html() reads admin.settings exactly once
        $loginResp = $responder->html('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '',
            'error' => null,
            'csrf_token' => '',
        ]);
        self::assertSame(200, $loginResp->getStatusCode());
        self::assertSame(1, $spyStorage->readCount('admin.settings'));
        $loginHtml = (string) $loginResp->getBody();
        self::assertStringContainsString('<title>Sign in — PhrameCMS Admin</title>', $loginHtml);
        self::assertStringNotContainsString('custom_dark.css', $loginHtml);

        // 2. renderPage() reads admin.settings exactly once
        $dashboardResp = $responder->renderPage(
            request: $psr17->createServerRequest('GET', 'http://localhost/admin'),
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: self::minimalDashboardContext(),
        );
        self::assertSame(200, $dashboardResp->getStatusCode());
        self::assertSame(2, $spyStorage->readCount('admin.settings'));
        self::assertStringContainsString('<title>Dashboard — PhrameCMS Admin</title>', (string) $dashboardResp->getBody());

        // 3. error() reads admin.settings exactly once
        $errorResp = $responder->error(
            request: $psr17->createServerRequest('GET', 'http://localhost/admin/missing'),
            status: 404,
            title: 'Not Found',
            message: 'Page missing.',
        );
        self::assertSame(404, $errorResp->getStatusCode());
        self::assertSame(3, $spyStorage->readCount('admin.settings'));
        self::assertStringContainsString('404 — Not Found', (string) $errorResp->getBody());

        // 4. Update admin.settings between renders on the same instances -> reflected immediately with 1 read per render
        $spyStorage->write('admin.settings', [
            'theme' => 'custom_dark',
            'brand_name' => 'Dark Editorial',
        ]);

        $darkDashboardResp = $responder->renderPage(
            request: $psr17->createServerRequest('GET', 'http://localhost/admin'),
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: self::minimalDashboardContext(),
        );
        self::assertSame(200, $darkDashboardResp->getStatusCode());
        self::assertSame(4, $spyStorage->readCount('admin.settings'));

        $darkHtml = (string) $darkDashboardResp->getBody();
        self::assertStringContainsString('<title>Dashboard — Dark Editorial Admin</title>', $darkHtml);
        self::assertStringContainsString('data-theme-brand="custom_dark"', $darkHtml);
        self::assertStringContainsString('Dark Editorial (Dark)', $darkHtml);
        self::assertStringContainsString('href="/admin/assets/custom_dark.css"', $darkHtml);

        // 5. Switch back to default -> reverts immediately with 1 read
        $spyStorage->write('admin.settings', [
            'theme' => 'default',
            'brand_name' => 'Light Studio',
        ]);

        $revertedResp = $responder->html('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '',
            'error' => null,
            'csrf_token' => '',
        ]);
        self::assertSame(5, $spyStorage->readCount('admin.settings'));
        $revertedHtml = (string) $revertedResp->getBody();
        self::assertStringContainsString('<title>Sign in — Light Studio Admin</title>', $revertedHtml);
        self::assertStringNotContainsString('data-theme-brand="custom_dark"', $revertedHtml);
        self::assertStringNotContainsString('custom_dark.css', $revertedHtml);
    }

    public function testHtmlWithPlainTemplateRendererFallsBackToRenderAndStillReadsSettingsOnce(): void
    {
        $spyStorage = new CountingConfigStorage();
        $spyStorage->write('admin.settings', [
            'theme' => 'custom_dark',
            'brand_name' => 'Plain Renderer Brand',
        ]);

        $darkTheme = self::createTheme(
            id: 'custom_dark',
            label: 'Custom Dark',
            stylesheets: ['/admin/assets/custom_dark.css'],
        );
        $resolver = new AdminSettingsResolver(
            themeRegistry: new ThemeRegistry([new DefaultAdminTheme(), $darkTheme], fallbackTheme: new DefaultAdminTheme()),
            configStorage: $spyStorage,
        );

        $capturingRenderer = new class implements TemplateRendererInterface {
            public ?string $lastTemplate = null;

            /** @var array<string, mixed> */
            public array $lastContext = [];

            public function render(string $template, array $context = []): string
            {
                $this->lastTemplate = $template;
                $this->lastContext = $context;

                return '<rendered />';
            }
        };

        $psr17 = new Psr17Factory();
        $responder = new AdminResponder(
            renderer: $capturingRenderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
            settingsResolver: $resolver,
        );

        $response = $responder->html('probe.html.twig', ['extra' => 'value']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<rendered />', (string) $response->getBody());
        self::assertSame(1, $spyStorage->readCount('admin.settings'));
        self::assertSame('probe.html.twig', $capturingRenderer->lastTemplate);
        self::assertSame('value', $capturingRenderer->lastContext['extra'] ?? null);
        self::assertIsArray($capturingRenderer->lastContext['theme'] ?? null);
        self::assertSame('custom_dark', $capturingRenderer->lastContext['theme']['id'] ?? null);
        self::assertSame('Plain Renderer Brand', $capturingRenderer->lastContext['theme']['brand_name'] ?? null);
    }

    public function testHtmlWithoutSettingsResolverUsesInjectedThemeAndDefaultBrandWithZeroStorageReads(): void
    {
        $customTemplates = $this->createTempDir();
        file_put_contents(
            $customTemplates . '/probe.html.twig',
            '{{ theme.id }}|{{ theme.brand_name }}|{{ theme.stylesheets|join(",") }}',
        );

        $customTheme = self::createTheme(
            id: 'static_custom',
            label: 'Static Custom',
            templatePaths: [$customTemplates],
            stylesheets: ['/admin/assets/static.css'],
        );

        $renderer = TwigTemplateRenderer::fromLayers(
            activeThemePaths: $customTheme->templatePaths(),
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            filterProviders: [new AdminPresenterFilterProvider()],
        );
        $psr17 = new Psr17Factory();
        $responder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
            theme: $customTheme,
            brandName: '   ',
            settingsResolver: null,
        );

        $response = $responder->html('probe.html.twig');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('static_custom|PhrameCMS|/admin/assets/static.css', (string) $response->getBody());
    }

    public function testImplementsAdminResponderInterfaceAndSupportsForbiddenAndTopbarSlots(): void
    {
        $renderer = TwigTemplateRenderer::fromLayers(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            filterProviders: [new AdminPresenterFilterProvider()],
        );
        $psr17 = new Psr17Factory();
        $responder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
        );

        self::assertInstanceOf(AdminResponderInterface::class, $responder);

        // 1. forbidden() with explicit message and title
        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/restricted');
        $forbidden = $responder->forbidden($request, 'Requires ops role.', 'Access Blocked');
        self::assertSame(403, $forbidden->getStatusCode());
        $forbiddenHtml = (string) $forbidden->getBody();
        self::assertStringContainsString('403 — Access Blocked', $forbiddenHtml);
        self::assertStringContainsString('Requires ops role.', $forbiddenHtml);

        // 2. forbidden() falls back to defaults when message/title are blank
        $defaultForbidden = $responder->forbidden($request, '   ', '   ');
        self::assertSame(403, $defaultForbidden->getStatusCode());
        $defaultForbiddenHtml = (string) $defaultForbidden->getBody();
        self::assertStringContainsString('403 — Permission Denied', $defaultForbiddenHtml);
        self::assertStringContainsString('You do not have permission to perform this action.', $defaultForbiddenHtml);

        // 3. renderPage() renders topbar breadcrumbs and page_actions safely (filtering unsafe URLs)
        $pageResponse = $responder->renderPage(
            request: $psr17->createServerRequest('GET', 'http://localhost/admin'),
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: self::minimalDashboardContext(),
            breadcrumbs: [
                ['label' => 'Home', 'href' => '/admin'],
                ['label' => 'Evil', 'href' => 'javascript:alert(1)'],
                ['label' => 'Dashboard'],
            ],
            pageActions: [
                ['label' => 'New Item', 'href' => '/admin/content', 'variant' => 'primary', 'icon' => 'plus'],
                ['label' => 'Bad Action', 'href' => 'javascript:alert(2)', 'variant' => 'danger'],
                ['label' => 'Unknown Variant', 'href' => '/admin/schema', 'variant' => 'injected" onclick="x'],
            ],
        );
        self::assertSame(200, $pageResponse->getStatusCode());
        $pageHtml = (string) $pageResponse->getBody();
        self::assertStringContainsString('aria-label="Breadcrumb"', $pageHtml);
        self::assertStringContainsString('<a href="/admin">Home</a>', $pageHtml);
        self::assertStringContainsString('<span aria-current="page">Dashboard</span>', $pageHtml);
        self::assertStringContainsString('href="/admin/content"', $pageHtml);
        self::assertStringContainsString('class="btn btn-primary btn-sm"', $pageHtml);
        self::assertStringContainsString('class="btn btn-secondary btn-sm" href="/admin/schema"', $pageHtml);
        self::assertStringNotContainsString('javascript:alert', $pageHtml);
        self::assertStringNotContainsString('Bad Action', $pageHtml);
        self::assertStringNotContainsString('onclick=', $pageHtml);
    }

    public function testLogsTwigTemplateRenderingExceptionOnAdminChannelWithoutLeakingContextSecrets(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $renderer = TwigTemplateRenderer::fromLayers(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            filterProviders: [new AdminPresenterFilterProvider()],
        );
        $psr17 = new Psr17Factory();
        $responder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
            loggerFactory: $loggerFactory,
        );

        $now = new DateTimeImmutable('2026-12-13T12:00:00Z', new DateTimeZone('UTC'));
        $secretCsrf = 'csrf-secret-value-must-not-be-logged';
        $session = new UserSession(
            id: 'sess_secret_id_123',
            userId: 'usr_admin',
            tokenHash: 'hash',
            csrfToken: $secretCsrf,
            createdAt: $now,
            expiresAt: $now->modify('+1 hour'),
            lastSeenAt: null,
            revokedAt: null,
        );
        $route = new Route('admin.broken.page', ['GET'], '/admin/broken', static fn(): ResponseInterface => new Response(200));
        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/broken')
            ->withAttribute(SessionAuthMiddleware::SESSION_ATTRIBUTE, $session)
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $route);

        try {
            $responder->renderPage($request, 'nonexistent_admin_template.html.twig', 'Broken Page', [
                'secret_token' => 'one-time-secret-xyz',
            ]);
            self::fail('Expected TemplateException for missing template.');
        } catch (TemplateException $exception) {
            $records = $loggerFactory->recordsForChannel('admin');
            self::assertCount(1, $records);
            self::assertSame('error', $records[0]['level']);
            self::assertSame('Failed to render admin template.', $records[0]['message']);
            self::assertSame($exception, $records[0]['context']['exception'] ?? null);
            self::assertSame('nonexistent_admin_template.html.twig', $records[0]['context']['template'] ?? null);
            self::assertSame('/admin/broken', $records[0]['context']['http_path'] ?? null);
            self::assertSame('admin.broken.page', $records[0]['context']['route'] ?? null);

            $serialized = json_encode([
                'message' => $records[0]['message'],
                'template' => $records[0]['context']['template'] ?? null,
                'http_path' => $records[0]['context']['http_path'] ?? null,
                'route' => $records[0]['context']['route'] ?? null,
                'keys' => array_keys($records[0]['context']),
            ], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($secretCsrf, $serialized);
            self::assertStringNotContainsString('sess_secret_id_123', $serialized);
            self::assertStringNotContainsString('one-time-secret-xyz', $serialized);
        }

        // Direct html() render failure logs template + exception without http_path or route keys
        $loggerFactory->clear();
        try {
            $responder->html('another_missing.html.twig', ['csrf_token' => $secretCsrf]);
            self::fail('Expected TemplateException for missing template.');
        } catch (TemplateException $exception) {
            $records = $loggerFactory->recordsForChannel('admin');
            self::assertCount(1, $records);
            self::assertSame(
                [
                    'exception' => $exception,
                    'template' => 'another_missing.html.twig',
                ],
                $records[0]['context'],
            );
        }

        // Null loggerFactory still rethrows TemplateException cleanly
        $responderWithoutLogger = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
        );
        $this->expectException(TemplateException::class);
        $responderWithoutLogger->html('missing_without_logger.html.twig');
    }

    public function testRedactsPathEmbeddedOneTimeLoginTokenWhenTemplateRenderFails(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $renderer = TwigTemplateRenderer::fromLayers(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            filterProviders: [new AdminPresenterFilterProvider()],
        );
        $psr17 = new Psr17Factory();
        $responder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer()),
            loggerFactory: $loggerFactory,
        );

        $secretToken = 'phm_otl_responder_secret_token_456';
        $route = new Route(
            'admin.login.one_time.form',
            ['GET'],
            '/admin/login/one-time/{token}',
            static fn(): ResponseInterface => new Response(200),
        );
        $requestWithRoute = $psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $secretToken)
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $route);

        try {
            $responder->renderPage($requestWithRoute, 'missing_one_time_template.html.twig', 'One-time sign in');
            self::fail('Expected TemplateException for missing template.');
        } catch (TemplateException) {
            $records = $loggerFactory->recordsForChannel('admin');
            self::assertCount(1, $records);
            self::assertSame('/admin/login/one-time/{token}', $records[0]['context']['http_path'] ?? null);
            self::assertSame('admin.login.one_time.form', $records[0]['context']['route'] ?? null);
            self::assertStringNotContainsString(
                $secretToken,
                json_encode([
                    'message' => $records[0]['message'],
                    'template' => $records[0]['context']['template'] ?? null,
                    'http_path' => $records[0]['context']['http_path'] ?? null,
                    'route' => $records[0]['context']['route'] ?? null,
                ], JSON_THROW_ON_ERROR),
            );
        }

        // Without Route attribute, fallback path pattern still redacts token
        $loggerFactory->clear();
        $requestWithoutRoute = $psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $secretToken);

        try {
            $responder->renderPage($requestWithoutRoute, 'missing_one_time_template.html.twig', 'One-time sign in');
            self::fail('Expected TemplateException for missing template.');
        } catch (TemplateException) {
            $records = $loggerFactory->recordsForChannel('admin');
            self::assertCount(1, $records);
            self::assertSame('/admin/login/one-time/{token}', $records[0]['context']['http_path'] ?? null);
            self::assertArrayNotHasKey('route', $records[0]['context']);
            self::assertStringNotContainsString($secretToken, (string) ($records[0]['context']['http_path'] ?? ''));
        }
    }

    public function testRendersViewSiteLinkOnlyWhenPublicSiteThemeIsRegistered(): void
    {
        $renderer = TwigTemplateRenderer::fromLayers(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            filterProviders: [new AdminPresenterFilterProvider()],
        );
        $psr17 = new Psr17Factory();
        $menuBuilder = new AdminMenuBuilder([], $this->createAllowAllPolicyEnforcer());
        $request = $psr17->createServerRequest('GET', 'http://localhost/admin');

        // 1. Null siteThemeRegistry (headless) -> View Site link omitted
        $nullRegistryResponder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: $menuBuilder,
            siteThemeRegistry: null,
        );
        $nullHtml = (string) $nullRegistryResponder->renderPage(
            request: $request,
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: self::minimalDashboardContext(),
        )->getBody();
        self::assertStringNotContainsString('data-view-site-link', $nullHtml);
        self::assertStringNotContainsString('View Site', $nullHtml);

        // 2. Empty siteThemeRegistry (headless) -> View Site link omitted
        /** @var ThemeRegistry<SiteThemeInterface> $emptyRegistry */
        $emptyRegistry = new ThemeRegistry([]);
        $emptyRegistryResponder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: $menuBuilder,
            siteThemeRegistry: $emptyRegistry,
        );
        $emptyHtml = (string) $emptyRegistryResponder->renderPage(
            request: $request,
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: self::minimalDashboardContext(),
        )->getBody();
        self::assertStringNotContainsString('data-view-site-link', $emptyHtml);
        self::assertStringNotContainsString('View Site', $emptyHtml);

        // 3. Registered SiteThemeInterface -> View Site link rendered with safe target="_blank" attributes
        $siteTheme = new class implements SiteThemeInterface {
            public function id(): string
            {
                return 'starter';
            }

            public function label(): string
            {
                return 'Starter Site';
            }

            public function templatePaths(): array
            {
                return [];
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return [];
            }

            public function scripts(): array
            {
                return [];
            }

            public function variables(): array
            {
                return [];
            }
        };
        /** @var ThemeRegistry<SiteThemeInterface> $populatedRegistry */
        $populatedRegistry = new ThemeRegistry([$siteTheme]);
        $populatedResponder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: $menuBuilder,
            siteThemeRegistry: $populatedRegistry,
        );
        $populatedHtml = (string) $populatedResponder->renderPage(
            request: $request,
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: self::minimalDashboardContext(),
        )->getBody();
        self::assertStringContainsString('data-view-site-link', $populatedHtml);
        self::assertStringContainsString('href="/"', $populatedHtml);
        self::assertStringContainsString('target="_blank"', $populatedHtml);
        self::assertStringContainsString('rel="noopener noreferrer"', $populatedHtml);
        self::assertStringContainsString('<span class="admin-nav-label">View Site</span>', $populatedHtml);
    }

    private function createAllowAllPolicyEnforcer(): PolicyEnforcerInterface
    {
        return new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}
        };
    }

    /**
     * @param list<string> $templatePaths
     * @param list<string> $stylesheets
     */
    private static function createTheme(
        string $id,
        string $label,
        array $templatePaths = [],
        array $stylesheets = ['/admin/assets/admin.css'],
    ): AdminThemeInterface {
        return new class ($id, $label, $templatePaths, $stylesheets) implements AdminThemeInterface {
            /**
             * @param list<string> $templatePaths
             * @param list<string> $stylesheets
             */
            public function __construct(
                private readonly string $id,
                private readonly string $label,
                private readonly array $templatePaths,
                private readonly array $stylesheets,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return $this->label;
            }

            public function templatePaths(): array
            {
                return $this->templatePaths;
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return $this->stylesheets;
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
    }

    /**
     * @return array<string, mixed>
     */
    private static function minimalDashboardContext(): array
    {
        return [
            'schema' => [
                'permitted' => true,
                'entity_type_count' => 0,
                'bundle_count' => 0,
                'bundles' => [],
            ],
            'queue' => [
                'permitted' => true,
                'draft_count' => 0,
                'in_review_count' => 0,
                'skipped_bundles' => 0,
                'items' => [],
            ],
            'audit' => [
                'permitted' => true,
                'agent_count' => 0,
                'denied_count' => 0,
                'agent_activity' => [],
                'denied_attempts' => [],
            ],
        ];
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_responder_' . bin2hex(random_bytes(8));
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
