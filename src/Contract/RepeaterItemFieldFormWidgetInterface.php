<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

/**
 * Optional companion interface for {@see FieldFormWidgetInterface} implementations
 * that supply a single-item template partial for multi-value fields.
 *
 * When a multi-value field resolves a widget implementing this interface and
 * `itemTemplate()` returns a non-null template name, `partials/form_fields.html.twig`
 * renders that partial inside PhrameCMS's built-in `[data-repeater]` wrapper
 * (automatically inheriting `+ Add`, `Remove`, `data-repeater-max` cardinality limits,
 * and `<template data-repeater-template>` cloning).
 *
 * Widgets that do not implement this interface (or return null from `itemTemplate()`)
 * retain full multi-value control via {@see FieldFormWidgetInterface::template()}.
 */
interface RepeaterItemFieldFormWidgetInterface extends FieldFormWidgetInterface
{
    /**
     * Optional single-item template partial (e.g. `@my_module/widgets/media_item.html.twig`).
     *
     * Receives: `field`, `item_value`, `input_name`, `input_id`, `aria_label`, `is_template`, `index`.
     */
    public function itemTemplate(): ?string;
}
