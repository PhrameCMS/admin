<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Admin\Exception\AdminTemplateException;

interface TemplateRendererInterface
{
    /**
     * Render a named template with the provided context variables.
     *
     * @param array<string, mixed> $context
     *
     * @throws AdminTemplateException
     */
    public function render(string $template, array $context = []): string;
}
