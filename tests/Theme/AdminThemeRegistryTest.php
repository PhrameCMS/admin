<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Theme\AdminThemeRegistry;
use PhrameCms\Admin\Theme\DefaultAdminTheme;

final class AdminThemeRegistryTest extends TestCase
{
    public function testDefaultAdminThemeExposesBuiltInPathsAndAssets(): void
    {
        $theme = new DefaultAdminTheme();
        $repoRoot = dirname(__DIR__, 2);

        self::assertSame('default', $theme->id());
        self::assertSame('PhrameCMS Default', $theme->label());
        self::assertSame([$repoRoot . '/templates'], $theme->templatePaths());
        self::assertSame(['/admin/assets/admin.css'], $theme->stylesheets());
        self::assertSame(['/admin/assets/admin.js'], $theme->scripts());
        self::assertSame([], $theme->variables());

        $assets = $theme->assets();
        self::assertArrayHasKey('admin.css', $assets);
        self::assertArrayHasKey('admin.js', $assets);
        self::assertArrayHasKey('logo.svg', $assets);
        self::assertArrayHasKey('favicon.svg', $assets);
        self::assertSame($repoRoot . '/assets' . DIRECTORY_SEPARATOR . 'admin.css', $assets['admin.css']['path']);
        self::assertSame('text/css; charset=utf-8', $assets['admin.css']['contentType']);
        self::assertSame($repoRoot . '/assets' . DIRECTORY_SEPARATOR . 'admin.js', $assets['admin.js']['path']);
        self::assertSame('application/javascript; charset=utf-8', $assets['admin.js']['contentType']);
        self::assertSame($repoRoot . '/assets' . DIRECTORY_SEPARATOR . 'logo.svg', $assets['logo.svg']['path']);
        self::assertSame('image/svg+xml', $assets['logo.svg']['contentType']);
        self::assertSame($repoRoot . '/assets' . DIRECTORY_SEPARATOR . 'favicon.svg', $assets['favicon.svg']['path']);
        self::assertSame('image/svg+xml', $assets['favicon.svg']['contentType']);
    }

    public function testDefaultAdminThemeSupportsCustomDirectories(): void
    {
        $theme = new DefaultAdminTheme(
            templatesDir: '/custom/templates',
            assetsDir: '/custom/assets',
        );

        self::assertSame(['/custom/templates'], $theme->templatePaths());
        self::assertSame('/custom/assets' . DIRECTORY_SEPARATOR . 'admin.css', $theme->assets()['admin.css']['path']);
        self::assertSame('/custom/assets' . DIRECTORY_SEPARATOR . 'admin.js', $theme->assets()['admin.js']['path']);
        self::assertSame('/custom/assets' . DIRECTORY_SEPARATOR . 'logo.svg', $theme->assets()['logo.svg']['path']);
        self::assertSame('/custom/assets' . DIRECTORY_SEPARATOR . 'favicon.svg', $theme->assets()['favicon.svg']['path']);
    }

    public function testEmptyRegistryAlwaysIncludesDefaultTheme(): void
    {
        $registry = new AdminThemeRegistry();

        self::assertTrue($registry->has('default'));
        self::assertFalse($registry->has('midnight'));
        self::assertCount(1, $registry->all());
        self::assertInstanceOf(DefaultAdminTheme::class, $registry->get('default'));
        self::assertSame('default', $registry->resolve('unknown')->id());
    }

    public function testCollectsCustomThemesAndResolvesWithFallbackToDefault(): void
    {
        $defaultTheme = new DefaultAdminTheme();
        $midnight = self::createThemeStub('midnight_v2', 'Midnight V2');
        $minimal = self::createThemeStub('a', 'Minimal');

        $registry = new AdminThemeRegistry([$defaultTheme, $midnight, $minimal]);

        self::assertCount(3, $registry->all());
        self::assertSame([$defaultTheme, $midnight, $minimal], $registry->all());
        self::assertTrue($registry->has('default'));
        self::assertTrue($registry->has('midnight_v2'));
        self::assertTrue($registry->has('a'));
        self::assertFalse($registry->has('solarized'));

        self::assertSame($midnight, $registry->get('midnight_v2'));
        self::assertSame($midnight, $registry->resolve('midnight_v2'));
        self::assertSame($defaultTheme, $registry->resolve('nonexistent'));
        self::assertSame($defaultTheme, $registry->resolve(''));
    }

    public function testPrependsDefaultThemeWhenNotExplicitlyProvided(): void
    {
        $custom = self::createThemeStub('aurora', 'Aurora');
        $registry = new AdminThemeRegistry([$custom]);

        $all = $registry->all();
        self::assertCount(2, $all);
        self::assertSame('default', $all[0]->id());
        self::assertSame('aurora', $all[1]->id());
        self::assertSame('default', $registry->resolve('missing')->id());
        self::assertSame($custom, $registry->resolve('aurora'));
    }

    public function testRejectsDuplicateCustomThemeIds(): void
    {
        $first = self::createThemeStub('acme_dark', 'Acme Dark 1');
        $second = self::createThemeStub('acme_dark', 'Acme Dark 2');

        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Duplicate admin theme ID "acme_dark".');

        new AdminThemeRegistry([$first, $second]);
    }

    public function testRejectsDuplicateDefaultThemeId(): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Duplicate admin theme ID "default".');

        new AdminThemeRegistry([new DefaultAdminTheme(), new DefaultAdminTheme()]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidThemeIdsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Default'];
        yield 'leading digit' => ['1theme'];
        yield 'leading underscore' => ['_theme'];
        yield 'hyphen' => ['dark-mode'];
        yield 'space' => ['dark mode'];
        yield 'dot' => ['dark.mode'];
        yield 'trailing newline' => ["dark\n"];
        yield 'path traversal' => ['../dark'];
    }

    #[DataProvider('invalidThemeIdsProvider')]
    public function testRejectsInvalidThemeMachineName(string $invalidId): void
    {
        $this->expectException(AdminException::class);
        $this->expectExceptionMessage(sprintf('Invalid admin theme ID "%s"', $invalidId));

        new AdminThemeRegistry([self::createThemeStub($invalidId, 'Invalid')]);
    }

    public function testGetThrowsForUnknownThemeId(): void
    {
        $registry = new AdminThemeRegistry();

        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Unknown admin theme "missing".');

        $registry->get('missing');
    }

    private static function createThemeStub(string $id, string $label): AdminThemeInterface
    {
        return new class ($id, $label) implements AdminThemeInterface {
            public function __construct(
                private readonly string $id,
                private readonly string $label,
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
}
