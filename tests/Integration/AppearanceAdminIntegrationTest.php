<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AppearanceAdminController;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class AppearanceAdminIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private OperationBus $operationBus;
    private InMemoryConfigStorage $syncStorage;
    private Psr17Factory $psr17;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->syncStorage = new InMemoryConfigStorage();

        $darkTemplatesDir = $this->createTempDir();
        $darkAssetsDir = $this->createTempDir();

        file_put_contents(
            $darkTemplatesDir . '/layout.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/layout.html.twig' %}

            {% block brand %}
                <a class="admin-brand-link" href="/admin" data-theme-brand="custom_dark">{{ theme.brand_name }} (Dark)</a>
            {% endblock %}
            TWIG,
        );
        file_put_contents($darkAssetsDir . '/custom_dark.css', ':root { --admin-bg: #0b1120; }');

        $customDarkTheme = new class ($darkTemplatesDir, $darkAssetsDir) implements AdminThemeInterface {
            public function __construct(
                private readonly string $templatesDir,
                private readonly string $assetsDir,
            ) {}

            public function id(): string
            {
                return 'custom_dark';
            }

            public function label(): string
            {
                return 'Custom Dark';
            }

            public function templatePaths(): array
            {
                return [$this->templatesDir];
            }

            public function assets(): array
            {
                return [
                    'custom_dark.css' => [
                        'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'custom_dark.css',
                        'contentType' => 'text/css; charset=utf-8',
                    ],
                ];
            }

            public function stylesheets(): array
            {
                return ['/admin/assets/admin.css', '/admin/assets/custom_dark.css'];
            }

            public function scripts(): array
            {
                return ['/admin/assets/admin.js'];
            }

            public function variables(): array
            {
                return ['mode' => 'dark'];
            }
        };

        $themeModule = new class ($customDarkTheme) implements ModuleInterface {
            public function __construct(private readonly AdminThemeInterface $theme) {}

            public function name(): string
            {
                return 'test.custom_dark_theme';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $theme = $this->theme;
                $builder->singleton(
                    'test.custom_dark_theme.theme',
                    static fn(): AdminThemeInterface => $theme,
                    [AdminThemeInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(syncStorage: $this->syncStorage),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $themeModule,
        ]);
        $this->kernel->boot();

        $container = $this->kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        $operationBus = $container->get(OperationBus::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(OperationBus::class, $operationBus);
        self::assertInstanceOf(AdminSettingsResolver::class, $container->get(AdminSettingsResolver::class));
        self::assertInstanceOf(AppearanceAdminController::class, $container->get(AppearanceAdminController::class));

        $this->httpKernel = $httpKernel;
        $this->operationBus = $operationBus;

        $this->seedUsersAndRoles();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testAppearanceLifecycleDryRunLiveSwitchExportAndRollback(): void
    {
        // Unauthenticated GET /admin/appearance redirects to login
        $unauthResp = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/appearance'),
        );
        self::assertSame(302, $unauthResp->getStatusCode());
        self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($unauthResp);

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET /admin/appearance lists both default and custom_dark themes and shows default settings
        $initialResp = $this->get('/admin/appearance', $cookie);
        self::assertSame(200, $initialResp->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $initialResp->getHeaderLine('Content-Type'));
        self::assertSecurityHeadersPresent($initialResp);

        $initialHtml = (string) $initialResp->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="light" data-accent="blue">', $initialHtml);
        self::assertStringContainsString('PhrameCMS Default', $initialHtml);
        self::assertStringContainsString('value="default"', $initialHtml);
        self::assertStringContainsString('Custom Dark', $initialHtml);
        self::assertStringContainsString('value="custom_dark"', $initialHtml);
        self::assertStringContainsString('name="color_scheme"', $initialHtml);
        self::assertStringContainsString('value="light"', $initialHtml);
        self::assertStringContainsString('value="dark"', $initialHtml);
        self::assertStringContainsString('value="auto"', $initialHtml);
        self::assertStringContainsString('System Auto', $initialHtml);
        self::assertStringContainsString('name="accent"', $initialHtml);
        foreach (['blue', 'indigo', 'teal', 'emerald', 'violet', 'amber', 'rose'] as $accentId) {
            self::assertStringContainsString(sprintf('value="%s"', $accentId), $initialHtml);
            self::assertStringContainsString(sprintf('accent-swatch-%s', $accentId), $initialHtml);
        }
        self::assertStringContainsString('Using defaults', $initialHtml);
        self::assertStringContainsString('value="PhrameCMS"', $initialHtml);
        self::assertStringNotContainsString('href="/admin/assets/custom_dark.css"', $initialHtml);
        self::assertStringContainsString('Brand Name<span class="form-required" aria-hidden="true">*</span>', $initialHtml);
        self::assertStringContainsString('class="muted-text card-intro"', $initialHtml);

        $saveBtnPos = strpos($initialHtml, 'Save Appearance Settings');
        $previewBtnPos = strpos($initialHtml, 'Preview Changes (Dry Run)');
        self::assertNotFalse($saveBtnPos);
        self::assertNotFalse($previewBtnPos);
        self::assertLessThan($previewBtnPos, $saveBtnPos, 'Primary CTA must precede Dry-Run Preview button.');

        // custom_dark.css is not served while default theme is active
        $assetBefore = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/custom_dark.css'),
        );
        self::assertSame(404, $assetBefore->getStatusCode());

        // 2. POST /admin/appearance with dry_run=1 previews diff without switching active theme, scheme, or accent
        $dryRunResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'theme' => 'custom_dark',
            'brand_name' => 'Dark Editorial',
            'color_scheme' => 'dark',
            'accent' => 'emerald',
            'reason' => 'Preview dark switch',
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        self::assertSecurityHeadersPresent($dryRunResp);

        $dryRunHtml = (string) $dryRunResp->getBody();
        self::assertStringContainsString('Dry-Run Preview — Update Appearance Settings', $dryRunHtml);
        self::assertStringContainsString('admin.settings', $dryRunHtml);
        self::assertStringContainsString('Apply Appearance Settings Live', $dryRunHtml);
        self::assertStringContainsString('Dark Editorial', $dryRunHtml);
        self::assertStringContainsString('name="color_scheme" value="dark"', $dryRunHtml);
        self::assertStringContainsString('name="accent" value="emerald"', $dryRunHtml);
        self::assertStringContainsString('<html lang="en" data-color-scheme="light" data-accent="blue">', $dryRunHtml);

        // Verify dry-run did NOT mutate active theme, color_scheme, accent, or brand name
        $dashAfterDryRun = $this->get('/admin', $cookie);
        self::assertSame(200, $dashAfterDryRun->getStatusCode());
        $dashAfterDryRunHtml = (string) $dashAfterDryRun->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="light" data-accent="blue">', $dashAfterDryRunHtml);
        self::assertStringContainsString('<title>Dashboard — PhrameCMS Admin</title>', $dashAfterDryRunHtml);
        self::assertStringNotContainsString('href="/admin/assets/custom_dark.css"', $dashAfterDryRunHtml);
        self::assertStringNotContainsString('Dark Editorial', $dashAfterDryRunHtml);

        // 3. Live POST /admin/appearance switches active theme, color_scheme, accent & brand_name via OperationBus
        $liveResp = $this->postUrlEncoded('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'custom_dark',
            'brand_name' => 'Dark Editorial',
            'color_scheme' => 'dark',
            'accent' => 'emerald',
            'reason' => 'Switch admin theme to Custom Dark',
        ]);
        self::assertSame(302, $liveResp->getStatusCode());
        self::assertSame('/admin/appearance?status=saved', $liveResp->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($liveResp);

        // Subsequent GET /admin/appearance?status=saved reflects new settings and configured state
        $savedResp = $this->get('/admin/appearance?status=saved', $cookie);
        self::assertSame(200, $savedResp->getStatusCode());
        $savedHtml = (string) $savedResp->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="dark" data-accent="emerald">', $savedHtml);
        self::assertStringContainsString('Appearance settings saved successfully.', $savedHtml);
        self::assertStringContainsString('Configured in <code>admin.settings</code>', $savedHtml);
        self::assertStringContainsString('Config hash:', $savedHtml);
        self::assertStringContainsString('href="/admin/assets/custom_dark.css"', $savedHtml);

        // Subsequent GET /admin immediately renders the new brand name, color scheme, accent, overridden layout block, and custom_dark stylesheet
        $dashAfterLive = $this->get('/admin', $cookie);
        self::assertSame(200, $dashAfterLive->getStatusCode());
        $dashAfterLiveHtml = (string) $dashAfterLive->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="dark" data-accent="emerald">', $dashAfterLiveHtml);
        self::assertStringContainsString('<title>Dashboard — Dark Editorial Admin</title>', $dashAfterLiveHtml);
        self::assertStringContainsString('data-theme-brand="custom_dark"', $dashAfterLiveHtml);
        self::assertStringContainsString('Dark Editorial (Dark)', $dashAfterLiveHtml);
        self::assertStringContainsString('href="/admin/assets/custom_dark.css"', $dashAfterLiveHtml);

        // Subsequent GET /admin/assets/custom_dark.css immediately serves the custom theme stylesheet
        $assetAfter = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/custom_dark.css'),
        );
        self::assertSame(200, $assetAfter->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $assetAfter->getHeaderLine('Content-Type'));
        self::assertSame(':root { --admin-bg: #0b1120; }', (string) $assetAfter->getBody());

        // Login, one-time login, and error pages also inherit the updated color_scheme & accent immediately
        $loginAfter = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $loginAfter->getStatusCode());
        $loginAfterHtml = (string) $loginAfter->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="dark" data-accent="emerald">', $loginAfterHtml);
        self::assertStringContainsString('<title>Sign in — Dark Editorial Admin</title>', $loginAfterHtml);
        self::assertStringContainsString('href="/admin/assets/custom_dark.css"', $loginAfterHtml);

        $oneTimeAfter = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/invalid-test-token'),
        );
        self::assertSame(400, $oneTimeAfter->getStatusCode());
        self::assertStringContainsString('<html lang="en" data-color-scheme="dark" data-accent="emerald">', (string) $oneTimeAfter->getBody());

        [$noConfigCookie] = $this->login('no_config_user', 'noconfig-password');
        $errorAfter = $this->get('/admin/appearance', $noConfigCookie);
        self::assertSame(403, $errorAfter->getStatusCode());
        self::assertStringContainsString('<html lang="en" data-color-scheme="dark" data-accent="emerald">', (string) $errorAfter->getBody());

        // Verify immutable snapshot + audit log entry were recorded
        $adminContext = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'user_admin', type: ActorType::Human, roleIds: ['role_admin']),
            correlationId: 'test-verify-snapshot',
        );
        $snapshotsResult = $this->operationBus->execute(new OperationRequest(
            operation: 'config.snapshots',
            input: ['limit' => 10],
            context: $adminContext,
        ));
        $snapshots = $snapshotsResult->data['snapshots'] ?? null;
        self::assertIsArray($snapshots);
        self::assertCount(1, $snapshots);
        $firstSnapshot = $snapshots[0] ?? null;
        self::assertIsArray($firstSnapshot);
        $snapshotId = $firstSnapshot['id'] ?? null;
        self::assertIsString($snapshotId);
        self::assertSame('Switch admin theme to Custom Dark', $firstSnapshot['reason'] ?? null);

        $auditResult = $this->operationBus->execute(new OperationRequest(
            operation: 'audit.list',
            input: ['operation' => 'config.set', 'limit' => 10],
            context: $adminContext,
        ));
        $auditEntries = $auditResult->data['records'] ?? null;
        self::assertIsArray($auditEntries);
        $liveRecords = array_values(array_filter(
            $auditEntries,
            static fn(mixed $record): bool => is_array($record)
                && ($record['target'] ?? null) === 'admin.settings'
                && ($record['dry_run'] ?? null) === false
                && ($record['success'] ?? null) === true,
        ));
        self::assertCount(1, $liveRecords);
        self::assertIsArray($liveRecords[0]);
        self::assertSame(ActorType::Human->value, $liveRecords[0]['actor_type'] ?? null);
        self::assertSame('user_admin', $liveRecords[0]['actor_id'] ?? null);

        // Re-submitting unchanged values redirects cleanly with status=unchanged
        $unchangedResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'custom_dark',
            'brand_name' => 'Dark Editorial',
            'color_scheme' => 'dark',
            'accent' => 'emerald',
        ]);
        self::assertSame(302, $unchangedResp->getStatusCode());
        self::assertSame('/admin/appearance?status=unchanged', $unchangedResp->getHeaderLine('Location'));

        $unchangedPage = $this->get('/admin/appearance?status=unchanged', $cookie);
        self::assertStringContainsString('No changes detected', (string) $unchangedPage->getBody());

        // Export & diff via config.* operations
        $this->operationBus->execute(new OperationRequest(
            operation: 'config.export',
            input: ['delete_extra' => true],
            context: $adminContext,
        ));
        self::assertSame(
            [
                'accent' => 'emerald',
                'brand_name' => 'Dark Editorial',
                'color_scheme' => 'dark',
                'theme' => 'custom_dark',
            ],
            $this->syncStorage->read('admin.settings'),
        );

        $diffAfterExport = $this->operationBus->execute(new OperationRequest(
            operation: 'config.diff',
            input: [],
            context: $adminContext,
        ));
        self::assertTrue($diffAfterExport->data['empty']);

        // Rollback via config.rollback immediately reverts active theme, color_scheme, accent & brand name on GET /admin
        $this->operationBus->execute(new OperationRequest(
            operation: 'config.rollback',
            input: ['snapshot_id' => $snapshotId],
            context: $adminContext,
        ));

        $dashAfterRollback = $this->get('/admin', $cookie);
        self::assertSame(200, $dashAfterRollback->getStatusCode());
        $dashAfterRollbackHtml = (string) $dashAfterRollback->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="light" data-accent="blue">', $dashAfterRollbackHtml);
        self::assertStringContainsString('<title>Dashboard — PhrameCMS Admin</title>', $dashAfterRollbackHtml);
        self::assertStringNotContainsString('href="/admin/assets/custom_dark.css"', $dashAfterRollbackHtml);
        self::assertStringNotContainsString('data-theme-brand="custom_dark"', $dashAfterRollbackHtml);

        $assetAfterRollback = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/custom_dark.css'),
        );
        self::assertSame(404, $assetAfterRollback->getStatusCode());

        // Legacy payload with only {theme, brand_name} validates cleanly via config.set and renders default light/blue
        $this->operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'default',
                    'brand_name' => 'Legacy Brand',
                ],
            ],
            context: $adminContext,
        ));
        $legacyDash = $this->get('/admin', $cookie);
        self::assertSame(200, $legacyDash->getStatusCode());
        $legacyDashHtml = (string) $legacyDash->getBody();
        self::assertStringContainsString('<html lang="en" data-color-scheme="light" data-accent="blue">', $legacyDashHtml);
        self::assertStringContainsString('<title>Dashboard — Legacy Brand Admin</title>', $legacyDashHtml);

        // Switching to System Auto + Rose accent renders immediately
        $autoResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'default',
            'brand_name' => 'Auto Brand',
            'color_scheme' => 'auto',
            'accent' => 'rose',
        ]);
        self::assertSame(302, $autoResp->getStatusCode());
        $autoDash = $this->get('/admin', $cookie);
        self::assertStringContainsString('<html lang="en" data-color-scheme="auto" data-accent="rose">', (string) $autoDash->getBody());
    }

    public function testValidationErrorsReturn422AndPreserveSubmittedInput(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Unknown theme ID -> 422
        $unknownThemeResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'nonexistent_theme',
            'brand_name' => 'My Brand',
        ]);
        self::assertSame(422, $unknownThemeResp->getStatusCode());
        self::assertSecurityHeadersPresent($unknownThemeResp);
        $unknownHtml = (string) $unknownThemeResp->getBody();
        self::assertStringContainsString('Unknown admin theme &quot;nonexistent_theme&quot;', $unknownHtml);
        self::assertStringContainsString('value="My Brand"', $unknownHtml);

        // 2. Empty theme ID -> 422
        $emptyThemeResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => '',
            'brand_name' => 'My Brand',
        ]);
        self::assertSame(422, $emptyThemeResp->getStatusCode());
        self::assertStringContainsString('Please select an installed admin theme.', (string) $emptyThemeResp->getBody());

        // 3. Empty brand_name -> 422 via AdminSettingsSchemaProvider validation
        $emptyBrandResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'default',
            'brand_name' => '   ',
        ]);
        self::assertSame(422, $emptyBrandResp->getStatusCode());
        self::assertStringContainsString('/brand_name', (string) $emptyBrandResp->getBody());

        // 4. Overly long brand_name (>100 chars) -> 422 via AdminSettingsSchemaProvider validation
        $longBrandResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'default',
            'brand_name' => str_repeat('X', 101),
        ]);
        self::assertSame(422, $longBrandResp->getStatusCode());
        self::assertStringContainsString('/brand_name', (string) $longBrandResp->getBody());

        // 5. Invalid color_scheme -> 422 via AdminSettingsSchemaProvider enum validation
        $invalidSchemeResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'default',
            'brand_name' => 'My Brand',
            'color_scheme' => 'neon',
            'accent' => 'blue',
        ]);
        self::assertSame(422, $invalidSchemeResp->getStatusCode());
        self::assertStringContainsString('/color_scheme', (string) $invalidSchemeResp->getBody());

        // 6. Invalid accent (arbitrary hex rejected) -> 422 via AdminSettingsSchemaProvider enum validation
        $invalidAccentResp = $this->post('/admin/appearance', $cookie, [
            '_csrf' => $csrf,
            'theme' => 'default',
            'brand_name' => 'My Brand',
            'color_scheme' => 'dark',
            'accent' => '#ff00ff',
        ]);
        self::assertSame(422, $invalidAccentResp->getStatusCode());
        $invalidAccentHtml = (string) $invalidAccentResp->getBody();
        self::assertStringContainsString('/accent', $invalidAccentHtml);
        self::assertStringContainsString('value="My Brand"', $invalidAccentHtml);
    }

    public function testEnforcesRbacAndCsrfProtection(): void
    {
        // 1. Role with config.read ONLY can view GET /admin/appearance (200) but POST returns 403
        [$readerCookie, $readerCsrf] = $this->login('config_reader', 'reader-password');

        $readerGet = $this->get('/admin/appearance', $readerCookie);
        self::assertSame(200, $readerGet->getStatusCode());
        self::assertSecurityHeadersPresent($readerGet);

        $readerPost = $this->post('/admin/appearance', $readerCookie, [
            '_csrf' => $readerCsrf,
            'theme' => 'custom_dark',
            'brand_name' => 'Unauthorized Brand',
        ]);
        self::assertSame(403, $readerPost->getStatusCode());
        self::assertSecurityHeadersPresent($readerPost);
        self::assertStringContainsString('Permission Denied', (string) $readerPost->getBody());

        // 2. Role with NO config permissions receives 403 on both GET and POST
        [$viewerCookie, $viewerCsrf] = $this->login('no_config_user', 'noconfig-password');

        $viewerGet = $this->get('/admin/appearance', $viewerCookie);
        self::assertSame(403, $viewerGet->getStatusCode());

        $viewerPost = $this->post('/admin/appearance', $viewerCookie, [
            '_csrf' => $viewerCsrf,
            'theme' => 'default',
            'brand_name' => 'Nope',
        ]);
        self::assertSame(403, $viewerPost->getStatusCode());

        // 3. Authorized admin submitting POST without _csrf or with wrong _csrf -> 403
        [$adminCookie, $_adminCsrf] = $this->login('admin', 'admin-password');

        $missingCsrf = $this->post('/admin/appearance', $adminCookie, [
            'theme' => 'custom_dark',
            'brand_name' => 'No CSRF',
        ]);
        self::assertSame(403, $missingCsrf->getStatusCode());
        self::assertSecurityHeadersPresent($missingCsrf);

        $invalidCsrf = $this->post('/admin/appearance', $adminCookie, [
            '_csrf' => 'invalid-csrf-token',
            'theme' => 'custom_dark',
            'brand_name' => 'Bad CSRF',
        ]);
        self::assertSame(403, $invalidCsrf->getStatusCode());
        self::assertSecurityHeadersPresent($invalidCsrf);

        // Verify none of the rejected requests modified active theme
        $dashResp = $this->get('/admin', $adminCookie);
        self::assertStringContainsString('<title>Dashboard — PhrameCMS Admin</title>', (string) $dashResp->getBody());
    }

    public function testInvalidThemeSubmissionEnforcesWriteRbacBeforeValidationWithoutAuditEntries(): void
    {
        // 1. config.write-only actor (no config.read) submitting invalid/empty theme receives 422
        [$writerCookie, $writerCsrf] = $this->login('config_writer', 'writer-password');

        $writerInvalid = $this->post('/admin/appearance', $writerCookie, [
            '_csrf' => $writerCsrf,
            'theme' => 'nonexistent_theme',
            'brand_name' => 'Writer Brand',
            'reason' => 'Testing invalid theme',
        ]);
        self::assertSame(422, $writerInvalid->getStatusCode());
        self::assertSecurityHeadersPresent($writerInvalid);
        $writerInvalidHtml = (string) $writerInvalid->getBody();
        self::assertStringContainsString('Unknown admin theme &quot;nonexistent_theme&quot;', $writerInvalidHtml);
        self::assertStringContainsString('value="Writer Brand"', $writerInvalidHtml);

        $writerEmpty = $this->post('/admin/appearance', $writerCookie, [
            '_csrf' => $writerCsrf,
            'theme' => '',
            'brand_name' => 'Writer Empty Brand',
        ]);
        self::assertSame(422, $writerEmpty->getStatusCode());
        self::assertStringContainsString('Please select an installed admin theme.', (string) $writerEmpty->getBody());

        // 2. Scoped config.admin.settings.write-only actor submitting invalid theme also receives 422
        [$scopedCookie, $scopedCsrf] = $this->login('scoped_config_writer', 'scoped-writer-password');

        $scopedInvalid = $this->post('/admin/appearance', $scopedCookie, [
            '_csrf' => $scopedCsrf,
            'theme' => 'nonexistent_theme',
            'brand_name' => 'Scoped Brand',
        ]);
        self::assertSame(422, $scopedInvalid->getStatusCode());
        self::assertStringContainsString('Unknown admin theme &quot;nonexistent_theme&quot;', (string) $scopedInvalid->getBody());

        // 3. config.read-only actor submitting invalid/empty theme receives 403 (not 422)
        [$readerCookie, $readerCsrf] = $this->login('config_reader', 'reader-password');

        $readerInvalid = $this->post('/admin/appearance', $readerCookie, [
            '_csrf' => $readerCsrf,
            'theme' => 'nonexistent_theme',
            'brand_name' => 'Reader Brand',
        ]);
        self::assertSame(403, $readerInvalid->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $readerInvalid->getBody());

        $readerEmpty = $this->post('/admin/appearance', $readerCookie, [
            '_csrf' => $readerCsrf,
            'theme' => '',
            'brand_name' => 'Reader Brand',
        ]);
        self::assertSame(403, $readerEmpty->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $readerEmpty->getBody());

        // 4. Actor with neither config.read nor config.write submitting invalid/empty theme receives 403 (not 422)
        [$noConfigCookie, $noConfigCsrf] = $this->login('no_config_user', 'noconfig-password');

        $noConfigInvalid = $this->post('/admin/appearance', $noConfigCookie, [
            '_csrf' => $noConfigCsrf,
            'theme' => 'nonexistent_theme',
            'brand_name' => 'No Config Brand',
        ]);
        self::assertSame(403, $noConfigInvalid->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $noConfigInvalid->getBody());

        $noConfigEmpty = $this->post('/admin/appearance', $noConfigCookie, [
            '_csrf' => $noConfigCsrf,
            'theme' => '',
            'brand_name' => 'No Config Brand',
        ]);
        self::assertSame(403, $noConfigEmpty->getStatusCode());
        self::assertStringContainsString('Permission Denied', (string) $noConfigEmpty->getBody());

        // 5. Verify zero config.set audit records were emitted across all invalid-theme requests
        $adminContext = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'user_admin', type: ActorType::Human, roleIds: ['role_admin']),
            correlationId: 'test-verify-zero-config-set-audits',
        );
        $auditResult = $this->operationBus->execute(new OperationRequest(
            operation: 'audit.list',
            input: ['operation' => 'config.set', 'limit' => 50],
            context: $adminContext,
        ));
        self::assertSame([], $auditResult->data['records'] ?? null);

        // 6. Scoped writer can still save a valid theme (302)
        $scopedValid = $this->post('/admin/appearance', $scopedCookie, [
            '_csrf' => $scopedCsrf,
            'theme' => 'custom_dark',
            'brand_name' => 'Scoped Brand',
        ]);
        self::assertSame(302, $scopedValid->getStatusCode());
        self::assertSame('/admin/appearance?status=saved', $scopedValid->getHeaderLine('Location'));

        // 7. Direct controller with policyEnforcer: null skips pre-check and returns 422 on invalid theme
        $container = $this->kernel->container();
        /** @var ThemeRegistry<AdminThemeInterface> $themeRegistry */
        $themeRegistry = $container->get(AdminModule::THEME_REGISTRY_SERVICE);
        $responder = $container->get(AdminResponder::class);
        self::assertInstanceOf(ThemeRegistry::class, $themeRegistry);
        self::assertInstanceOf(AdminResponder::class, $responder);

        $controllerWithoutEnforcer = new AppearanceAdminController(
            operationBus: $this->operationBus,
            themeRegistry: $themeRegistry,
            responder: $responder,
            policyEnforcer: null,
        );
        $directResp = $controllerWithoutEnforcer->update(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/appearance')
                ->withAttribute(
                    BearerAuthMiddleware::ACTOR_ATTRIBUTE,
                    new AuthenticatedActor(id: 'user_no_config', type: ActorType::Human, roleIds: ['role_no_config']),
                )
                ->withParsedBody([
                    'theme' => 'nonexistent_theme',
                    'brand_name' => 'Direct Brand',
                ]),
        );
        self::assertSame(422, $directResp->getStatusCode());
    }

    public function testLoginDoesNotCrashWhenConfigStorageThrowsOnUninstalledDatabase(): void
    {
        $uninstalledStorage = new class implements ConfigStorageInterface {
            public function exists(string $name): bool
            {
                throw new RuntimeException('SQLSTATE[HY000]: no such table: phrame_config');
            }

            public function read(string $name): ?array
            {
                throw new RuntimeException('SQLSTATE[HY000]: no such table: phrame_config');
            }

            public function write(string $name, array $data): void
            {
                throw new RuntimeException('SQLSTATE[HY000]: no such table: phrame_config');
            }

            public function delete(string $name): void
            {
                throw new RuntimeException('SQLSTATE[HY000]: no such table: phrame_config');
            }

            public function listAll(string $prefix = ''): array
            {
                return [];
            }

            public function readAll(string $prefix = ''): array
            {
                return [];
            }
        };

        $freshKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(storage: $uninstalledStorage),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
        ]);
        $freshKernel->boot();

        $freshHttp = $freshKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $freshHttp);

        $loginResponse = $freshHttp->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $loginResponse->getStatusCode());
        self::assertSecurityHeadersPresent($loginResponse);
        $loginHtml = (string) $loginResponse->getBody();
        self::assertStringContainsString('<title>Sign in — PhrameCMS Admin</title>', $loginHtml);
        self::assertStringContainsString('href="/admin/assets/admin.css"', $loginHtml);
    }

    public function testAppearanceTemplateSatisfiesSecurityInvariantsAndControllerRequiresActor(): void
    {
        $templatePaths = [
            dirname(__DIR__, 2) . '/templates/appearance/index.html.twig',
            dirname(__DIR__, 2) . '/templates/layout.html.twig',
            dirname(__DIR__, 2) . '/templates/login.html.twig',
            dirname(__DIR__, 2) . '/templates/login_one_time.html.twig',
            dirname(__DIR__, 2) . '/templates/error.html.twig',
        ];

        foreach ($templatePaths as $templatePath) {
            self::assertFileExists($templatePath);

            $source = file_get_contents($templatePath);
            self::assertIsString($source);
            self::assertStringNotContainsString('|raw', $source);
            self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/i', $source);
            self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $source);
            self::assertStringNotContainsString('https://', $source);
            self::assertStringNotContainsString('http://', $source);
        }

        $cssPath = dirname(__DIR__, 2) . '/assets/admin.css';
        $css = file_get_contents($cssPath);
        self::assertIsString($css);
        self::assertStringContainsString('[data-color-scheme="dark"]', $css);
        self::assertStringContainsString('@media (prefers-color-scheme: dark)', $css);
        self::assertStringContainsString('[data-color-scheme="auto"]', $css);
        foreach (['blue', 'indigo', 'teal', 'emerald', 'violet', 'amber', 'rose'] as $accentId) {
            self::assertStringContainsString(sprintf('[data-accent="%s"]', $accentId), $css);
        }

        $controller = $this->kernel->container()->get(AppearanceAdminController::class);
        self::assertInstanceOf(AppearanceAdminController::class, $controller);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Authenticated actor is required');

        $controller->index($this->psr17->createServerRequest('GET', 'http://localhost/admin/appearance'));
    }

    public function testPublicSiteThemeSectionIsHiddenWhenHeadlessAndWorksEndToEndWhenSiteThemesAreInstalled(): void
    {
        // 1. Headless install (default setUp has zero SiteThemeInterface themes):
        //    Public Site Theme section MUST NOT render on GET /admin/appearance,
        //    and POST /admin/appearance/site returns 422 cleanly.
        [$headlessCookie, $headlessCsrf] = $this->login('admin', 'admin-password');
        $headlessResp = $this->get('/admin/appearance', $headlessCookie);
        self::assertSame(200, $headlessResp->getStatusCode());
        $headlessHtml = (string) $headlessResp->getBody();
        self::assertStringNotContainsString('Public Site Theme', $headlessHtml);
        self::assertStringNotContainsString('/admin/appearance/site', $headlessHtml);

        $headlessPost = $this->post('/admin/appearance/site', $headlessCookie, [
            '_csrf' => $headlessCsrf,
            'theme' => 'starter',
            'site_name' => 'Headless Site',
        ]);
        self::assertSame(422, $headlessPost->getStatusCode());
        self::assertStringContainsString('No public site themes are installed.', (string) $headlessPost->getBody());

        // 2. Site with installed SiteThemeInterface themes: renders Public Site Theme card,
        //    supports dry-run diff preview, live save via OperationBus, unknown theme 422, and RBAC 403.
        $starterTheme = self::createSiteTheme('starter', 'Starter Public Theme', ['/theme/assets/starter.css']);
        $editorialTheme = self::createSiteTheme('editorial', 'Editorial Public Theme', ['/theme/assets/editorial.css']);

        $siteThemesModule = new class ([$starterTheme, $editorialTheme]) implements ModuleInterface {
            /**
             * @param list<SiteThemeInterface> $themes
             */
            public function __construct(private readonly array $themes) {}

            public function name(): string
            {
                return 'test.site_themes';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                foreach ($this->themes as $index => $theme) {
                    $builder->singleton(
                        'test.site_themes.theme_' . $index,
                        static fn(): SiteThemeInterface => $theme,
                        [SiteThemeInterface::SERVICE_TAG],
                    );
                }
            }

            public function boot(ContainerInterface $container): void {}
        };

        $siteKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(defaultSiteTheme: 'editorial'),
            new FormModule(),
            new AdminModule(),
            $siteThemesModule,
        ]);
        $siteKernel->boot();

        $siteContainer = $siteKernel->container();
        $siteHttp = $siteContainer->get(HttpKernel::class);
        $siteBus = $siteContainer->get(OperationBus::class);
        $roles = $siteContainer->get(RoleRepositoryInterface::class);
        $users = $siteContainer->get(UserRepositoryInterface::class);
        $sessions = $siteContainer->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(HttpKernel::class, $siteHttp);
        self::assertInstanceOf(OperationBus::class, $siteBus);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $sessions);

        $now = new DateTimeImmutable('2026-12-01T10:00:00Z', new DateTimeZone('UTC'));
        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_reader', name: 'reader', label: 'Reader', permissions: ['config.read']));
        $users->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.test',
            passwordHash: TestPasswordHasher::hash('admin-password'),
            roleIds: ['role_admin'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));
        $users->save(new User(
            id: 'usr_reader',
            username: 'reader',
            email: 'reader@example.test',
            passwordHash: TestPasswordHasher::hash('reader-password'),
            roleIds: ['role_reader'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));

        $adminSession = $sessions->loginWithPassword('admin', 'admin-password');
        $readerSession = $sessions->loginWithPassword('reader', 'reader-password');

        // GET /admin/appearance renders Public Site Theme section + both installed site themes
        $pageResp = $siteHttp->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/appearance')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken]),
        );
        self::assertSame(200, $pageResp->getStatusCode());
        $pageHtml = (string) $pageResp->getBody();
        self::assertStringContainsString('Public Site Theme', $pageHtml);
        self::assertStringContainsString('action="/admin/appearance/site"', $pageHtml);
        self::assertStringContainsString('Starter Public Theme', $pageHtml);
        self::assertStringContainsString('Editorial Public Theme', $pageHtml);
        self::assertStringContainsString('Installed Public Site Themes (2)', $pageHtml);

        // Unauthorized reader POST /admin/appearance/site -> 403 Forbidden
        $forbiddenResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $readerSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $readerSession->session->csrfToken,
                    'theme' => 'starter',
                    'site_name' => 'Unauthorized',
                ]),
        );
        self::assertSame(403, $forbiddenResp->getStatusCode());

        // Unknown site theme -> 422 Unprocessable Content
        $invalidResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $adminSession->session->csrfToken,
                    'theme' => 'nonexistent_site_theme',
                    'site_name' => 'Acme Public',
                ]),
        );
        self::assertSame(422, $invalidResp->getStatusCode());
        self::assertStringContainsString('Unknown site theme', (string) $invalidResp->getBody());

        // Dry-run preview renders diff preview targeting /admin/appearance/site without persisting
        $dryRunResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $adminSession->session->csrfToken,
                    'theme' => 'editorial',
                    'site_name' => 'Acme Editorial',
                    'reason' => 'Preview editorial site theme',
                    'dry_run' => '1',
                ]),
        );
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunHtml = (string) $dryRunResp->getBody();
        self::assertStringContainsString('Dry-Run Preview — Update Public Site Appearance Settings', $dryRunHtml);
        self::assertStringContainsString('Apply Public Site Settings Live', $dryRunHtml);

        $beforeSave = $siteBus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'site.settings'],
            context: new ExecutionContext(new AuthenticatedActor('usr_admin', ActorType::Human, scopes: ['*']), correlationId: 'check-before-site-save'),
        ));
        self::assertFalse($beforeSave->data['exists'] ?? true);

        // Live save persists site.settings via OperationBus and redirects to ?status=site_saved
        $saveResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $adminSession->session->csrfToken,
                    'theme' => 'editorial',
                    'site_name' => 'Acme Editorial',
                    'reason' => 'Activate editorial theme',
                ]),
        );
        self::assertSame(302, $saveResp->getStatusCode());
        self::assertSame('/admin/appearance?status=site_saved', $saveResp->getHeaderLine('Location'));

        $afterSave = $siteBus->execute(new OperationRequest(
            operation: 'config.get',
            input: ['name' => 'site.settings'],
            context: new ExecutionContext(new AuthenticatedActor('usr_admin', ActorType::Human, scopes: ['*']), correlationId: 'check-after-site-save'),
        ));
        self::assertTrue($afterSave->data['exists'] ?? false);
        self::assertSame(['site_name' => 'Acme Editorial', 'theme' => 'editorial'], $afterSave->data['data'] ?? null);

        // Saving identical values redirects to ?status=site_unchanged
        $unchangedResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $adminSession->session->csrfToken,
                    'theme' => 'editorial',
                    'site_name' => 'Acme Editorial',
                ]),
        );
        self::assertSame(302, $unchangedResp->getStatusCode());
        self::assertSame('/admin/appearance?status=site_unchanged', $unchangedResp->getHeaderLine('Location'));

        // Saving empty theme persists theme: null and falls back to ThemeModule::$defaultSiteTheme ('editorial')
        $resetResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $adminSession->session->csrfToken,
                    'theme' => '',
                    'site_name' => 'Acme Editorial',
                ]),
        );
        self::assertSame(302, $resetResp->getStatusCode());
        self::assertSame('/admin/appearance?status=site_saved', $resetResp->getHeaderLine('Location'));

        $afterResetPage = $siteHttp->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/appearance')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken]),
        );
        self::assertSame(200, $afterResetPage->getStatusCode());
        $afterResetHtml = (string) $afterResetPage->getBody();
        self::assertStringContainsString('— Default (Auto) —', $afterResetHtml);
        self::assertStringContainsString('Active site theme: <strong>Editorial Public Theme</strong> (<code>editorial</code>).', $afterResetHtml);
    }

    public function testPublicSiteAppearanceRbacBeforeValidationWriteOnlyFlowsErrorHandlingAndActiveBadge(): void
    {
        // 1. Headless mode (zero site themes installed): unauthorized reader gets 403 (RBAC before 422),
        //    while write-only actor (config.write without config.read) gets 422 "No public site themes are installed."
        [$readerCookie, $readerCsrf] = $this->login('config_reader', 'reader-password');
        // Headless kernel omits "View Site" navigation link on /admin dashboard
        $headlessDashboard = $this->get('/admin', $readerCookie);
        self::assertSame(200, $headlessDashboard->getStatusCode());
        $headlessDashboardHtml = (string) $headlessDashboard->getBody();
        self::assertStringNotContainsString('data-view-site-link', $headlessDashboardHtml);
        self::assertStringNotContainsString('View Site', $headlessDashboardHtml);

        $headlessUnauthorized = $this->post('/admin/appearance/site', $readerCookie, [
            '_csrf' => $readerCsrf,
            'theme' => 'nonexistent_theme',
            'site_name' => 'Headless Unauthorized',
        ]);
        self::assertSame(403, $headlessUnauthorized->getStatusCode());
        self::assertStringNotContainsString('No public site themes are installed.', (string) $headlessUnauthorized->getBody());

        [$writerCookie, $writerCsrf] = $this->login('config_writer', 'writer-password');
        $headlessWriteOnly = $this->post('/admin/appearance/site', $writerCookie, [
            '_csrf' => $writerCsrf,
            'theme' => 'starter',
            'site_name' => 'Headless Write Only',
        ]);
        self::assertSame(422, $headlessWriteOnly->getStatusCode());
        self::assertStringContainsString('No public site themes are installed.', (string) $headlessWriteOnly->getBody());

        // 2. Site-theme-enabled kernel with two installed themes
        $starterTheme = self::createSiteTheme('starter', 'Starter Public Theme', ['/themes/starter/site.css']);
        $editorialTheme = self::createSiteTheme('editorial', 'Editorial Public Theme', ['/themes/editorial/site.css']);

        $siteThemesModule = new class ($starterTheme, $editorialTheme) implements ModuleInterface {
            public function __construct(
                private readonly SiteThemeInterface $starter,
                private readonly SiteThemeInterface $editorial,
            ) {}

            public function name(): string
            {
                return 'test.site_themes_coverage';
            }

            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $starter = $this->starter;
                $editorial = $this->editorial;
                $builder->singleton('test.site_theme.starter', static fn(): SiteThemeInterface => $starter, [SiteThemeInterface::SERVICE_TAG]);
                $builder->singleton('test.site_theme.editorial', static fn(): SiteThemeInterface => $editorial, [SiteThemeInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $siteKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(defaultSiteTheme: 'editorial'),
            new FormModule(),
            new AdminModule(secureCookie: false),
            $siteThemesModule,
        ]);
        $siteKernel->boot();

        $siteContainer = $siteKernel->container();
        $siteHttp = $siteContainer->get(HttpKernel::class);
        $roles = $siteContainer->get(RoleRepositoryInterface::class);
        $users = $siteContainer->get(UserRepositoryInterface::class);
        $sessions = $siteContainer->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(HttpKernel::class, $siteHttp);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $sessions);

        $now = new DateTimeImmutable('2026-12-12T08:00:00Z', new DateTimeZone('UTC'));
        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_reader', name: 'reader', label: 'Reader', permissions: ['config.read']));
        $roles->save(new Role(id: 'role_writer', name: 'writer', label: 'Writer Only', permissions: ['config.write']));

        $users->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.test',
            passwordHash: TestPasswordHasher::hash('admin-password'),
            roleIds: ['role_admin'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));
        $users->save(new User(
            id: 'usr_reader',
            username: 'reader',
            email: 'reader@example.test',
            passwordHash: TestPasswordHasher::hash('reader-password'),
            roleIds: ['role_reader'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));
        $users->save(new User(
            id: 'usr_writer',
            username: 'writer',
            email: 'writer@example.test',
            passwordHash: TestPasswordHasher::hash('writer-password'),
            roleIds: ['role_writer'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));

        $adminSession = $sessions->loginWithPassword('admin', 'admin-password');
        $readerSession = $sessions->loginWithPassword('reader', 'reader-password');
        $writerSession = $sessions->loginWithPassword('writer', 'writer-password');

        // Site-theme-enabled kernel renders conditional "View Site" link on /admin dashboard
        $siteDashboardResp = $siteHttp->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken]),
        );
        self::assertSame(200, $siteDashboardResp->getStatusCode());
        $siteDashboardHtml = (string) $siteDashboardResp->getBody();
        self::assertStringContainsString('data-view-site-link', $siteDashboardHtml);
        self::assertStringContainsString('href="/"', $siteDashboardHtml);
        self::assertStringContainsString('target="_blank"', $siteDashboardHtml);
        self::assertStringContainsString('rel="noopener noreferrer"', $siteDashboardHtml);
        self::assertStringContainsString('<span class="admin-nav-label">View Site</span>', $siteDashboardHtml);

        // Unauthorized reader submitting an unknown theme receives 403 (RBAC checked before theme validation)
        $unauthorizedUnknownTheme = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $readerSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $readerSession->session->csrfToken,
                    'theme' => 'nonexistent_site_theme',
                    'site_name' => 'Unauthorized',
                ]),
        );
        self::assertSame(403, $unauthorizedUnknownTheme->getStatusCode());
        self::assertStringNotContainsString('Unknown site theme', (string) $unauthorizedUnknownTheme->getBody());

        // Write-only actor (without config.read) submitting unknown theme gets 422 with preserved form inputs
        $writeOnlyUnknown = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $writerSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $writerSession->session->csrfToken,
                    'theme' => 'nonexistent_site_theme',
                    'site_name' => 'Preserved Unknown Site Name',
                    'reason' => 'Preserved Unknown Reason',
                ]),
        );
        self::assertSame(422, $writeOnlyUnknown->getStatusCode());
        $writeOnlyUnknownHtml = (string) $writeOnlyUnknown->getBody();
        self::assertStringContainsString('Unknown site theme', $writeOnlyUnknownHtml);
        self::assertStringContainsString('value="Preserved Unknown Site Name"', $writeOnlyUnknownHtml);
        self::assertStringContainsString('value="Preserved Unknown Reason"', $writeOnlyUnknownHtml);

        // Write-only actor triggering ConfigValidationException (empty site_name) gets 422 with preserved inputs
        $configValidationResp = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $writerSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $writerSession->session->csrfToken,
                    'theme' => 'starter',
                    'site_name' => '',
                    'reason' => 'Preserved Validation Reason',
                ]),
        );
        self::assertSame(422, $configValidationResp->getStatusCode());
        $configValidationHtml = (string) $configValidationResp->getBody();
        self::assertStringContainsString('Public site appearance update failed:', $configValidationHtml);
        self::assertStringContainsString('value="Preserved Validation Reason"', $configValidationHtml);

        // Write-only actor dry-run preview succeeds (200) without config.read
        $writeOnlyDryRun = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $writerSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $writerSession->session->csrfToken,
                    'theme' => 'starter',
                    'site_name' => 'Writer Preview Site',
                    'reason' => 'Preview without config.read',
                    'dry_run' => '1',
                ]),
        );
        self::assertSame(200, $writeOnlyDryRun->getStatusCode());
        $writeOnlyDryRunHtml = (string) $writeOnlyDryRun->getBody();
        self::assertStringContainsString('Dry-Run Preview — Update Public Site Appearance Settings', $writeOnlyDryRunHtml);
        self::assertStringContainsString('name="reason" value="Preview without config.read"', $writeOnlyDryRunHtml);

        // Write-only actor live save persists starter theme and redirects to ?status=site_saved
        $writeOnlySave = $siteHttp->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $writerSession->plaintextToken])
                ->withParsedBody([
                    '_csrf' => $writerSession->session->csrfToken,
                    'theme' => 'starter',
                    'site_name' => 'Starter Live Site',
                    'reason' => 'Activate starter theme',
                ]),
        );
        self::assertSame(302, $writeOnlySave->getStatusCode());
        self::assertSame('/admin/appearance?status=site_saved', $writeOnlySave->getHeaderLine('Location'));

        // Verify snapshot reason was forwarded into config.set
        $siteBus = $siteContainer->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $siteBus);
        $snapshotsResult = $siteBus->execute(new OperationRequest(
            operation: 'config.snapshots',
            input: [],
            context: new ExecutionContext(
                actor: new AuthenticatedActor(id: 'usr_admin', type: ActorType::Human, roleIds: ['role_admin']),
                correlationId: 'verify-site-snapshot-reason',
            ),
        ));
        $snapshots = is_array($snapshotsResult->data['snapshots'] ?? null) ? $snapshotsResult->data['snapshots'] : [];
        self::assertNotEmpty($snapshots);
        $latestSnapshot = $snapshots[0] ?? null;
        self::assertIsArray($latestSnapshot);
        self::assertSame('Activate starter theme', $latestSnapshot['reason'] ?? null);

        // Active site theme indicator marks ONLY starter as Active and editorial as Available,
        // and the select control pre-selects the active site theme ("starter")
        $afterStarterPage = $siteHttp->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/appearance')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminSession->plaintextToken]),
        );
        self::assertSame(200, $afterStarterPage->getStatusCode());
        $afterStarterHtml = (string) $afterStarterPage->getBody();
        self::assertMatchesRegularExpression(
            '#<td><strong>Starter Public Theme</strong></td>\s*<td><code>starter</code></td>\s*<td>\s*<span class="badge badge-success">Active</span>#',
            $afterStarterHtml,
        );
        self::assertMatchesRegularExpression(
            '#<td><strong>Editorial Public Theme</strong></td>\s*<td><code>editorial</code></td>\s*<td>\s*<span class="badge badge-draft">Available</span>#',
            $afterStarterHtml,
        );
        self::assertMatchesRegularExpression(
            '#<option\s+value="starter"\s+selected\s*>Starter Public Theme \(starter\)</option>#',
            $afterStarterHtml,
        );
        self::assertStringNotContainsString('<option value="" selected>', $afterStarterHtml);

        // 3. Verify all remaining OperationBus catch blocks in AppearanceAdminController::updateSite()
        //    (AuthorizationException -> 403, ValidationException -> 422, ConfigException -> 422)
        $responder = $siteContainer->get(AdminResponder::class);
        $existingRegistry = $siteContainer->get(OperationRegistry::class);
        $adminThemeRegistry = $siteContainer->get(AdminModule::THEME_REGISTRY_SERVICE);
        $siteThemeRegistry = $siteContainer->get(ThemeModule::SITE_THEME_REGISTRY_SERVICE);
        self::assertInstanceOf(AdminResponder::class, $responder);
        self::assertInstanceOf(OperationRegistry::class, $existingRegistry);
        self::assertInstanceOf(ThemeRegistry::class, $adminThemeRegistry);
        self::assertInstanceOf(ThemeRegistry::class, $siteThemeRegistry);
        /** @var ThemeRegistry<AdminThemeInterface> $adminThemeRegistry */
        /** @var ThemeRegistry<SiteThemeInterface> $siteThemeRegistry */

        $actor = new AuthenticatedActor(id: 'usr_writer', type: ActorType::Human, roleIds: ['role_writer']);

        $makeThrowingController = static function (AuthorizationException|ValidationException|ConfigException $toThrow) use (
            $responder,
            $existingRegistry,
            $adminThemeRegistry,
            $siteThemeRegistry,
        ): AppearanceAdminController {
            $registry = new OperationRegistry();
            foreach ($existingRegistry->all() as $op) {
                if ($op->metadata()->name !== 'config.set') {
                    $registry->register($op);
                }
            }
            $registry->register(new class ($toThrow) implements OperationInterface {
                public function __construct(
                    private readonly AuthorizationException|ValidationException|ConfigException $toThrow,
                ) {}

                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'config.set',
                        description: 'Stub throwing config.set',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: [],
                        mutatesState: true,
                        supportsDryRun: true,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    throw $this->toThrow;
                }
            });

            $bus = new OperationBus(
                registry: $registry,
                policyEnforcer: new AllowAllPolicyEnforcer(),
                schemaValidator: new JsonSchemaValidator(),
                auditLogger: new NullAuditLogger(),
            );

            return new AppearanceAdminController(
                operationBus: $bus,
                themeRegistry: $adminThemeRegistry,
                responder: $responder,
                policyEnforcer: null,
                siteThemeRegistry: $siteThemeRegistry,
            );
        };

        $authController = $makeThrowingController(AuthorizationException::denied(
            actorId: 'usr_writer',
            operation: 'config.set',
            requiredPermissions: ['config.site.settings.write'],
            reason: 'Scoped site config write denied.',
        ));
        $authResp = $authController->updateSite(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor)
                ->withParsedBody(['theme' => 'starter', 'site_name' => 'Blocked Site']),
        );
        self::assertSame(403, $authResp->getStatusCode());
        self::assertStringContainsString('Scoped site config write denied.', (string) $authResp->getBody());

        $validationController = $makeThrowingController(ValidationException::fromResult(
            new ValidationResult([
                new ValidationError('/reason', 'Reason failed input schema validation.'),
            ]),
        ));
        $validationResp = $validationController->updateSite(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor)
                ->withParsedBody([
                    'theme' => 'starter',
                    'site_name' => 'Preserved After ValidationException',
                    'reason' => 'Preserved Reason After ValidationException',
                ]),
        );
        self::assertSame(422, $validationResp->getStatusCode());
        $validationHtml = (string) $validationResp->getBody();
        self::assertStringContainsString('Reason failed input schema validation.', $validationHtml);
        self::assertStringContainsString('value="Preserved After ValidationException"', $validationHtml);
        self::assertStringContainsString('value="Preserved Reason After ValidationException"', $validationHtml);

        $configErrorController = $makeThrowingController(new ConfigException('Config storage backend unavailable.'));
        $configErrorResp = $configErrorController->updateSite(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/appearance/site')
                ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor)
                ->withParsedBody([
                    'theme' => 'starter',
                    'site_name' => 'Preserved After ConfigException',
                    'reason' => 'Preserved Reason After ConfigException',
                ]),
        );
        self::assertSame(422, $configErrorResp->getStatusCode());
        $configErrorHtml = (string) $configErrorResp->getBody();
        self::assertStringContainsString('Config storage backend unavailable.', $configErrorHtml);
        self::assertStringContainsString('value="Preserved After ConfigException"', $configErrorHtml);
        self::assertStringContainsString('value="Preserved Reason After ConfigException"', $configErrorHtml);
    }

    /**
     * @param list<string> $stylesheets
     */
    private static function createSiteTheme(string $id, string $label, array $stylesheets = []): SiteThemeInterface
    {
        return new class ($id, $label, $stylesheets) implements SiteThemeInterface {
            /**
             * @param list<string> $stylesheets
             */
            public function __construct(
                private readonly string $id,
                private readonly string $label,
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
                return [];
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
                return [];
            }

            public function variables(): array
            {
                return [];
            }
        };
    }

    private function seedUsersAndRoles(): void
    {
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_config_reader', name: 'config_reader', label: 'Config Reader', permissions: ['config.read']));
        $roles->save(new Role(id: 'role_config_writer', name: 'config_writer', label: 'Config Writer', permissions: ['config.write']));
        $roles->save(new Role(id: 'role_scoped_config_writer', name: 'scoped_config_writer', label: 'Scoped Config Writer', permissions: ['config.admin.settings.write']));
        $roles->save(new Role(id: 'role_no_config', name: 'no_config', label: 'Basic User', permissions: ['schema.read']));

        $now = new DateTimeImmutable('2026-11-25T09:00:00Z', new DateTimeZone('UTC'));

        $users->save(new User(
            id: 'user_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('admin-password'),
        ));
        $users->save(new User(
            id: 'user_config_reader',
            username: 'config_reader',
            email: 'reader@example.test',
            active: true,
            roleIds: ['role_config_reader'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('reader-password'),
        ));
        $users->save(new User(
            id: 'user_config_writer',
            username: 'config_writer',
            email: 'writer@example.test',
            active: true,
            roleIds: ['role_config_writer'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('writer-password'),
        ));
        $users->save(new User(
            id: 'user_scoped_config_writer',
            username: 'scoped_config_writer',
            email: 'scoped-writer@example.test',
            active: true,
            roleIds: ['role_scoped_config_writer'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('scoped-writer-password'),
        ));
        $users->save(new User(
            id: 'user_no_config',
            username: 'no_config_user',
            email: 'noconfig@example.test',
            active: true,
            roleIds: ['role_no_config'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('noconfig-password'),
        ));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username, string $password): array
    {
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        $result = $authenticator->loginWithPassword($username, $password);

        return [$result->plaintextToken, $result->session->csrfToken];
    }

    private function get(string $path, string $cookie): ResponseInterface
    {
        return $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $cookie]),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, string $cookie, array $body): ResponseInterface
    {
        return $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $cookie])
                ->withParsedBody($body),
        );
    }

    /**
     * @param array<string, string> $body
     */
    private function postUrlEncoded(string $path, string $cookie, array $body): ResponseInterface
    {
        $request = $this->psr17
            ->createServerRequest('POST', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $cookie])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->psr17->createStream(http_build_query($body)));

        if (isset($body['_csrf'])) {
            $request = $request->withHeader('X-CSRF-Token', $body['_csrf']);
        }

        return $this->httpKernel->handle($request);
    }

    private static function assertSecurityHeadersPresent(ResponseInterface $response): void
    {
        self::assertSame(
            AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
            $response->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $response->getHeaderLine('Referrer-Policy'));
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_appearance_it_' . bin2hex(random_bytes(8));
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
