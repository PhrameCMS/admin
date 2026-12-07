<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Asset\AdminAssetRegistry;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Routing\HttpKernel;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class AssetController
{
    public const string ASSET_KEY_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._-]*\.[a-zA-Z0-9]+$/D';

    /** @var array<string, array{file: string, contentType: string}> */
    public const array DEFAULT_ALLOWLIST = [
        'admin.css' => [
            'file' => 'admin.css',
            'contentType' => 'text/css; charset=utf-8',
        ],
        'admin.js' => [
            'file' => 'admin.js',
            'contentType' => 'application/javascript; charset=utf-8',
        ],
        'logo.svg' => [
            'file' => 'logo.svg',
            'contentType' => 'image/svg+xml',
        ],
        'favicon.svg' => [
            'file' => 'favicon.svg',
            'contentType' => 'image/svg+xml',
        ],
    ];

    /** @var array<string, string> */
    public const array ALLOWED_OVERRIDE_EXTENSIONS = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
    ];

    /** @var array<string, array{path: string, contentType: string, baseDir: ?string}> */
    private array $assets;

    private ?string $overrideDirectory;

    /**
     * @param array<string, array{file: string, contentType: string}>|null $allowlist
     * @param list<AdminThemeInterface> $themes Ordered from lowest to highest precedence
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        ?string $assetsDirectory = null,
        ?array $allowlist = null,
        array $themes = [],
        ?string $overrideDirectory = null,
        private ?AdminSettingsResolver $settingsResolver = null,
        private ?AdminAssetRegistry $assetRegistry = null,
    ) {
        $resolved = [];
        $baseAssetsDirectory = $assetsDirectory ?? dirname(__DIR__, 2) . '/assets';

        if ($themes === [] || $allowlist !== null) {
            foreach ($allowlist ?? self::DEFAULT_ALLOWLIST as $key => $entry) {
                if (!self::isValidAssetKey($key)) {
                    continue;
                }

                $resolved[$key] = [
                    'path' => $entry['file'],
                    'contentType' => $entry['contentType'],
                    'baseDir' => $baseAssetsDirectory,
                ];
            }
        }

        foreach ($themes as $theme) {
            foreach ($theme->assets() as $key => $entry) {
                if (!self::isValidAssetKey($key)) {
                    continue;
                }

                $resolved[$key] = [
                    'path' => $entry['path'],
                    'contentType' => $entry['contentType'],
                    'baseDir' => null,
                ];
            }
        }

        $this->assets = $resolved;
        $this->overrideDirectory = $overrideDirectory !== null && trim($overrideDirectory) !== ''
            ? $overrideDirectory
            : null;
    }

    public function serve(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        $requestedFile = is_array($params) && is_string($params['file'] ?? null)
            ? $params['file']
            : '';

        if (!self::isValidAssetKey($requestedFile)) {
            return $this->notFound();
        }

        $overrideAsset = $this->resolveOverrideAsset($requestedFile);
        if ($overrideAsset !== null) {
            return $this->serveFile($overrideAsset['path'], $overrideAsset['contentType']);
        }

        $assets = $this->resolveActiveAssets();

        if (!array_key_exists($requestedFile, $assets)) {
            return $this->notFound();
        }

        $entry = $assets[$requestedFile];
        $resolvedPath = $this->resolveAllowlistedPath($entry['path'], $entry['baseDir']);

        if ($resolvedPath === null) {
            return $this->notFound();
        }

        return $this->serveFile($resolvedPath, $entry['contentType']);
    }

    /**
     * Serves an extension asset allowlisted by an {@see \PhrameCms\Admin\Contract\AdminAssetProviderInterface}
     * at `/admin/assets/ext/{namespace}/{file}` with strict traversal and symlink-escape protection.
     */
    public function serveExtension(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->assetRegistry === null) {
            return $this->notFound();
        }

        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        $namespace = is_array($params) && is_string($params['namespace'] ?? null)
            ? $params['namespace']
            : '';
        $requestedFile = is_array($params) && is_string($params['file'] ?? null)
            ? $params['file']
            : '';

        if (!AdminAssetRegistry::isValidNamespaceSyntax($namespace) || !self::isValidAssetKey($requestedFile)) {
            return $this->notFound();
        }

        $entry = $this->assetRegistry->resolveAsset($namespace, $requestedFile);
        if ($entry === null) {
            return $this->notFound();
        }

        $resolvedPath = self::resolveExtensionAssetPath($entry['path']);
        if ($resolvedPath === null) {
            return $this->notFound();
        }

        return $this->serveFile($resolvedPath, $entry['contentType']);
    }

    /**
     * @return array<string, array{path: string, contentType: string, baseDir: ?string}>
     */
    private function resolveActiveAssets(): array
    {
        if ($this->settingsResolver === null) {
            return $this->assets;
        }

        $resolved = $this->assets;

        foreach ($this->settingsResolver->activeTheme()->assets() as $key => $entry) {
            if (!self::isValidAssetKey($key)) {
                continue;
            }

            $resolved[$key] = [
                'path' => $entry['path'],
                'contentType' => $entry['contentType'],
                'baseDir' => null,
            ];
        }

        return $resolved;
    }

    private static function isValidAssetKey(string $key): bool
    {
        if ($key === '' || str_contains($key, '..')) {
            return false;
        }

        return preg_match(self::ASSET_KEY_PATTERN, $key) === 1;
    }

    /**
     * @return array{path: string, contentType: string}|null
     */
    private function resolveOverrideAsset(string $requestedFile): ?array
    {
        if ($this->overrideDirectory === null) {
            return null;
        }

        $extension = strtolower(pathinfo($requestedFile, PATHINFO_EXTENSION));
        if (!array_key_exists($extension, self::ALLOWED_OVERRIDE_EXTENSIONS)) {
            return null;
        }

        $baseOverrideDir = realpath($this->overrideDirectory);
        if ($baseOverrideDir === false) {
            return null;
        }

        $candidatePath = realpath($baseOverrideDir . DIRECTORY_SEPARATOR . $requestedFile);
        if (
            $candidatePath === false
            || !str_starts_with($candidatePath, $baseOverrideDir . DIRECTORY_SEPARATOR)
            || !is_file($candidatePath)
        ) {
            return null;
        }

        return [
            'path' => $candidatePath,
            'contentType' => self::ALLOWED_OVERRIDE_EXTENSIONS[$extension],
        ];
    }

    private function resolveAllowlistedPath(string $path, ?string $baseDir): ?string
    {
        if ($baseDir !== null) {
            $resolvedBaseDir = realpath($baseDir);
            if ($resolvedBaseDir === false) {
                return null;
            }

            $resolvedPath = realpath($resolvedBaseDir . DIRECTORY_SEPARATOR . $path);
            if (
                $resolvedPath === false
                || !str_starts_with($resolvedPath, $resolvedBaseDir . DIRECTORY_SEPARATOR)
                || !is_file($resolvedPath)
            ) {
                return null;
            }

            return $resolvedPath;
        }

        $resolvedPath = realpath($path);
        if ($resolvedPath === false || !is_file($resolvedPath)) {
            return null;
        }

        return $resolvedPath;
    }

    /**
     * Resolves an extension asset path while rejecting `..` segments and symlinks
     * that escape the file's declared parent directory.
     */
    private static function resolveExtensionAssetPath(string $declaredPath): ?string
    {
        if (
            trim($declaredPath) === ''
            || preg_match('/[\x00-\x1F\x7F]/', $declaredPath) === 1
            || preg_match('#(?:^|[\\/])\.\.(?:[\\/]|$)#', $declaredPath) === 1
        ) {
            return null;
        }

        $declaredDir = realpath(dirname($declaredPath));
        $resolvedPath = realpath($declaredPath);

        if (
            $declaredDir === false
            || $resolvedPath === false
            || !is_file($resolvedPath)
            || !str_starts_with($resolvedPath, $declaredDir . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $resolvedPath;
    }

    private function serveFile(string $resolvedPath, string $contentType): ResponseInterface
    {
        $contents = file_get_contents($resolvedPath);

        if ($contents === false) {
            return $this->notFound();
        }

        return $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL)
            ->withBody($this->streamFactory->createStream($contents));
    }

    private function notFound(): ResponseInterface
    {
        return $this->responseFactory
            ->createResponse(404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL)
            ->withBody($this->streamFactory->createStream('Asset not found.'));
    }
}
