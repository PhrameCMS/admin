<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface;

/**
 * Registers template namespaces exposed to the Admin UI renderer.
 */
interface AdminTemplateNamespaceProviderInterface extends TemplateNamespaceProviderInterface
{
    public const string SERVICE_TAG = 'phrame.admin_template_namespace';
}
