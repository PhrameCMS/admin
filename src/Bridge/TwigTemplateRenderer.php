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
    ) {
        $paths = self::normalizeTemplatePaths($templatePaths);

        if ($cacheDir !== null && trim($cacheDir) === '') {
            throw new AdminTemplateException('Template cache directory must be a non-empty path or null.');
        }

        try {
            $loader = new FilesystemLoader($paths);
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
     * @param string|list<string>|null $templatePaths
     *
     * @return non-empty-list<string>
     *
     * @throws AdminTemplateException
     */
    private static function normalizeTemplatePaths(string|array|null $templatePaths): array
    {
        if ($templatePaths === null) {
            $rawPaths = [dirname(__DIR__, 2) . '/templates'];
        } elseif (is_string($templatePaths)) {
            $rawPaths = [$templatePaths];
        } else {
            $rawPaths = $templatePaths;
        }

        if ($rawPaths === []) {
            throw new AdminTemplateException('At least one template directory must be configured.');
        }

        $normalized = [];
        foreach ($rawPaths as $path) {
            if (trim($path) === '') {
                throw new AdminTemplateException('Template directory path must be a non-empty string.');
            }

            $normalized[] = $path;
        }

        return $normalized;
    }
}
