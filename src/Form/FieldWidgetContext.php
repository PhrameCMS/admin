<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use PhrameCms\Admin\Exception\AdminException;

/**
 * Immutable field metadata context passed to ContextAwareFieldFormWidgetInterface::supportsContext().
 *
 * Contains only metadata available identically during schema mapping (before widget
 * selection), submission coercion, and form view formatting so all three phases
 * deterministically resolve the same widget.
 */
final readonly class FieldWidgetContext
{
    /**
     * @param list<string> $targetBundles
     * @param list<string> $enumOptions
     *
     * @throws AdminException
     */
    public function __construct(
        public string $fieldName,
        public string $fieldType,
        public bool $multiple = false,
        public int $cardinality = 1,
        public ?string $schemaType = null,
        public ?string $targetEntityType = null,
        public array $targetBundles = [],
        public array $enumOptions = [],
        public ?string $pattern = null,
        public bool $required = false,
    ) {
        if (trim($fieldName) === '') {
            throw new AdminException('Field widget context fieldName must be a non-empty string.');
        }

        if (trim($fieldType) === '') {
            throw new AdminException('Field widget context fieldType must be a non-empty string.');
        }
    }

    public static function fromDescriptor(FormFieldDescriptor $descriptor): self
    {
        return new self(
            fieldName: $descriptor->name,
            fieldType: $descriptor->fieldType,
            multiple: $descriptor->multiple,
            cardinality: $descriptor->cardinality,
            schemaType: $descriptor->schemaType,
            targetEntityType: $descriptor->targetEntityType,
            targetBundles: $descriptor->targetBundles,
            enumOptions: $descriptor->enumOptions,
            pattern: $descriptor->pattern,
            required: $descriptor->required,
        );
    }
}
