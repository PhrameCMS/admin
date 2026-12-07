<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Asset;

use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AssetController;

/**
 * Validated registry of module/widget {@see AdminAssetProviderInterface} services.
 *
 * Enforces strict namespace naming, duplicate namespace rejection, allowlist key
 * validation, same-origin CSP URL checks, and optional path-prefix scoping.
 */
final readonly class AdminAssetRegistry
{
    public const string NAMESPACE_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    /** @var list<string> */
    public const array RESERVED_NAMESPACES = [
        'admin',
        'admin_base',
        'core',
        'default',
        'ext',
        'theme',
    ];

    /**
     * @var array<string, array{
     *     assets: array<string, array{path: string, contentType: string}>,
     *     stylesheets: list<string>,
     *     scripts: list<string>,
     *     pathPrefixes: list<string>,
     * }>
     */
    private array $providers;

    /**
     * @param iterable<AdminAssetProviderInterface> $providers
     *
     * @throws AdminException
     */
    public function __construct(iterable $providers = [])
    {
        $indexed = [];

        foreach ($providers as $provider) {
            $namespace = $provider->namespace();
            self::assertValidNamespace($namespace);

            if (array_key_exists($namespace, $indexed)) {
                throw new AdminException(sprintf(
                    'Duplicate admin asset namespace "%s". Each AdminAssetProviderInterface must declare a unique namespace.',
                    $namespace,
                ));
            }

            $validatedAssets = [];
            foreach ($provider->assets() as $key => $entry) {
                if (!self::isValidAssetKey($key)) {
                    throw new AdminException(sprintf(
                        'Invalid asset key "%s" in admin asset namespace "%s".',
                        $key,
                        $namespace,
                    ));
                }

                $path = $entry['path'];
                if (trim($path) === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
                    throw new AdminException(sprintf(
                        'Invalid file path for asset "%s/%s".',
                        $namespace,
                        $key,
                    ));
                }

                $contentType = trim($entry['contentType']);
                if ($contentType === '' || preg_match('/[\x00-\x1F\x7F]/', $contentType) === 1) {
                    throw new AdminException(sprintf(
                        'Invalid Content-Type for asset "%s/%s".',
                        $namespace,
                        $key,
                    ));
                }

                $validatedAssets[$key] = [
                    'path' => $path,
                    'contentType' => $contentType,
                ];
            }

            $stylesheets = self::validateUrls($provider->stylesheets(), $namespace, 'stylesheet');
            $scripts = self::validateUrls($provider->scripts(), $namespace, 'script');
            $pathPrefixes = self::validatePathPrefixes($provider->pathPrefixes(), $namespace);

            $indexed[$namespace] = [
                'assets' => $validatedAssets,
                'stylesheets' => $stylesheets,
                'scripts' => $scripts,
                'pathPrefixes' => $pathPrefixes,
            ];
        }

        $this->providers = $indexed;
    }

    /**
     * Resolves an allowlisted asset entry by namespace and asset key, returning null
     * if either is invalid or unregistered.
     *
     * @return array{path: string, contentType: string}|null
     */
    public function resolveAsset(string $namespace, string $file): ?array
    {
        if (!self::isValidNamespaceSyntax($namespace) || !self::isValidAssetKey($file)) {
            return null;
        }

        return $this->providers[$namespace]['assets'][$file] ?? null;
    }

    /**
     * Returns ordered, deduplicated same-origin stylesheet URLs applicable to `$currentPath`.
     *
     * @return list<string>
     */
    public function stylesheetsForPath(string $currentPath): array
    {
        $urls = [];
        foreach ($this->providers as $entry) {
            if (!self::matchesPathPrefixes($currentPath, $entry['pathPrefixes'])) {
                continue;
            }

            foreach ($entry['stylesheets'] as $url) {
                if (!in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    /**
     * Returns ordered, deduplicated same-origin script URLs applicable to `$currentPath`.
     *
     * @return list<string>
     */
    public function scriptsForPath(string $currentPath): array
    {
        $urls = [];
        foreach ($this->providers as $entry) {
            if (!self::matchesPathPrefixes($currentPath, $entry['pathPrefixes'])) {
                continue;
            }

            foreach ($entry['scripts'] as $url) {
                if (!in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    /**
     * @return list<string>
     */
    public function namespaces(): array
    {
        return array_keys($this->providers);
    }

    public static function isValidNamespaceSyntax(string $namespace): bool
    {
        return preg_match(self::NAMESPACE_PATTERN, $namespace) === 1;
    }

    /**
     * @throws AdminException
     */
    private static function assertValidNamespace(string $namespace): void
    {
        if (!self::isValidNamespaceSyntax($namespace)) {
            throw new AdminException(sprintf(
                'Invalid admin asset namespace "%s". Namespaces must match ^[a-z][a-z0-9_]*$.',
                $namespace,
            ));
        }

        if (in_array($namespace, self::RESERVED_NAMESPACES, true)) {
            throw new AdminException(sprintf(
                'Admin asset namespace "%s" is reserved and cannot be registered.',
                $namespace,
            ));
        }
    }

    private static function isValidAssetKey(string $key): bool
    {
        if ($key === '' || str_contains($key, '..')) {
            return false;
        }

        return preg_match(AssetController::ASSET_KEY_PATTERN, $key) === 1;
    }

    /**
     * @param list<string> $urls
     *
     * @return list<string>
     *
     * @throws AdminException
     */
    private static function validateUrls(array $urls, string $namespace, string $kind): array
    {
        $validated = [];
        foreach ($urls as $url) {
            if (preg_match('/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]+\z/', $url) !== 1) {
                throw new AdminException(sprintf(
                    'Invalid %s URL "%s" in admin asset namespace "%s". URLs must be same-origin relative paths starting with "/".',
                    $kind,
                    $url,
                    $namespace,
                ));
            }

            $validated[] = $url;
        }

        return $validated;
    }

    /**
     * @param list<string> $prefixes
     *
     * @return list<string>
     *
     * @throws AdminException
     */
    private static function validatePathPrefixes(array $prefixes, string $namespace): array
    {
        $normalized = [];
        foreach ($prefixes as $prefix) {
            if (preg_match('/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/', $prefix) !== 1) {
                throw new AdminException(sprintf(
                    'Invalid path prefix "%s" in admin asset namespace "%s". Prefixes must start with "/".',
                    $prefix,
                    $namespace,
                ));
            }

            $trimmed = $prefix === '/' ? '/' : rtrim($prefix, '/');
            if (!in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        return $normalized;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function matchesPathPrefixes(string $currentPath, array $prefixes): bool
    {
        if ($prefixes === []) {
            return true;
        }

        $normalizedCurrent = $currentPath === '/' ? '/' : rtrim($currentPath, '/');

        foreach ($prefixes as $prefix) {
            if ($prefix === '/') {
                if (str_starts_with($normalizedCurrent, '/')) {
                    return true;
                }
                continue;
            }

            if ($normalizedCurrent === $prefix || str_starts_with($normalizedCurrent, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
