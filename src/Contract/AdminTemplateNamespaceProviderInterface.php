<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

interface AdminTemplateNamespaceProviderInterface
{
    public const string SERVICE_TAG = 'phrame.admin_template_namespace';

    /**
     * Map of template namespace name (without '@') => absolute template directory path.
     *
     * @return array<string, string>
     */
    public function namespaces(): array;
}
