<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Admin\Form\FieldWidgetContext;

/**
 * Optional companion interface for FieldFormWidgetInterface implementations that
 * inspect field metadata beyond the base field type (for example, matching an
 * entity_reference field whose targetEntityType is "media").
 *
 * Implementations that only handle a contextual subset of a base field type SHOULD
 * return false from supports(string $fieldType) so legacy type-only callers do not
 * inadvertently select them for unrelated fields of the same base type.
 */
interface ContextAwareFieldFormWidgetInterface extends FieldFormWidgetInterface
{
    public function supportsContext(FieldWidgetContext $context): bool;
}
