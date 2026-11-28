<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use PhrameCms\Admin\Contract\ContextAwareFieldFormWidgetInterface;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;

/**
 * Shared resolution algorithm for SchemaFormMapper and FormViewBuilder.
 *
 * Matching ContextAwareFieldFormWidgetInterface implementations take precedence
 * over type-only FieldFormWidgetInterface widgets so contextual widgets (such as
 * a media picker for entity_reference targeting "media") cleanly override generic
 * type-only fallbacks regardless of equal-priority registration order. Within each
 * tier, the caller-supplied priority order is preserved.
 */
final readonly class FieldWidgetResolver
{
    /**
     * @param list<FieldFormWidgetInterface> $widgets
     */
    public static function resolve(array $widgets, FieldWidgetContext $context): ?FieldFormWidgetInterface
    {
        foreach ($widgets as $widget) {
            if ($widget instanceof ContextAwareFieldFormWidgetInterface && $widget->supportsContext($context)) {
                return $widget;
            }
        }

        foreach ($widgets as $widget) {
            if (!$widget instanceof ContextAwareFieldFormWidgetInterface && $widget->supports($context->fieldType)) {
                return $widget;
            }
        }

        return null;
    }
}
