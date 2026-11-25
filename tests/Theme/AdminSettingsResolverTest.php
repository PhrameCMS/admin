<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Theme;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Bridge\TwigTemplateRenderer;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminTemplateException;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\AdminThemeRegistry;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Routing\HttpKernel;
use RuntimeException;

final class AdminSettingsResolverTest extends TestCase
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

    public function testFallsBackToDefaultsWhenStorageMissingOrEmptyOrThrowing(): void
    {
        $registry = new AdminThemeRegistry();

        // 1. Null storage
        $nullResolver = new AdminSettingsResolver($registry);
        self::assertSame('default', $nullResolver->settings()->theme);
        self::assertSame('PhrameCMS', $nullResolver->settings()->brandName);
        self::assertSame('default', $nullResolver->activeTheme()->id());
        self::assertSame('PhrameCMS', $nullResolver->brandName());

        // 2. Empty storage (admin.settings not created yet)
        $emptyStorage = new InMemoryConfigStorage();
        $emptyResolver = new AdminSettingsResolver(
            themeRegistry: $registry,
            configStorage: $emptyStorage,
            defaultTheme: '   ',
            defaultBrandName: '   ',
        );
        self::assertSame('default', $emptyResolver->settings()->theme);
        self::assertSame('PhrameCMS', $emptyResolver->settings()->brandName);

        // 3. Throwing storage (simulating fresh uninstalled DB without phrame_config table)
        $throwingStorage = new class implements ConfigStorageInterface {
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
                throw new RuntimeException('Uninstalled DB');
            }

            public function delete(string $name): void
            {
                throw new RuntimeException('Uninstalled DB');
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

        $failingResolver = new AdminSettingsResolver(
            themeRegistry: $registry,
            configStorage: $throwingStorage,
            defaultTheme: 'default',
            defaultBrandName: 'Fallback CMS',
        );
        self::assertSame('default', $failingResolver->settings()->theme);
        self::assertSame('Fallback CMS', $failingResolver->settings()->brandName);
        self::assertSame('default', $failingResolver->activeTheme()->id());
    }

    public function testReadsStoredSettingsAndFallsBackGracefullyOnUnknownThemeOrPartialFields(): void
    {
        $darkTheme = self::createTheme('custom_dark', 'Custom Dark');
        $registry = new AdminThemeRegistry([new DefaultAdminTheme(), $darkTheme]);
        $storage = new InMemoryConfigStorage();

        $resolver = new AdminSettingsResolver(
            themeRegistry: $registry,
            configStorage: $storage,
            defaultTheme: 'default',
            defaultBrandName: 'Default Brand',
        );

        // Initial defaults
        self::assertSame('default', $resolver->activeTheme()->id());
        self::assertSame('Default Brand', $resolver->brandName());

        // Write valid admin.settings -> takes effect immediately
        $storage->write('admin.settings', [
            'theme' => ' custom_dark ',
            'brand_name' => ' Acme Studio ',
        ]);
        self::assertSame($darkTheme, $resolver->activeTheme());
        self::assertSame('custom_dark', $resolver->settings()->theme);
        self::assertSame('Acme Studio', $resolver->brandName());

        // Unknown theme in storage falls back safely to default theme while preserving brand_name
        $storage->write('admin.settings', [
            'theme' => 'uninstalled_theme',
            'brand_name' => 'Still Custom Brand',
        ]);
        self::assertSame('default', $resolver->activeTheme()->id());
        self::assertSame('Still Custom Brand', $resolver->brandName());

        // Blank/invalid field types fall back to defaults per field
        $storage->write('admin.settings', [
            'theme' => '   ',
            'brand_name' => 12345,
        ]);
        self::assertSame('default', $resolver->settings()->theme);
        self::assertSame('Default Brand', $resolver->settings()->brandName);
    }

    public function testDynamicTwigRendererAndAssetControllerReactImmediatelyToConfigChanges(): void
    {
        $darkTemplates = $this->createTempDir();
        $darkAssets = $this->createTempDir();
        file_put_contents($darkTemplates . '/probe.html.twig', 'DARK_TEMPLATE');
        file_put_contents($darkAssets . '/dark.css', '/* dark theme */');

        $defaultTemplates = $this->createTempDir();
        file_put_contents($defaultTemplates . '/probe.html.twig', 'DEFAULT_TEMPLATE');

        $darkTheme = self::createTheme(
            id: 'custom_dark',
            label: 'Custom Dark',
            templatePaths: [$darkTemplates],
            assets: [
                'dark.css' => [
                    'path' => $darkAssets . '/dark.css',
                    'contentType' => 'text/css; charset=utf-8',
                ],
                '../bad.css' => [
                    'path' => $darkAssets . '/dark.css',
                    'contentType' => 'text/css; charset=utf-8',
                ],
            ],
        );
        $defaultTheme = new DefaultAdminTheme(templatesDir: $defaultTemplates);
        $registry = new AdminThemeRegistry([$defaultTheme, $darkTheme]);
        $storage = new InMemoryConfigStorage();
        $resolver = new AdminSettingsResolver($registry, $storage);

        $renderer = TwigTemplateRenderer::fromSettingsResolver(
            settingsResolver: $resolver,
            builtInTemplatesDir: $defaultTemplates,
        );
        $psr17 = new Psr17Factory();
        $assetController = new AssetController(
            responseFactory: $psr17,
            streamFactory: $psr17,
            themes: [$defaultTheme],
            settingsResolver: $resolver,
        );

        // Before switching: default template and dark.css returns 404
        self::assertSame('DEFAULT_TEMPLATE', $renderer->render('probe.html.twig'));
        $beforeAsset = $assetController->serve(
            $psr17->createServerRequest('GET', 'http://localhost/admin/assets/dark.css')
                ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['file' => 'dark.css']),
        );
        self::assertSame(404, $beforeAsset->getStatusCode());

        // Switch admin.settings -> immediate switch for renderer & asset controller
        $storage->write('admin.settings', ['theme' => 'custom_dark', 'brand_name' => 'Dark']);
        self::assertSame('DARK_TEMPLATE', $renderer->render('probe.html.twig'));
        $afterAsset = $assetController->serve(
            $psr17->createServerRequest('GET', 'http://localhost/admin/assets/dark.css')
                ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['file' => 'dark.css']),
        );
        self::assertSame(200, $afterAsset->getStatusCode());
        self::assertSame('/* dark theme */', (string) $afterAsset->getBody());

        // Switch back to default -> dark.css becomes 404 again and template reverts
        $storage->write('admin.settings', ['theme' => 'default', 'brand_name' => 'Default']);
        self::assertSame('DEFAULT_TEMPLATE', $renderer->render('probe.html.twig'));
        $revertedAsset = $assetController->serve(
            $psr17->createServerRequest('GET', 'http://localhost/admin/assets/dark.css')
                ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['file' => 'dark.css']),
        );
        self::assertSame(404, $revertedAsset->getStatusCode());
    }

    public function testDynamicTwigRendererRejectsBlankOverridePath(): void
    {
        $resolver = new AdminSettingsResolver(new AdminThemeRegistry());

        $this->expectException(AdminTemplateException::class);
        $this->expectExceptionMessage('Template directory path must be a non-empty string.');

        TwigTemplateRenderer::fromSettingsResolver(
            settingsResolver: $resolver,
            projectOverridePaths: ['   '],
        );
    }

    /**
     * @param list<string> $templatePaths
     * @param array<string, array{path: string, contentType: string}> $assets
     */
    private static function createTheme(
        string $id,
        string $label,
        array $templatePaths = [],
        array $assets = [],
    ): AdminThemeInterface {
        return new class ($id, $label, $templatePaths, $assets) implements AdminThemeInterface {
            /**
             * @param list<string> $templatePaths
             * @param array<string, array{path: string, contentType: string}> $assets
             */
            public function __construct(
                private readonly string $id,
                private readonly string $label,
                private readonly array $templatePaths,
                private readonly array $assets,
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
                return $this->assets;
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
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_settings_' . bin2hex(random_bytes(8));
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
