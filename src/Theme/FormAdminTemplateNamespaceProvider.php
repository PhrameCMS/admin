<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Theme;

use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Form\FormModule;

/**
 * Exposes `phramecms/form`'s bundled `@form` template namespace to the Admin UI renderer.
 */
final readonly class FormAdminTemplateNamespaceProvider implements AdminTemplateNamespaceProviderInterface
{
    /**
     * @return array<string, string>
     */
    public function namespaces(): array
    {
        return [
            FormModule::TEMPLATE_NAMESPACE => FormModule::templatesDir(),
        ];
    }
}
