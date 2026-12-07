<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Asset\AdminAssetRegistry;
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Routing\HttpKernel;

final class AssetControllerTest extends TestCase
{
    private Psr17Factory $psr17;

    /** @var list<string> */
    private array $tempDirs = [];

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

    public function testServesCustomThemeAllowlistedStylesheetAndDefaultAssets(): void
    {
        $themeDir = $this->createTempDir();
        file_put_contents($themeDir . '/theme.css', ':root { --admin-primary: #112233; }');
        file_put_contents($themeDir . '/theme.js', 'console.info("theme");');
        file_put_contents($themeDir . '/secret.env', 'APP_ENV=testing');

        $customTheme = self::createTheme([
            'theme.css' => [
                'path' => $themeDir . '/theme.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
            'theme.js' => [
                'path' => $themeDir . '/theme.js',
                'contentType' => 'application/javascript; charset=utf-8',
            ],
            '../escape.css' => [
                'path' => $themeDir . '/theme.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
        ]);

        $controller = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            themes: [new DefaultAdminTheme(), $customTheme],
        );

        // Custom theme stylesheet
        $themeCss = $controller->serve($this->assetRequest('theme.css'));
        self::assertSame(200, $themeCss->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $themeCss->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $themeCss->getHeaderLine('Cache-Control'));
        self::assertSame(':root { --admin-primary: #112233; }', (string) $themeCss->getBody());

        // Custom theme script
        $themeJs = $controller->serve($this->assetRequest('theme.js'));
        self::assertSame(200, $themeJs->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $themeJs->getHeaderLine('Content-Type'));
        self::assertSame('console.info("theme");', (string) $themeJs->getBody());

        // Built-in default assets still available
        $defaultCss = $controller->serve($this->assetRequest('admin.css'));
        self::assertSame(200, $defaultCss->getStatusCode());
        self::assertStringContainsString('--admin-primary', (string) $defaultCss->getBody());

        $defaultLogo = $controller->serve($this->assetRequest('logo.svg'));
        self::assertSame(200, $defaultLogo->getStatusCode());
        self::assertSame('image/svg+xml', $defaultLogo->getHeaderLine('Content-Type'));
        self::assertStringContainsString('phrame-admin-stem', (string) $defaultLogo->getBody());

        $defaultFavicon = $controller->serve($this->assetRequest('favicon.svg'));
        self::assertSame(200, $defaultFavicon->getStatusCode());
        self::assertSame('image/svg+xml', $defaultFavicon->getHeaderLine('Content-Type'));
        self::assertStringContainsString('phrame-badge-bg', (string) $defaultFavicon->getBody());

        // Non-allowlisted and traversal keys rejected with 404
        foreach (['secret.env', '../escape.css', '../composer.json', 'sub/theme.css', 'a..b.css', '.hidden.css', ''] as $badKey) {
            $resp = $controller->serve($this->assetRequest($badKey));
            self::assertSame(404, $resp->getStatusCode(), sprintf('Expected 404 for asset key "%s".', $badKey));
            self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $resp->getHeaderLine('Cache-Control'));
        }
    }

    public function testProjectOverrideDirectoryTakesPrecedenceAndEnforcesAllowedExtensions(): void
    {
        $themeDir = $this->createTempDir();
        $overrideDir = $this->createTempDir();
        $outsideDir = $this->createTempDir();

        file_put_contents($themeDir . '/theme.css', '/* theme version */');
        file_put_contents($themeDir . '/admin.css', '/* theme admin override */');

        file_put_contents($overrideDir . '/theme.css', '/* project override theme */');
        file_put_contents($overrideDir . '/admin.css', '/* project override admin */');
        file_put_contents($overrideDir . '/custom.css', '/* project custom css */');
        file_put_contents($overrideDir . '/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><!-- custom project logo --></svg>');
        file_put_contents($overrideDir . '/favicon.svg', '<svg xmlns="http://www.w3.org/2000/svg"><!-- custom project favicon --></svg>');
        file_put_contents($overrideDir . '/secret.env', 'APP_ENV=testing');
        file_put_contents($overrideDir . '/backdoor.php', '<?php echo 1;');

        file_put_contents($outsideDir . '/outside.css', '/* outside */');
        symlink($outsideDir . '/outside.css', $overrideDir . '/symlink_escape.css');

        $customTheme = self::createTheme([
            'theme.css' => [
                'path' => $themeDir . '/theme.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
            'admin.css' => [
                'path' => $themeDir . '/admin.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
        ]);

        $controller = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            themes: [new DefaultAdminTheme(), $customTheme],
            overrideDirectory: $overrideDir,
        );

        // Project override wins over theme + default
        $adminCss = $controller->serve($this->assetRequest('admin.css'));
        self::assertSame(200, $adminCss->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $adminCss->getHeaderLine('Content-Type'));
        self::assertSame('/* project override admin */', (string) $adminCss->getBody());

        $themeCss = $controller->serve($this->assetRequest('theme.css'));
        self::assertSame(200, $themeCss->getStatusCode());
        self::assertSame('/* project override theme */', (string) $themeCss->getBody());

        // Project custom assets with allowed extensions
        $customCss = $controller->serve($this->assetRequest('custom.css'));
        self::assertSame(200, $customCss->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $customCss->getHeaderLine('Content-Type'));
        self::assertSame('/* project custom css */', (string) $customCss->getBody());

        $logoSvg = $controller->serve($this->assetRequest('logo.svg'));
        self::assertSame(200, $logoSvg->getStatusCode());
        self::assertSame('image/svg+xml', $logoSvg->getHeaderLine('Content-Type'));
        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg"><!-- custom project logo --></svg>', (string) $logoSvg->getBody());

        $faviconSvg = $controller->serve($this->assetRequest('favicon.svg'));
        self::assertSame(200, $faviconSvg->getStatusCode());
        self::assertSame('image/svg+xml', $faviconSvg->getHeaderLine('Content-Type'));
        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg"><!-- custom project favicon --></svg>', (string) $faviconSvg->getBody());

        // Default admin.js still falls back cleanly when not overridden
        $adminJs = $controller->serve($this->assetRequest('admin.js'));
        self::assertSame(200, $adminJs->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $adminJs->getHeaderLine('Content-Type'));
        $adminJsBody = (string) $adminJs->getBody();
        self::assertStringContainsString('data-markdown-editor', $adminJsBody);
        self::assertStringContainsString('data-slug-target', $adminJsBody);
        self::assertStringNotContainsString('innerHTML', $adminJsBody);
        self::assertStringNotContainsString('outerHTML', $adminJsBody);
        self::assertStringNotContainsString('insertAdjacentHTML', $adminJsBody);
        self::assertStringNotContainsString('document.write', $adminJsBody);

        // Disallowed extensions & symlink escapes strictly return 404
        foreach (['secret.env', 'backdoor.php', 'symlink_escape.css', '../outside.css'] as $blocked) {
            $resp = $controller->serve($this->assetRequest($blocked));
            self::assertSame(404, $resp->getStatusCode(), sprintf('Expected 404 for "%s".', $blocked));
        }
    }

    public function testActiveThemeOverridesDefaultAssetAndHandlesMissingFiles(): void
    {
        $themeDir = $this->createTempDir();
        file_put_contents($themeDir . '/admin.css', '/* active theme admin css */');

        $customTheme = self::createTheme([
            'admin.css' => [
                'path' => $themeDir . '/admin.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
            'missing.css' => [
                'path' => $themeDir . '/does_not_exist.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
        ]);

        $controller = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            themes: [new DefaultAdminTheme(), $customTheme],
            overrideDirectory: '/nonexistent/phrame/override/dir',
        );

        $adminCss = $controller->serve($this->assetRequest('admin.css'));
        self::assertSame(200, $adminCss->getStatusCode());
        self::assertSame('/* active theme admin css */', (string) $adminCss->getBody());

        $missing = $controller->serve($this->assetRequest('missing.css'));
        self::assertSame(404, $missing->getStatusCode());

        // Missing route params attribute returns 404
        $noParams = $controller->serve($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.css'));
        self::assertSame(404, $noParams->getStatusCode());

        // Blank override directory is ignored safely and custom allowlist filters invalid keys
        $customAssetsDir = $this->createTempDir();
        file_put_contents($customAssetsDir . '/extra.css', '/* extra */');
        $customController = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            assetsDirectory: $customAssetsDir,
            allowlist: [
                'extra.css' => ['file' => 'extra.css', 'contentType' => 'text/css; charset=utf-8'],
                '../bad.css' => ['file' => 'extra.css', 'contentType' => 'text/css; charset=utf-8'],
            ],
            overrideDirectory: '   ',
        );

        $extraResp = $customController->serve($this->assetRequest('extra.css'));
        self::assertSame(200, $extraResp->getStatusCode());
        self::assertSame('/* extra */', (string) $extraResp->getBody());
        self::assertSame(404, $customController->serve($this->assetRequest('../bad.css'))->getStatusCode());
    }

    public function testServeExtensionServesAllowlistedAssetsAndRejectsTraversalAndSymlinkEscapes(): void
    {
        $extDir = $this->createTempDir();
        $outsideDir = $this->createTempDir();

        file_put_contents($extDir . '/widget.css', '.widget { display: block; }');
        file_put_contents($extDir . '/widget.js', 'window.AcmeWidget = true;');
        file_put_contents($outsideDir . '/secret.js', '/* outside */');
        symlink($outsideDir . '/secret.js', $extDir . '/escaped_link.js');

        $provider = new class ($extDir) implements AdminAssetProviderInterface {
            public function __construct(private readonly string $dir) {}

            public function namespace(): string
            {
                return 'acme_picker';
            }

            public function assets(): array
            {
                return [
                    'widget.css' => ['path' => $this->dir . '/widget.css', 'contentType' => 'text/css; charset=utf-8'],
                    'widget.js' => ['path' => $this->dir . '/widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
                    'missing.js' => ['path' => $this->dir . '/does_not_exist.js', 'contentType' => 'application/javascript; charset=utf-8'],
                    'escaped_link.js' => ['path' => $this->dir . '/escaped_link.js', 'contentType' => 'application/javascript; charset=utf-8'],
                    'dotdot.js' => ['path' => $this->dir . '/../secret.js', 'contentType' => 'application/javascript; charset=utf-8'],
                ];
            }

            public function stylesheets(): array
            {
                return ['/admin/assets/ext/acme_picker/widget.css'];
            }

            public function scripts(): array
            {
                return ['/admin/assets/ext/acme_picker/widget.js'];
            }

            public function pathPrefixes(): array
            {
                return [];
            }
        };

        $registry = new AdminAssetRegistry([$provider]);
        $controller = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            assetRegistry: $registry,
        );

        // Happy path: CSS & JS served with strict headers
        $cssResp = $controller->serveExtension($this->extensionAssetRequest('acme_picker', 'widget.css'));
        self::assertSame(200, $cssResp->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $cssResp->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $cssResp->getHeaderLine('Cache-Control'));
        self::assertSame('.widget { display: block; }', (string) $cssResp->getBody());

        $jsResp = $controller->serveExtension($this->extensionAssetRequest('acme_picker', 'widget.js'));
        self::assertSame(200, $jsResp->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $jsResp->getHeaderLine('Content-Type'));
        self::assertSame('window.AcmeWidget = true;', (string) $jsResp->getBody());

        // Symlink escape, .. path segment, missing file, unregistered namespace/key, invalid syntax all return 404
        foreach ([
            ['acme_picker', 'escaped_link.js'],
            ['acme_picker', 'dotdot.js'],
            ['acme_picker', 'missing.js'],
            ['acme_picker', 'unknown.js'],
            ['acme_picker', '../widget.js'],
            ['acme_picker', 'sub/widget.js'],
            ['unknown_ns', 'widget.js'],
            ['../bad', 'widget.js'],
            ['', 'widget.js'],
            ['acme_picker', ''],
        ] as [$ns, $file]) {
            $resp = $controller->serveExtension($this->extensionAssetRequest($ns, $file));
            self::assertSame(404, $resp->getStatusCode(), sprintf('Expected 404 for extension asset "%s/%s".', $ns, $file));
            self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $resp->getHeaderLine('Cache-Control'));
        }

        // Controller without registry returns 404 safely
        $noRegistryController = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
        );
        self::assertSame(
            404,
            $noRegistryController->serveExtension($this->extensionAssetRequest('acme_picker', 'widget.css'))->getStatusCode(),
        );
    }

    private function extensionAssetRequest(string $namespace, string $file): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->psr17
            ->createServerRequest('GET', 'http://localhost/admin/assets/ext/' . $namespace . '/' . $file)
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['namespace' => $namespace, 'file' => $file]);
    }

    private function assetRequest(string $file): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->psr17
            ->createServerRequest('GET', 'http://localhost/admin/assets/' . $file)
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['file' => $file]);
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $assets
     */
    private static function createTheme(array $assets): AdminThemeInterface
    {
        return new class ($assets) implements AdminThemeInterface {
            /**
             * @param array<string, array{path: string, contentType: string}> $assets
             */
            public function __construct(private readonly array $assets) {}

            public function id(): string
            {
                return 'custom';
            }

            public function label(): string
            {
                return 'Custom';
            }

            public function templatePaths(): array
            {
                return [];
            }

            public function assets(): array
            {
                return $this->assets;
            }

            public function stylesheets(): array
            {
                return ['/admin/assets/admin.css', '/admin/assets/theme.css'];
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

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_assets_' . bin2hex(random_bytes(8));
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
