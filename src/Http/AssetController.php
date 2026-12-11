<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Http\StaticAssetResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Thin Admin HTTP adapter delegating static theme and extension asset serving
 * to `phramecms/theme`'s hardened {@see StaticAssetResponder}.
 */
final readonly class AssetController
{
    private StaticAssetResponder $assetResponder;

    /** @var array<string, array{path: string, contentType: string}> */
    private array $fallbackAssets;

    private ?string $overrideDirectory;

    /**
     * @param list<AdminThemeInterface> $fallbackThemes Ordered from lowest to highest precedence
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        ?StaticAssetResponder $assetResponder = null,
        ?string $assetsDirectory = null,
        array $fallbackThemes = [],
        ?string $overrideDirectory = null,
        private ?AdminSettingsResolver $settingsResolver = null,
        private ?AssetRegistry $assetRegistry = null,
    ) {
        $this->assetResponder = $assetResponder ?? new StaticAssetResponder($responseFactory, $streamFactory);

        $themes = $fallbackThemes !== []
            ? $fallbackThemes
            : [new DefaultAdminTheme(assetsDir: $assetsDirectory)];

        $resolved = [];
        foreach ($themes as $theme) {
            foreach ($theme->assets() as $key => $entry) {
                $resolved[$key] = $entry;
            }
        }

        $this->fallbackAssets = $resolved;
        $this->overrideDirectory = $overrideDirectory !== null && trim($overrideDirectory) !== ''
            ? $overrideDirectory
            : null;
    }

    public function serve(ServerRequestInterface $request): ResponseInterface
    {
        return $this->assetResponder->serveThemeAsset(
            request: $request,
            activeTheme: $this->settingsResolver?->activeTheme(),
            fallbackAssets: $this->fallbackAssets,
            overrideDirectory: $this->overrideDirectory,
        );
    }

    /**
     * Serves an extension asset allowlisted by an {@see \PhrameCms\Admin\Contract\AdminAssetProviderInterface}
     * at `/admin/assets/ext/{namespace}/{file}` with strict traversal and symlink-escape protection.
     */
    public function serveExtension(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->assetRegistry === null) {
            return $this->responseFactory
                ->createResponse(404)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', StaticAssetResponder::NOT_FOUND_CACHE_CONTROL)
                ->withBody($this->streamFactory->createStream('Asset not found.'));
        }

        return $this->assetResponder->serveExtensionAsset(
            request: $request,
            assetRegistry: $this->assetRegistry,
        );
    }
}
