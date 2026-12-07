<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Bridge;

use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Admin\Exception\AdminTemplateException;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\View\AdminPresenter;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * Internal Twig Anti-Corruption Layer implementing {@see TemplateRendererInterface}.
 *
 * Twig types are strictly encapsulated inside this bridge and never exposed in
 * any public contract or method signature.
 */
final class TwigTemplateRenderer implements ThemeAwareTemplateRendererInterface
{
    public const string BASE_NAMESPACE = 'admin_base';
    public const string NAMESPACE_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    private readonly string $builtInTemplatesDir;

    /** @var list<string> */
    private readonly array $projectOverridePaths;

    /** @var array<string, string> */
    private readonly array $namespaces;

    private readonly ?string $cacheDir;
    private readonly bool $debug;
    private readonly ?AdminSettingsResolver $settingsResolver;

    /** @var array<string, Environment> */
    private array $environments = [];

    /**
     * @param string|list<string>|null $templatePaths
     * @param array<string, string> $namespaces
     * @param list<AdminTemplateNamespaceProviderInterface> $namespaceProviders
     * @param list<string> $projectOverridePaths
     *
     * @throws AdminTemplateException
     */
    public function __construct(
        string|array|null $templatePaths = null,
        ?string $cacheDir = null,
        bool $debug = false,
        ?string $baseTemplatesDir = null,
        ?AdminSettingsResolver $settingsResolver = null,
        array $namespaces = [],
        array $namespaceProviders = [],
        array $projectOverridePaths = [],
    ) {
        $builtInTemplatesDir = self::normalizeBaseTemplatesDir($baseTemplatesDir);

        if ($cacheDir !== null && trim($cacheDir) === '') {
            throw new AdminTemplateException('Template cache directory must be a non-empty path or null.');
        }

        $normalizedNamespaces = self::normalizeNamespaces($namespaces, $namespaceProviders);

        $this->builtInTemplatesDir = $builtInTemplatesDir;
        $this->cacheDir = $cacheDir;
        $this->debug = $debug;
        $this->settingsResolver = $settingsResolver;
        $this->namespaces = $normalizedNamespaces;

        $validatedOverridePaths = self::validateOverridePaths($projectOverridePaths);

        if ($settingsResolver !== null) {
            $this->projectOverridePaths = [
                ...$validatedOverridePaths,
                ...self::validateOverridePaths($templatePaths),
            ];

            return;
        }

        $this->projectOverridePaths = $validatedOverridePaths;
        $paths = self::normalizeTemplatePaths($templatePaths, $builtInTemplatesDir);
        $this->environments['static'] = self::createEnvironment(
            $paths,
            $builtInTemplatesDir,
            $cacheDir,
            $debug,
            $this->projectOverridePaths,
            $normalizedNamespaces,
        );
    }

    /**
     * Builds a renderer with layered template resolution order:
     * `[...$projectOverridePaths, ...$activeThemePaths, $builtInTemplatesDir]`.
     *
     * @param list<string> $projectOverridePaths
     * @param list<string> $activeThemePaths
     * @param array<string, string> $namespaces
     * @param list<AdminTemplateNamespaceProviderInterface> $namespaceProviders
     *
     * @throws AdminTemplateException
     */
    public static function fromLayers(
        array $projectOverridePaths = [],
        array $activeThemePaths = [],
        ?string $builtInTemplatesDir = null,
        ?string $cacheDir = null,
        bool $debug = false,
        array $namespaces = [],
        array $namespaceProviders = [],
    ): self {
        $layeredPaths = [...$projectOverridePaths, ...$activeThemePaths];

        return new self(
            templatePaths: $layeredPaths === [] ? null : $layeredPaths,
            cacheDir: $cacheDir,
            debug: $debug,
            baseTemplatesDir: $builtInTemplatesDir,
            namespaces: $namespaces,
            namespaceProviders: $namespaceProviders,
            projectOverridePaths: $projectOverridePaths,
        );
    }

    /**
     * Builds a renderer that dynamically resolves active theme template paths on each render
     * via {@see AdminSettingsResolver} so theme switches take effect immediately.
     *
     * @param list<string> $projectOverridePaths
     * @param array<string, string> $namespaces
     * @param list<AdminTemplateNamespaceProviderInterface> $namespaceProviders
     *
     * @throws AdminTemplateException
     */
    public static function fromSettingsResolver(
        AdminSettingsResolver $settingsResolver,
        array $projectOverridePaths = [],
        ?string $builtInTemplatesDir = null,
        ?string $cacheDir = null,
        bool $debug = false,
        array $namespaces = [],
        array $namespaceProviders = [],
    ): self {
        return new self(
            cacheDir: $cacheDir,
            debug: $debug,
            baseTemplatesDir: $builtInTemplatesDir,
            settingsResolver: $settingsResolver,
            namespaces: $namespaces,
            namespaceProviders: $namespaceProviders,
            projectOverridePaths: $projectOverridePaths,
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws AdminTemplateException
     */
    public function render(string $template, array $context = []): string
    {
        return $this->renderResolved($template, $context, null);
    }

    /**
     * @param array<string, mixed> $context
     * @param list<string> $activeThemePaths
     *
     * @throws AdminTemplateException
     */
    public function renderWithThemePaths(string $template, array $context = [], array $activeThemePaths = []): string
    {
        return $this->renderResolved($template, $context, $activeThemePaths);
    }

    /**
     * @param array<string, mixed> $context
     * @param list<string>|null $activeThemePaths
     *
     * @throws AdminTemplateException
     */
    private function renderResolved(string $template, array $context, ?array $activeThemePaths): string
    {
        if (trim($template) === '') {
            throw new AdminTemplateException('Template name must be a non-empty string.');
        }

        $twig = $this->resolveEnvironment($activeThemePaths);

        try {
            return $twig->render($template, $context);
        } catch (TwigError $exception) {
            throw new AdminTemplateException(
                sprintf('Failed to render template "%s": %s', $template, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * @param list<string>|null $activeThemePaths
     *
     * @throws AdminTemplateException
     */
    private function resolveEnvironment(?array $activeThemePaths = null): Environment
    {
        if ($this->settingsResolver === null) {
            return $this->environments['static'];
        }

        $resolvedThemePaths = $activeThemePaths ?? $this->settingsResolver->activeTheme()->templatePaths();
        $layeredPaths = [...$this->projectOverridePaths, ...$resolvedThemePaths];
        $paths = self::normalizeTemplatePaths(
            $layeredPaths === [] ? null : $layeredPaths,
            $this->builtInTemplatesDir,
        );
        $cacheKey = implode("\0", $paths);

        if (!isset($this->environments[$cacheKey])) {
            $this->environments[$cacheKey] = self::createEnvironment(
                $paths,
                $this->builtInTemplatesDir,
                $this->cacheDir,
                $this->debug,
                $this->projectOverridePaths,
                $this->namespaces,
            );
        }

        return $this->environments[$cacheKey];
    }

    /**
     * @param non-empty-list<string> $paths
     * @param list<string> $projectOverridePaths
     * @param array<string, string> $namespaces
     *
     * @throws AdminTemplateException
     */
    private static function createEnvironment(
        array $paths,
        string $builtInTemplatesDir,
        ?string $cacheDir,
        bool $debug,
        array $projectOverridePaths = [],
        array $namespaces = [],
    ): Environment {
        try {
            $loader = new FilesystemLoader($paths);
            $loader->addPath($builtInTemplatesDir, self::BASE_NAMESPACE);

            foreach ($namespaces as $namespace => $directory) {
                foreach ($projectOverridePaths as $overridePath) {
                    $moduleOverrideDir = self::canonicalPathKey($overridePath) . '/modules/' . $namespace;
                    if (is_dir($moduleOverrideDir)) {
                        $loader->addPath($moduleOverrideDir, $namespace);
                    }
                }

                $loader->addPath($directory, $namespace);
            }
        } catch (TwigError $exception) {
            throw new AdminTemplateException(
                sprintf('Failed to initialize template loader: %s', $exception->getMessage()),
                0,
                $exception,
            );
        }

        $environment = new Environment($loader, [
            'autoescape' => 'html',
            'strict_variables' => true,
            'debug' => $debug,
            'cache' => $cacheDir ?? false,
        ]);

        $environment->addFilter(new TwigFilter('admin_state', [AdminPresenter::class, 'workflowStateLabel']));
        $environment->addFilter(new TwigFilter('admin_transition_verb', [AdminPresenter::class, 'workflowTransitionVerb']));
        $environment->addFilter(new TwigFilter('admin_enum_label', [AdminPresenter::class, 'humanizeEnumValue']));
        $environment->addFilter(new TwigFilter('admin_time_text', [AdminPresenter::class, 'formatTimestamp']));
        $environment->addFilter(new TwigFilter('admin_time', [AdminPresenter::class, 'formatTimestampHtml'], ['is_safe' => ['html']]));

        return $environment;
    }

    /**
     * @param array<string, string> $namespaces
     * @param list<AdminTemplateNamespaceProviderInterface> $namespaceProviders
     *
     * @return array<string, string>
     *
     * @throws AdminTemplateException
     */
    private static function normalizeNamespaces(array $namespaces, array $namespaceProviders): array
    {
        $normalized = [];

        foreach ($namespaces as $namespace => $directory) {
            self::registerValidatedNamespace($normalized, $namespace, $directory);
        }

        foreach ($namespaceProviders as $provider) {
            foreach ($provider->namespaces() as $namespace => $directory) {
                self::registerValidatedNamespace($normalized, $namespace, $directory);
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $normalized
     *
     * @throws AdminTemplateException
     */
    private static function registerValidatedNamespace(
        array &$normalized,
        string $namespace,
        string $directory,
    ): void {
        if (preg_match(self::NAMESPACE_PATTERN, $namespace) !== 1) {
            throw new AdminTemplateException(sprintf(
                'Invalid template namespace "%s": must match %s.',
                $namespace,
                self::NAMESPACE_PATTERN,
            ));
        }

        if ($namespace === self::BASE_NAMESPACE) {
            throw new AdminTemplateException(sprintf(
                'Template namespace "%s" is reserved.',
                $namespace,
            ));
        }

        if (array_key_exists($namespace, $normalized)) {
            throw new AdminTemplateException(sprintf(
                'Duplicate template namespace "%s".',
                $namespace,
            ));
        }

        if (trim($directory) === '') {
            throw new AdminTemplateException(sprintf(
                'Template namespace "%s" directory must be a non-empty string.',
                $namespace,
            ));
        }

        if (!is_dir($directory)) {
            throw new AdminTemplateException(sprintf(
                'Template namespace "%s" directory "%s" must be an existing directory.',
                $namespace,
                $directory,
            ));
        }

        $normalized[$namespace] = $directory;
    }

    /**
     * @param string|list<string>|null $templatePaths
     *
     * @return list<string>
     *
     * @throws AdminTemplateException
     */
    private static function validateOverridePaths(string|array|null $templatePaths): array
    {
        if ($templatePaths === null) {
            return [];
        }

        $rawPaths = is_string($templatePaths) ? [$templatePaths] : $templatePaths;
        $validated = [];

        foreach ($rawPaths as $path) {
            if (trim($path) === '') {
                throw new AdminTemplateException('Template directory path must be a non-empty string.');
            }

            $validated[] = $path;
        }

        return $validated;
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
