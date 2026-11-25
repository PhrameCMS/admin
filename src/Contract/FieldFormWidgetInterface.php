<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Admin\Form\FieldCoercionResult;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

interface FieldFormWidgetInterface
{
    public const string SERVICE_TAG = 'phrame.admin_field_widget';

    public function supports(string $fieldType): bool;

    public function inputType(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): string;

    /**
     * Optional template partial (e.g., "@my_module/widgets/markdown.html.twig").
     * Return null to render using the built-in partials/form_fields.html.twig control.
     */
    public function template(): ?string;

    public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult;

    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): string;
}
