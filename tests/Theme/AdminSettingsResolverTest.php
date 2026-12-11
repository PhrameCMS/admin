<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Theme;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Exception\TemplateException;
use PhrameCms\Theme\ThemeRegistry;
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
        /** @var ThemeRegistry<AdminThemeInterface> $registry */
        $registry = new ThemeRegistry([], fallbackTheme: new DefaultAdminTheme());

        // 1. Null storage
        $nullResolver = new AdminSettingsResolver($registry);
        self::assertSame('default', $nullResolver->settings()->theme);
        self::assertSame('PhrameCMS', $nullResolver->settings()->brandName);
        self::assertSame('light', $nullResolver->settings()->colorScheme);
        self::assertSame('blue', $nullResolver->settings()->accent);
        self::assertSame('default', $nullResolver->activeTheme()->id());
        self::assertSame('PhrameCMS', $nullResolver->brandName());
        self::assertSame('light', $nullResolver->colorScheme());
        self::assertSame('blue', $nullResolver->accent());

        // 2. Empty storage (admin.settings not created yet) + invalid defaults fall back cleanly
        $emptyStorage = new InMemoryConfigStorage();
        $emptyResolver = new AdminSettingsResolver(
            themeRegistry: $registry,
            configStorage: $emptyStorage,
            defaultTheme: '   ',
            defaultBrandName: '   ',
            defaultColorScheme: 'neon',
            defaultAccent: '#123456',
        );
        self::assertSame('default', $emptyResolver->settings()->theme);
        self::assertSame('PhrameCMS', $emptyResolver->settings()->brandName);
        self::assertSame('light', $emptyResolver->settings()->colorScheme);
        self::assertSame('blue', $emptyResolver->settings()->accent);

        $customDefaultResolver = new AdminSettingsResolver(
            themeRegistry: $registry,
            configStorage: $emptyStorage,
            defaultTheme: 'default',
            defaultBrandName: 'Custom Default',
            defaultColorScheme: 'auto',
            defaultAccent: 'emerald',
        );
        self::assertSame('auto', $customDefaultResolver->colorScheme());
        self::assertSame('emerald', $customDefaultResolver->accent());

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
        $registry = new ThemeRegistry([new DefaultAdminTheme(), $darkTheme], fallbackTheme: new DefaultAdminTheme());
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

        // Write legacy {theme, brand_name} admin.settings -> backward compatible with default color_scheme & accent
        $storage->write('admin.settings', [
            'theme' => ' custom_dark ',
            'brand_name' => ' Acme Studio ',
        ]);
        self::assertSame($darkTheme, $resolver->activeTheme());
        self::assertSame('custom_dark', $resolver->settings()->theme);
        self::assertSame('Acme Studio', $resolver->brandName());
        self::assertSame('light', $resolver->colorScheme());
        self::assertSame('blue', $resolver->accent());

        // Write valid color_scheme & accent -> takes effect immediately
        $storage->write('admin.settings', [
            'theme' => 'custom_dark',
            'brand_name' => 'Acme Studio',
            'color_scheme' => ' dark ',
            'accent' => ' violet ',
        ]);
        self::assertSame('dark', $resolver->settings()->colorScheme);
        self::assertSame('violet', $resolver->settings()->accent);
        self::assertSame('dark', $resolver->colorScheme());
        self::assertSame('violet', $resolver->accent());

        // Unknown theme in storage falls back safely to default theme while preserving brand_name, color_scheme, accent
        $storage->write('admin.settings', [
            'theme' => 'uninstalled_theme',
            'brand_name' => 'Still Custom Brand',
            'color_scheme' => 'auto',
            'accent' => 'rose',
        ]);
        self::assertSame('default', $resolver->activeTheme()->id());
        self::assertSame('Still Custom Brand', $resolver->brandName());
        self::assertSame('auto', $resolver->colorScheme());
        self::assertSame('rose', $resolver->accent());

        // Blank/invalid field types & out-of-enum values fall back to defaults per field
        $storage->write('admin.settings', [
            'theme' => '   ',
            'brand_name' => 12345,
            'color_scheme' => 'midnight',
            'accent' => 999,
        ]);
        self::assertSame('default', $resolver->settings()->theme);
        self::assertSame('Default Brand', $resolver->settings()->brandName);
        self::assertSame('light', $resolver->settings()->colorScheme);
        self::assertSame('blue', $resolver->settings()->accent);
    }

    public function testSchemaProviderExposesColorSchemeAndAccentEnumsAsOptionalProperties(): void
    {
        $provider = new AdminSettingsSchemaProvider();
        self::assertSame('admin.settings', $provider->prefix());

        $schema = $provider->schema();
        self::assertArrayNotHasKey('required', $schema);
        self::assertFalse($schema['additionalProperties'] ?? true);

        $properties = $schema['properties'] ?? null;
        self::assertIsArray($properties);

        $colorScheme = $properties['color_scheme'] ?? null;
        self::assertIsArray($colorScheme);
        self::assertSame('string', $colorScheme['type'] ?? null);
        self::assertSame(['auto', 'light', 'dark'], $colorScheme['enum'] ?? null);
        self::assertSame('light', $colorScheme['default'] ?? null);

        $accent = $properties['accent'] ?? null;
        self::assertIsArray($accent);
        self::assertSame('string', $accent['type'] ?? null);
        self::assertSame(['blue', 'indigo', 'teal', 'emerald', 'violet', 'amber', 'rose'], $accent['enum'] ?? null);
        self::assertSame('blue', $accent['default'] ?? null);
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
        $registry = new ThemeRegistry([$defaultTheme, $darkTheme], fallbackTheme: $defaultTheme);
        $storage = new InMemoryConfigStorage();
        $resolver = new AdminSettingsResolver($registry, $storage, fallbackTheme: $defaultTheme);

        $renderer = new TwigTemplateRenderer(
            baseTemplatesDir: $defaultTemplates,
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            activeThemePathsResolver: static fn(): array => $resolver->activeTheme()->templatePaths(),
        );
        $psr17 = new Psr17Factory();
        $assetController = new AssetController(
            responseFactory: $psr17,
            streamFactory: $psr17,
            fallbackThemes: [$defaultTheme],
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
        /** @var ThemeRegistry<AdminThemeInterface> $registry */
        $registry = new ThemeRegistry([], fallbackTheme: new DefaultAdminTheme());
        $resolver = new AdminSettingsResolver($registry);

        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Template directory path must be a non-empty string.');

        new TwigTemplateRenderer(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
            scope: FormModule::ADMIN_SCOPE,
            activeThemePathsResolver: static fn(): array => $resolver->activeTheme()->templatePaths(),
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
