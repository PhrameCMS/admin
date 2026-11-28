<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Admin\Exception\AdminTemplateException;

interface ThemeAwareTemplateRendererInterface extends TemplateRendererInterface
{
    /**
     * Render a named template using explicit active theme template paths for this render pass.
     *
     * @param array<string, mixed> $context
     * @param list<string> $activeThemePaths
     *
     * @throws AdminTemplateException
     */
    public function renderWithThemePaths(string $template, array $context = [], array $activeThemePaths = []): string;
}
