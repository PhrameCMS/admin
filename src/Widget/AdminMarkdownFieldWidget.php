<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Widget;

use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;

/**
 * Admin-scoped Markdown editor widget for `text` fields with `format: "markdown"`.
 *
 * Keeps Markdown toolbar/preview/focus-mode authoring UI strictly inside `phramecms/admin`
 * while delegating coercion and value formatting to `phramecms/form`'s built-in pipeline.
 */
final readonly class AdminMarkdownFieldWidget implements
    ContextAwareFieldFormWidgetInterface,
    RepeaterItemFieldFormWidgetInterface
{
    public const string ITEM_TEMPLATE = 'partials/widgets/markdown_item.html.twig';

    public function supports(string $fieldType): bool
    {
        return false;
    }

    public function supportsContext(FieldWidgetContext $context): bool
    {
        return $context->scope === FormModule::ADMIN_SCOPE
            && $context->fieldType === 'text'
            && $context->textFormat === 'markdown';
    }

    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string {
        return 'textarea';
    }

    public function template(): ?string
    {
        return null;
    }

    public function itemTemplate(): string
    {
        return self::ITEM_TEMPLATE;
    }

    public function coerce(
        mixed $rawValue,
        FormFieldDescriptor $descriptor,
        string $path,
    ): FieldCoercionResult {
        return FieldCoercionResult::delegate();
    }

    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
    {
        return null;
    }
}
