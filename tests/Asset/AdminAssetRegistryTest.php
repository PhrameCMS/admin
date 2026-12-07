<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Asset;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Asset\AdminAssetRegistry;
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Exception\AdminException;

final class AdminAssetRegistryTest extends TestCase
{
    public function testRegistersValidProvidersResolvesAssetsAndScopesByPathPrefix(): void
    {
        $globalProvider = self::createProvider(
            namespace: 'acme_global',
            assets: [
                'global.css' => ['path' => '/tmp/global.css', 'contentType' => 'text/css; charset=utf-8'],
                'global.js' => ['path' => '/tmp/global.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ],
            stylesheets: ['/admin/assets/ext/acme_global/global.css'],
            scripts: ['/admin/assets/ext/acme_global/global.js'],
            pathPrefixes: [],
        );

        $contentScopedProvider = self::createProvider(
            namespace: 'media_picker',
            assets: [
                'picker.css' => ['path' => '/tmp/picker.css', 'contentType' => 'text/css; charset=utf-8'],
                'picker.js' => ['path' => '/tmp/picker.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ],
            stylesheets: [
                '/admin/assets/ext/acme_global/global.css', // duplicate should be deduplicated
                '/admin/assets/ext/media_picker/picker.css',
            ],
            scripts: [
                '/admin/assets/ext/media_picker/picker.js',
            ],
            pathPrefixes: ['/admin/content/', '/admin/acme/tools'],
        );

        $rootScopedProvider = self::createProvider(
            namespace: 'root_scoped',
            assets: [],
            stylesheets: ['/admin/assets/ext/root_scoped/root.css'],
            scripts: [],
            pathPrefixes: ['/'],
        );

        $registry = new AdminAssetRegistry([$globalProvider, $contentScopedProvider, $rootScopedProvider]);

        self::assertSame(['acme_global', 'media_picker', 'root_scoped'], $registry->namespaces());
        self::assertSame(
            ['path' => '/tmp/picker.js', 'contentType' => 'application/javascript; charset=utf-8'],
            $registry->resolveAsset('media_picker', 'picker.js'),
        );
        self::assertNull($registry->resolveAsset('media_picker', 'unknown.js'));
        self::assertNull($registry->resolveAsset('unknown_ns', 'picker.js'));
        self::assertNull($registry->resolveAsset('../evil', 'picker.js'));
        self::assertNull($registry->resolveAsset('media_picker', '../picker.js'));

        // Dashboard (/admin): only global + root-scoped
        self::assertSame(
            [
                '/admin/assets/ext/acme_global/global.css',
                '/admin/assets/ext/root_scoped/root.css',
            ],
            $registry->stylesheetsForPath('/admin'),
        );
        self::assertSame(
            ['/admin/assets/ext/acme_global/global.js'],
            $registry->scriptsForPath('/admin'),
        );

        // Segment-boundary non-match (/admin/content-other) must NOT match /admin/content
        self::assertSame(
            ['/admin/assets/ext/acme_global/global.js'],
            $registry->scriptsForPath('/admin/content-other'),
        );

        // Exact prefix match (/admin/content) and nested match (/admin/content/node/article/create)
        self::assertSame(
            [
                '/admin/assets/ext/acme_global/global.css',
                '/admin/assets/ext/media_picker/picker.css',
                '/admin/assets/ext/root_scoped/root.css',
            ],
            $registry->stylesheetsForPath('/admin/content'),
        );
        self::assertSame(
            [
                '/admin/assets/ext/acme_global/global.js',
                '/admin/assets/ext/media_picker/picker.js',
            ],
            $registry->scriptsForPath('/admin/content/node/article/create'),
        );
        self::assertSame(
            [
                '/admin/assets/ext/acme_global/global.js',
                '/admin/assets/ext/media_picker/picker.js',
            ],
            $registry->scriptsForPath('/admin/acme/tools/run'),
        );
    }

    public function testRejectsDuplicateNamespace(): void
    {
        $first = self::createProvider('acme_tools');
        $second = self::createProvider('acme_tools');

        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Duplicate admin asset namespace "acme_tools"');

        new AdminAssetRegistry([$first, $second]);
    }

    public function testRejectsInvalidNamespaceSyntax(): void
    {
        foreach (['', 'Acme', '1widget', 'my-widget', 'my/widget', '../bad'] as $badNamespace) {
            try {
                new AdminAssetRegistry([self::createProvider($badNamespace)]);
                self::fail(sprintf('Expected AdminException for namespace "%s".', $badNamespace));
            } catch (AdminException $exception) {
                self::assertStringContainsString('Invalid admin asset namespace', $exception->getMessage());
            }
        }
    }

    public function testRejectsReservedNamespaces(): void
    {
        foreach (AdminAssetRegistry::RESERVED_NAMESPACES as $reserved) {
            try {
                new AdminAssetRegistry([self::createProvider($reserved)]);
                self::fail(sprintf('Expected AdminException for reserved namespace "%s".', $reserved));
            } catch (AdminException $exception) {
                self::assertStringContainsString('is reserved', $exception->getMessage());
            }
        }
    }

    public function testRejectsInvalidAssetKeysPathsAndContentTypes(): void
    {
        try {
            new AdminAssetRegistry([
                self::createProvider('acme_bad_key', assets: [
                    '../escape.js' => ['path' => '/tmp/x.js', 'contentType' => 'application/javascript'],
                ]),
            ]);
            self::fail('Expected AdminException for invalid asset key.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('Invalid asset key', $exception->getMessage());
        }

        try {
            new AdminAssetRegistry([
                self::createProvider('acme_bad_path', assets: [
                    'ok.js' => ['path' => "  \n ", 'contentType' => 'application/javascript'],
                ]),
            ]);
            self::fail('Expected AdminException for invalid file path.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('Invalid file path', $exception->getMessage());
        }

        try {
            new AdminAssetRegistry([
                self::createProvider('acme_bad_ct', assets: [
                    'ok.js' => ['path' => '/tmp/ok.js', 'contentType' => "text/css\r\nX-Evil: 1"],
                ]),
            ]);
            self::fail('Expected AdminException for invalid content type.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('Invalid Content-Type', $exception->getMessage());
        }
    }

    public function testRejectsExternalOrUnsafeAssetUrlsAndInvalidPathPrefixes(): void
    {
        foreach (['https://cdn.example/app.js', 'http://cdn.example/app.js', '//cdn.example/app.js', '/\\evil/app.js', 'javascript:alert(1)', 'relative.js', "/admin/a.js\n"] as $badUrl) {
            try {
                new AdminAssetRegistry([
                    self::createProvider('acme_bad_url', stylesheets: [$badUrl]),
                ]);
                self::fail(sprintf('Expected AdminException for stylesheet URL "%s".', $badUrl));
            } catch (AdminException $exception) {
                self::assertStringContainsString('Invalid stylesheet URL', $exception->getMessage());
            }
        }

        foreach (['admin/content', '//evil', '/\\evil', "/admin\n"] as $badPrefix) {
            try {
                new AdminAssetRegistry([
                    self::createProvider('acme_bad_prefix', pathPrefixes: [$badPrefix]),
                ]);
                self::fail(sprintf('Expected AdminException for path prefix "%s".', $badPrefix));
            } catch (AdminException $exception) {
                self::assertStringContainsString('Invalid path prefix', $exception->getMessage());
            }
        }
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $assets
     * @param list<string> $stylesheets
     * @param list<string> $scripts
     * @param list<string> $pathPrefixes
     */
    private static function createProvider(
        string $namespace,
        array $assets = [],
        array $stylesheets = [],
        array $scripts = [],
        array $pathPrefixes = [],
    ): AdminAssetProviderInterface {
        return new class ($namespace, $assets, $stylesheets, $scripts, $pathPrefixes) implements AdminAssetProviderInterface {
            /**
             * @param array<string, array{path: string, contentType: string}> $assets
             * @param list<string> $stylesheets
             * @param list<string> $scripts
             * @param list<string> $pathPrefixes
             */
            public function __construct(
                private readonly string $namespace,
                private readonly array $assets,
                private readonly array $stylesheets,
                private readonly array $scripts,
                private readonly array $pathPrefixes,
            ) {}

            public function namespace(): string
            {
                return $this->namespace;
            }

            public function assets(): array
            {
                return $this->assets;
            }

            public function stylesheets(): array
            {
                return $this->stylesheets;
            }

            public function scripts(): array
            {
                return $this->scripts;
            }

            public function pathPrefixes(): array
            {
                return $this->pathPrefixes;
            }
        };
    }
}
