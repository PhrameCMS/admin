<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Bridge;

use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Exception\AdminTemplateException;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\FilesystemLoader;

/**
 * Internal Twig Anti-Corruption Layer implementing {@see TemplateRendererInterface}.
 *
 * Twig types are strictly encapsulated inside this bridge and never exposed in
 * any public contract or method signature.
 */
final readonly class TwigTemplateRenderer implements TemplateRendererInterface
{
    public const string BASE_NAMESPACE = 'admin_base';

    private Environment $twig;

    /**
     * @param string|list<string>|null $templatePaths
     *
     * @throws AdminTemplateException
     */
    public function __construct(
        string|array|null $templatePaths = null,
        ?string $cacheDir = null,
        bool $debug = false,
        ?string $baseTemplatesDir = null,
    ) {
        $builtInTemplatesDir = self::normalizeBaseTemplatesDir($baseTemplatesDir);
        $paths = self::normalizeTemplatePaths($templatePaths, $builtInTemplatesDir);

        if ($cacheDir !== null && trim($cacheDir) === '') {
            throw new AdminTemplateException('Template cache directory must be a non-empty path or null.');
        }

        try {
            $loader = new FilesystemLoader($paths);
            $loader->addPath($builtInTemplatesDir, self::BASE_NAMESPACE);
        } catch (TwigError $exception) {
            throw new AdminTemplateException(
                sprintf('Failed to initialize template loader: %s', $exception->getMessage()),
                0,
                $exception,
            );
        }

        $this->twig = new Environment($loader, [
            'autoescape' => 'html',
            'strict_variables' => true,
            'debug' => $debug,
            'cache' => $cacheDir ?? false,
        ]);
    }

    /**
     * Builds a renderer with layered template resolution order:
     * `[...$projectOverridePaths, ...$activeThemePaths, $builtInTemplatesDir]`.
     *
     * @param list<string> $projectOverridePaths
     * @param list<string> $activeThemePaths
     *
     * @throws AdminTemplateException
     */
    public static function fromLayers(
        array $projectOverridePaths = [],
        array $activeThemePaths = [],
        ?string $builtInTemplatesDir = null,
        ?string $cacheDir = null,
        bool $debug = false,
    ): self {
        $layeredPaths = [...$projectOverridePaths, ...$activeThemePaths];

        return new self(
            templatePaths: $layeredPaths === [] ? null : $layeredPaths,
            cacheDir: $cacheDir,
            debug: $debug,
            baseTemplatesDir: $builtInTemplatesDir,
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws AdminTemplateException
     */
    public function render(string $template, array $context = []): string
    {
        if (trim($template) === '') {
            throw new AdminTemplateException('Template name must be a non-empty string.');
        }

        try {
            return $this->twig->render($template, $context);
        } catch (TwigError $exception) {
            throw new AdminTemplateException(
                sprintf('Failed to render template "%s": %s', $template, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * @throws AdminTemplateException
     */
    private static function normalizeBaseTemplatesDir(?string $baseTemplatesDir): string
    {
        if ($baseTemplatesDir === null) {
            return dirname(__DIR__, 2) . '/templates';
        }

        if (trim($baseTemplatesDir) === '') {
            throw new AdminTemplateException('Base template directory must be a non-empty string or null.');
        }

        return $baseTemplatesDir;
    }

    /**
     * @param string|list<string>|null $templatePaths
     *
     * @return non-empty-list<string>
     *
     * @throws AdminTemplateException
     */
    private static function normalizeTemplatePaths(string|array|null $templatePaths, string $builtInTemplatesDir): array
    {
        if ($templatePaths === null) {
            return [$builtInTemplatesDir];
        }

        $rawPaths = is_string($templatePaths) ? [$templatePaths] : $templatePaths;

        if ($rawPaths === []) {
            throw new AdminTemplateException('At least one template directory must be configured.');
        }

        $normalized = [];
        $seen = [];

        foreach ($rawPaths as $path) {
            if (trim($path) === '') {
                throw new AdminTemplateException('Template directory path must be a non-empty string.');
            }

            $key = self::canonicalPathKey($path);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $normalized[] = $path;
            }
        }

        $builtInKey = self::canonicalPathKey($builtInTemplatesDir);
        if (!isset($seen[$builtInKey])) {
            $normalized[] = $builtInTemplatesDir;
        }

        return $normalized;
    }

    private static function canonicalPathKey(string $path): string
    {
        $trimmed = rtrim($path, '/\\');

        return $trimmed === '' ? $path : $trimmed;
    }
}
