<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use JsonSerializable;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Entity\Field\Type\TextFieldType;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class FormFieldDescriptor implements JsonSerializable
{
    /** @var list<string> */
    public const array INPUT_TYPES = [
        'text',
        'textarea',
        'number',
        'checkbox',
        'datetime-local',
        'json',
        'color',
        'date',
        'time',
        'email',
        'url',
        'tel',
        'range',
        'search',
    ];

    /** @var list<string> */
    public const array SCHEMA_TYPES = [
        'string',
        'integer',
        'number',
        'boolean',
        'object',
        'array',
    ];

    /**
     * @param list<string> $enumOptions
     * @param list<string> $targetBundles
     *
     * @throws AdminException
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $fieldType,
        public string $inputType,
        public bool $required = false,
        public bool $multiple = false,
        public int $cardinality = 1,
        public string $description = '',
        public ?string $pattern = null,
        public int|float|null $min = null,
        public int|float|null $max = null,
        public array $enumOptions = [],
        public mixed $defaultValue = null,
        public ?string $widgetTemplate = null,
        public ?string $schemaType = null,
        public ?string $targetEntityType = null,
        public array $targetBundles = [],
        public ?string $textFormat = null,
        public ?int $minLength = null,
        public ?int $maxLength = null,
        public int $weight = 0,
    ) {
        if (trim($name) === '') {
            throw new AdminException('Form field descriptor name must be a non-empty string.');
        }

        if (trim($label) === '') {
            throw new AdminException('Form field descriptor label must be a non-empty string.');
        }

        if (trim($fieldType) === '') {
            throw new AdminException('Form field descriptor fieldType must be a non-empty string.');
        }

        if (!in_array($inputType, self::INPUT_TYPES, true)) {
            throw new AdminException(sprintf(
                'Invalid form inputType "%s". Allowed types: %s.',
                $inputType,
                implode(', ', self::INPUT_TYPES),
            ));
        }

        if ($cardinality === 0 || $cardinality < FieldStorageDefinition::UNLIMITED_CARDINALITY) {
            throw new AdminException(sprintf(
                'Invalid cardinality %d for form field "%s". Cardinality must be 1, greater than 1, or -1 (unlimited).',
                $cardinality,
                $name,
            ));
        }

        if ($multiple !== ($cardinality !== 1)) {
            throw new AdminException(sprintf(
                'Form field "%s" has inconsistent multiple=%s and cardinality=%d.',
                $name,
                $multiple ? 'true' : 'false',
                $cardinality,
            ));
        }

        if ($min !== null && $max !== null && $min > $max) {
            throw new AdminException(sprintf(
                'Form field "%s" minimum (%s) cannot exceed maximum (%s).',
                $name,
                (string) $min,
                (string) $max,
            ));
        }

        if ($widgetTemplate !== null && trim($widgetTemplate) === '') {
            throw new AdminException(sprintf(
                'Form field "%s" widgetTemplate must be null or a non-empty template name.',
                $name,
            ));
        }

        if ($schemaType !== null && !in_array($schemaType, self::SCHEMA_TYPES, true)) {
            throw new AdminException(sprintf(
                'Invalid schemaType "%s" for form field "%s". Allowed types: %s.',
                $schemaType,
                $name,
                implode(', ', self::SCHEMA_TYPES),
            ));
        }

        if ($targetEntityType !== null && trim($targetEntityType) === '') {
            throw new AdminException(sprintf(
                'Form field "%s" targetEntityType must be null or a non-empty string.',
                $name,
            ));
        }

        if ($textFormat !== null && !in_array($textFormat, TextFieldType::ALLOWED_FORMATS, true)) {
            throw new AdminException(sprintf(
                'Invalid textFormat "%s" for form field "%s". Allowed formats: %s.',
                $textFormat,
                $name,
                implode(', ', TextFieldType::ALLOWED_FORMATS),
            ));
        }

        if ($minLength !== null && $minLength < 0) {
            throw new AdminException(sprintf(
                'Form field "%s" minLength (%d) must be non-negative.',
                $name,
                $minLength,
            ));
        }

        if ($maxLength !== null && $maxLength < 0) {
            throw new AdminException(sprintf(
                'Form field "%s" maxLength (%d) must be non-negative.',
                $name,
                $maxLength,
            ));
        }

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new AdminException(sprintf(
                'Form field "%s" minLength (%d) cannot exceed maxLength (%d).',
                $name,
                $minLength,
                $maxLength,
            ));
        }
    }

    /**
     * @return array{
     *     name: string,
     *     label: string,
     *     fieldType: string,
     *     inputType: string,
     *     required: bool,
     *     multiple: bool,
     *     cardinality: int,
     *     description: string,
     *     pattern: ?string,
     *     min: int|float|null,
     *     max: int|float|null,
     *     enumOptions: list<string>,
     *     defaultValue: mixed,
     *     widgetTemplate: ?string,
     *     schemaType: ?string,
     *     targetEntityType: ?string,
     *     targetBundles: list<string>,
     *     textFormat: ?string,
     *     minLength: ?int,
     *     maxLength: ?int,
     *     weight: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'fieldType' => $this->fieldType,
            'inputType' => $this->inputType,
            'required' => $this->required,
            'multiple' => $this->multiple,
            'cardinality' => $this->cardinality,
            'description' => $this->description,
            'pattern' => $this->pattern,
            'min' => $this->min,
            'max' => $this->max,
            'enumOptions' => $this->enumOptions,
            'defaultValue' => $this->defaultValue,
            'widgetTemplate' => $this->widgetTemplate,
            'schemaType' => $this->schemaType,
            'targetEntityType' => $this->targetEntityType,
            'targetBundles' => $this->targetBundles,
            'textFormat' => $this->textFormat,
            'minLength' => $this->minLength,
            'maxLength' => $this->maxLength,
            'weight' => $this->weight,
        ];
    }

    /**
     * @return array{
     *     name: string,
     *     label: string,
     *     fieldType: string,
     *     inputType: string,
     *     required: bool,
     *     multiple: bool,
     *     cardinality: int,
     *     description: string,
     *     pattern: ?string,
     *     min: int|float|null,
     *     max: int|float|null,
     *     enumOptions: list<string>,
     *     defaultValue: mixed,
     *     widgetTemplate: ?string,
     *     schemaType: ?string,
     *     targetEntityType: ?string,
     *     targetBundles: list<string>,
     *     textFormat: ?string,
     *     minLength: ?int,
     *     maxLength: ?int,
     *     weight: int,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
