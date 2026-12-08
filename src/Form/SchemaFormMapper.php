<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Form;

use JsonException;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Field\Type\ColorFieldType;
use PhrameCms\Entity\Field\Type\SlugFieldType;
use PhrameCms\Entity\Field\Type\TextFieldType;
use PhrameCms\Entity\Field\Type\UrlFieldType;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class SchemaFormMapper
{
    private const string INTEGER_REGEX = '/\A[+-]?(?:0|[1-9]\d*)\z/';
    private const string FLOAT_REGEX = '/\A[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?\z/';
    private const string DATETIME_LOCAL_MINUTE_REGEX = '/\A\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}\z/';
    private const string DATETIME_LOCAL_SECOND_REGEX = '/\A\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?\z/';
    private const string COLOR_HEX_REGEX = '/\A#[0-9a-fA-F]{6}\z/';
    private const string CONTROL_CHAR_REGEX = '/[\x00-\x1F\x7F]/';
    private const string CONTROL_OR_WHITESPACE_REGEX = '/[\x00-\x1F\x7F\s]/u';
    private const string LABEL_TEMPLATE_TOKEN_REGEX = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var list<string> */
    private const array EDITORIAL_LEAD_FIELDS = [
        'title',
        'name',
        'label',
        'slug',
        'summary',
        'excerpt',
        'description',
        'body',
        'content',
    ];

    /** @var list<string> */
    private const array TRUTHY_STRINGS = ['1', 'true', 'on', 'yes'];

    /** @var list<string> */
    private const array FALSY_STRINGS = ['0', 'false', 'off', 'no', ''];

    /** @var list<string> */
    private const array BUILTIN_FIELD_TYPES = [
        'string',
        'text',
        'integer',
        'float',
        'boolean',
        'datetime',
        'json',
        'slug',
        'entity_reference',
        'url',
        'email',
        'color',
    ];

    /** @var list<FieldFormWidgetInterface> */
    private array $widgets;

    /**
     * @param iterable<FieldFormWidgetInterface> $widgets
     */
    public function __construct(iterable $widgets = [])
    {
        $resolved = [];
        foreach ($widgets as $widget) {
            $resolved[] = $widget;
        }

        $this->widgets = $resolved;
    }

    /**
     * Map a compiled bundle JSON Schema and optional FieldInstanceDefinition / FieldStorageDefinition
     * metadata into an ordered list of FormFieldDescriptor DTOs.
     *
     * @param array<string, mixed> $bundleSchema
     * @param iterable<FieldInstanceDefinition> $instances
     * @param iterable<FieldStorageDefinition> $storages
     *
     * @return list<FormFieldDescriptor>
     */
    public function mapFields(
        array $bundleSchema,
        iterable $instances = [],
        iterable $storages = [],
    ): array {
        $instancesByName = [];
        $instanceOrder = [];
        foreach ($instances as $instance) {
            $instancesByName[$instance->fieldName] = $instance;
            $instanceOrder[] = $instance->fieldName;
        }

        $storagesByName = [];
        foreach ($storages as $storage) {
            $storagesByName[$storage->name] = $storage;
        }

        $properties = [];
        if (isset($bundleSchema['properties']) && is_array($bundleSchema['properties'])) {
            foreach ($bundleSchema['properties'] as $fieldName => $propertySchema) {
                if (is_string($fieldName) && is_array($propertySchema)) {
                    /** @var array<string, mixed> $typedSchema */
                    $typedSchema = $propertySchema;
                    $properties[$fieldName] = $typedSchema;
                }
            }
        }

        $requiredFields = [];
        if (isset($bundleSchema['required']) && is_array($bundleSchema['required'])) {
            foreach ($bundleSchema['required'] as $requiredField) {
                if (is_string($requiredField)) {
                    $requiredFields[$requiredField] = true;
                }
            }
        }

        $orderedNames = [];
        foreach ($instanceOrder as $name) {
            $orderedNames[$name] = true;
        }
        foreach (array_keys($properties) as $name) {
            $orderedNames[$name] = true;
        }

        $descriptors = [];
        foreach (array_keys($orderedNames) as $fieldName) {
            $propertySchema = $properties[$fieldName] ?? [];
            $instance = $instancesByName[$fieldName] ?? null;
            $storage = $storagesByName[$fieldName] ?? null;

            $descriptors[] = $this->buildDescriptor(
                $fieldName,
                $propertySchema,
                $instance,
                $storage,
                isset($requiredFields[$fieldName]),
            );
        }

        $tieBreakerRanks = self::buildTieBreakerRanks($bundleSchema);

        usort(
            $descriptors,
            static fn(FormFieldDescriptor $a, FormFieldDescriptor $b): int => ($a->weight <=> $b->weight)
                ?: (($tieBreakerRanks[$a->name] ?? PHP_INT_MAX) <=> ($tieBreakerRanks[$b->name] ?? PHP_INT_MAX))
                ?: strcmp($a->name, $b->name),
        );

        return $descriptors;
    }

    /**
     * Builds a deterministic priority map for breaking ties between fields with equal weight:
     * 1. Fields referenced by `x-phrame-label-template` in template order.
     * 2. Canonical editorial lead fields (`title`/`name`/`label` → `slug` → `summary`/`excerpt`/`description` → `body`/`content`).
     * 3. Remaining fields fall back to alphabetical ordering by machine name.
     *
     * @param array<string, mixed> $bundleSchema
     *
     * @return array<string, int>
     */
    private static function buildTieBreakerRanks(array $bundleSchema): array
    {
        $ranks = [];
        $nextRank = 0;

        $labelTemplate = $bundleSchema['x-phrame-label-template'] ?? null;
        if (is_string($labelTemplate) && preg_match_all(self::LABEL_TEMPLATE_TOKEN_REGEX, $labelTemplate, $matches) > 0) {
            foreach ($matches[1] as $fieldName) {
                $ranks[$fieldName] ??= $nextRank++;
            }
        }

        foreach (self::EDITORIAL_LEAD_FIELDS as $fieldName) {
            $ranks[$fieldName] ??= $nextRank++;
        }

        return $ranks;
    }

    /**
     * Safely coerce submitted HTML form data (typically PSR-7 parsed body / $_POST strings)
     * into typed JSON-Schema-compliant field values.
     *
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function coerceSubmission(
        array $descriptors,
        array $submitted,
        bool $includeNullForEmptyOptional = false,
    ): array {
        return $this->doCoerceSubmission(
            descriptors: $descriptors,
            submitted: $submitted,
            includeNullForEmptyOptional: $includeNullForEmptyOptional,
            rejectEmptyRequired: false,
        );
    }

    /**
     * Coerce a full-form HTML update submission into a typed patch payload,
     * setting cleared optional fields to null and rejecting cleared/empty
     * required non-boolean fields.
     *
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function coerceFullUpdateSubmission(
        array $descriptors,
        array $submitted,
    ): array {
        return $this->doCoerceSubmission(
            descriptors: $descriptors,
            submitted: $submitted,
            includeNullForEmptyOptional: true,
            rejectEmptyRequired: true,
        );
    }

    /**
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function doCoerceSubmission(
        array $descriptors,
        array $submitted,
        bool $includeNullForEmptyOptional,
        bool $rejectEmptyRequired,
    ): array {
        $payload = [];
        $errors = [];

        foreach ($descriptors as $descriptor) {
            $name = $descriptor->name;
            $hasInput = array_key_exists($name, $submitted);
            $rawValue = $hasInput ? $submitted[$name] : null;
            $widget = $this->resolveWidget(FieldWidgetContext::fromDescriptor($descriptor));

            if ($descriptor->multiple) {
                $errorCountBefore = count($errors);
                $coercedList = $this->coerceMultiple($descriptor, $hasInput, $rawValue, $widget, $errors);

                if ($coercedList === null) {
                    self::handleEmptyField(
                        descriptor: $descriptor,
                        includeNullForEmptyOptional: $includeNullForEmptyOptional,
                        rejectEmptyRequired: $rejectEmptyRequired && count($errors) === $errorCountBefore,
                        payload: $payload,
                        errors: $errors,
                    );

                    continue;
                }

                $payload[$name] = $coercedList;
                continue;
            }

            if ($widget !== null) {
                $result = $widget->coerce($rawValue, $descriptor, '/' . $name);

                if (!$result->isValid()) {
                    foreach ($result->errors as $error) {
                        $errors[] = $error;
                    }

                    continue;
                }

                if ($result->isEmpty()) {
                    self::handleEmptyField(
                        descriptor: $descriptor,
                        includeNullForEmptyOptional: $includeNullForEmptyOptional,
                        rejectEmptyRequired: $rejectEmptyRequired,
                        payload: $payload,
                        errors: $errors,
                    );

                    continue;
                }

                $payload[$name] = $result->value;
                continue;
            }

            if (self::isBooleanField($descriptor)) {
                if (!$hasInput || $rawValue === null) {
                    $payload[$name] = false;
                    continue;
                }

                $coercedBool = $this->coerceBoolean($descriptor, $rawValue, '/' . $name, $errors);
                if ($coercedBool !== null) {
                    $payload[$name] = $coercedBool;
                }

                continue;
            }

            if ($descriptor->fieldType === 'color') {
                if (!$hasInput) {
                    self::handleEmptyField(
                        descriptor: $descriptor,
                        includeNullForEmptyOptional: $includeNullForEmptyOptional,
                        rejectEmptyRequired: $rejectEmptyRequired,
                        payload: $payload,
                        errors: $errors,
                    );

                    continue;
                }

                $errorCountBefore = count($errors);
                $coercedColor = $this->coerceColorSubmission($descriptor, $rawValue, '/' . $name, $errors);
                if ($coercedColor === null) {
                    if (count($errors) === $errorCountBefore) {
                        self::handleEmptyField(
                            descriptor: $descriptor,
                            includeNullForEmptyOptional: $includeNullForEmptyOptional,
                            rejectEmptyRequired: $rejectEmptyRequired,
                            payload: $payload,
                            errors: $errors,
                        );
                    }

                    continue;
                }

                $payload[$name] = $coercedColor;
                continue;
            }

            if (!$hasInput || $this->isEmptyScalarInput($descriptor->fieldType, $rawValue)) {
                self::handleEmptyField(
                    descriptor: $descriptor,
                    includeNullForEmptyOptional: $includeNullForEmptyOptional,
                    rejectEmptyRequired: $rejectEmptyRequired,
                    payload: $payload,
                    errors: $errors,
                );

                continue;
            }

            $coerced = $this->coerceSingleValue($descriptor, $rawValue, '/' . $name, $errors);
            if ($coerced !== null) {
                $payload[$name] = $coerced;
            }
        }

        if ($errors !== []) {
            throw ValidationException::fromResult(ValidationResult::invalid($errors));
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<ValidationError> $errors
     */
    private static function handleEmptyField(
        FormFieldDescriptor $descriptor,
        bool $includeNullForEmptyOptional,
        bool $rejectEmptyRequired,
        array &$payload,
        array &$errors,
    ): void {
        if ($descriptor->required) {
            if ($rejectEmptyRequired) {
                $errors[] = new ValidationError(
                    path: '/' . $descriptor->name,
                    message: sprintf('Field "%s" is required.', $descriptor->name),
                    keyword: 'required',
                );
            }

            return;
        }

        if ($includeNullForEmptyOptional) {
            $payload[$descriptor->name] = null;
        }
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function buildDescriptor(
        string $fieldName,
        array $propertySchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
        bool $requiredInSchema,
    ): FormFieldDescriptor {
        [$multiple, $cardinality, $itemSchema] = $this->resolveCardinalityAndItemSchema($propertySchema, $storage);

        $fieldType = $storage !== null
            ? $storage->type
            : $this->inferFieldType($itemSchema);

        $schemaType = $this->resolveFallbackSchemaType($itemSchema);
        $label = $this->resolveLabel($fieldName, $propertySchema, $instance);
        $description = $this->resolveDescription($propertySchema, $instance);
        $required = $requiredInSchema || ($instance !== null && $instance->required);
        $pattern = $this->resolvePattern($itemSchema, $instance, $storage);
        $min = $this->resolveNumericBound('minimum', $itemSchema, $instance, $storage);
        $max = $this->resolveNumericBound('maximum', $itemSchema, $instance, $storage);
        $minLength = $this->resolveLengthBound('minLength', $itemSchema, $instance, $storage);
        $maxLength = $this->resolveLengthBound('maxLength', $itemSchema, $instance, $storage);
        $enumOptions = $this->resolveEnumOptions($itemSchema, $instance, $storage);
        $targetEntityType = $this->resolveTargetEntityType($itemSchema, $instance, $storage);
        $targetBundles = $this->resolveTargetBundles($itemSchema, $instance, $storage);
        $textFormat = $this->resolveTextFormat($fieldType, $itemSchema, $instance, $storage);
        $weight = $this->resolveWeight($propertySchema, $instance);
        $defaultValue = $instance !== null && $instance->defaultValue !== null
            ? $instance->defaultValue
            : ($propertySchema['default'] ?? null);

        $widget = $this->resolveWidget(new FieldWidgetContext(
            fieldName: $fieldName,
            fieldType: $fieldType,
            multiple: $multiple,
            cardinality: $cardinality,
            schemaType: $schemaType,
            targetEntityType: $targetEntityType,
            targetBundles: $targetBundles,
            enumOptions: $enumOptions,
            pattern: $pattern,
            required: $required,
        ));

        $inputType = ($widget !== null && $storage !== null && $instance !== null)
            ? $widget->inputType($storage, $instance)
            : $this->mapInputType($fieldType, $schemaType);

        return new FormFieldDescriptor(
            name: $fieldName,
            label: $label,
            fieldType: $fieldType,
            inputType: $inputType,
            required: $required,
            multiple: $multiple,
            cardinality: $cardinality,
            description: $description,
            pattern: $pattern,
            min: $min,
            max: $max,
            enumOptions: $enumOptions,
            defaultValue: $defaultValue,
            widgetTemplate: $widget?->template(),
            schemaType: $schemaType,
            targetEntityType: $targetEntityType,
            targetBundles: $targetBundles,
            textFormat: $textFormat,
            minLength: $minLength,
            maxLength: $maxLength,
            weight: $weight,
        );
    }

    /**
     * @param array<string, mixed> $propertySchema
     *
     * @return array{0: bool, 1: int, 2: array<string, mixed>}
     */
    private function resolveCardinalityAndItemSchema(
        array $propertySchema,
        ?FieldStorageDefinition $storage,
    ): array {
        $isSchemaArrayWrapper = ($propertySchema['type'] ?? null) === 'array'
            && isset($propertySchema['items'])
            && is_array($propertySchema['items']);

        if ($storage !== null) {
            if ($storage->isMultiple()) {
                /** @var array<string, mixed> $itemSchema */
                $itemSchema = $isSchemaArrayWrapper ? $propertySchema['items'] : $propertySchema;

                return [true, $storage->cardinality, $itemSchema];
            }

            return [false, 1, $propertySchema];
        }

        if ($isSchemaArrayWrapper) {
            $maxItems = $propertySchema['maxItems'] ?? null;
            $cardinality = is_int($maxItems) && $maxItems > 1
                ? $maxItems
                : FieldStorageDefinition::UNLIMITED_CARDINALITY;

            /** @var array<string, mixed> $itemSchema */
            $itemSchema = $propertySchema['items'];

            return [true, $cardinality, $itemSchema];
        }

        return [false, 1, $propertySchema];
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function inferFieldType(array $itemSchema): string
    {
        $schemaType = $itemSchema['type'] ?? null;

        if ($schemaType === 'integer') {
            return 'integer';
        }

        if ($schemaType === 'number') {
            return 'float';
        }

        if ($schemaType === 'boolean') {
            return 'boolean';
        }

        if ($schemaType === 'object' || $schemaType === 'array' || is_array($schemaType)) {
            return 'json';
        }

        if ($schemaType === 'string') {
            if (isset($itemSchema['x-target-entity-type'])) {
                return 'entity_reference';
            }

            $format = $itemSchema['format'] ?? null;
            if ($format === 'date-time') {
                return 'datetime';
            }

            if ($format === 'uri') {
                return 'url';
            }

            if ($format === 'email') {
                return 'email';
            }

            if (($itemSchema['pattern'] ?? null) === SlugFieldType::JSON_SCHEMA_PATTERN) {
                return 'slug';
            }

            if (($itemSchema['pattern'] ?? null) === ColorFieldType::JSON_SCHEMA_PATTERN) {
                return 'color';
            }

            $xTextFormat = $itemSchema['x-phrame-text-format'] ?? null;
            if (
                (is_string($format) && in_array($format, TextFieldType::ALLOWED_FORMATS, true))
                || (is_string($xTextFormat) && in_array($xTextFormat, TextFieldType::ALLOWED_FORMATS, true))
                || ($itemSchema['contentMediaType'] ?? null) === 'text/markdown'
            ) {
                return 'text';
            }

            $maxLength = $itemSchema['maxLength'] ?? null;
            if (
                !array_key_exists('maxLength', $itemSchema)
                && !array_key_exists('enum', $itemSchema)
                && !array_key_exists('pattern', $itemSchema)
            ) {
                return 'text';
            }

            if (is_int($maxLength) && $maxLength > 255 && !array_key_exists('enum', $itemSchema) && !array_key_exists('pattern', $itemSchema)) {
                return 'text';
            }
        }

        return 'string';
    }

    private function mapInputType(string $fieldType, ?string $schemaType = null): string
    {
        return match ($fieldType) {
            'string', 'slug', 'entity_reference' => 'text',
            'text' => 'textarea',
            'integer', 'float' => 'number',
            'boolean' => 'checkbox',
            'datetime' => 'datetime-local',
            'json' => 'json',
            'url' => 'url',
            'email' => 'email',
            'color' => 'color',
            default => match ($schemaType) {
                'object', 'array' => 'json',
                'integer', 'number' => 'number',
                'boolean' => 'checkbox',
                default => 'text',
            },
        };
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function resolveFallbackSchemaType(array $itemSchema): ?string
    {
        $rawType = $itemSchema['type'] ?? null;

        if (is_string($rawType)) {
            return in_array($rawType, FormFieldDescriptor::SCHEMA_TYPES, true) ? $rawType : null;
        }

        if (!is_array($rawType)) {
            return null;
        }

        $types = [];
        foreach ($rawType as $candidate) {
            if (is_string($candidate) && in_array($candidate, FormFieldDescriptor::SCHEMA_TYPES, true)) {
                $types[] = $candidate;
            }
        }

        if (in_array('object', $types, true)) {
            return 'object';
        }

        if (in_array('array', $types, true)) {
            return 'array';
        }

        if (in_array('number', $types, true)) {
            return 'number';
        }

        if (in_array('integer', $types, true)) {
            return 'integer';
        }

        if (in_array('boolean', $types, true)) {
            return 'boolean';
        }

        if (in_array('string', $types, true)) {
            return 'string';
        }

        return null;
    }

    private function resolveWidget(FieldWidgetContext $context): ?FieldFormWidgetInterface
    {
        return FieldWidgetResolver::resolve($this->widgets, $context);
    }

    private static function isBooleanField(FormFieldDescriptor $descriptor): bool
    {
        if ($descriptor->fieldType === 'boolean') {
            return true;
        }

        if (in_array($descriptor->fieldType, self::BUILTIN_FIELD_TYPES, true)) {
            return false;
        }

        return $descriptor->schemaType === 'boolean'
            || ($descriptor->schemaType === null && $descriptor->inputType === 'checkbox');
    }

    private static function isJsonLikeField(FormFieldDescriptor $descriptor): bool
    {
        if ($descriptor->fieldType === 'json') {
            return true;
        }

        return $descriptor->inputType === 'json'
            || $descriptor->schemaType === 'object'
            || $descriptor->schemaType === 'array';
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function resolveLabel(
        string $fieldName,
        array $propertySchema,
        ?FieldInstanceDefinition $instance,
    ): string {
        if ($instance !== null && trim($instance->label) !== '') {
            return $instance->label;
        }

        $title = $propertySchema['title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            return $title;
        }

        return ucwords(str_replace('_', ' ', $fieldName));
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function resolveDescription(
        array $propertySchema,
        ?FieldInstanceDefinition $instance,
    ): string {
        if ($instance !== null && $instance->description !== '') {
            return $instance->description;
        }

        $description = $propertySchema['description'] ?? null;

        return is_string($description) ? $description : '';
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function resolvePattern(
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): ?string {
        $pattern = $itemSchema['pattern']
            ?? $instance?->constraints['pattern']
            ?? $storage?->settings['pattern']
            ?? null;

        return is_string($pattern) && $pattern !== '' ? $pattern : null;
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function resolveNumericBound(
        string $key,
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): int|float|null {
        $bound = $itemSchema[$key]
            ?? $instance?->constraints[$key]
            ?? $storage?->settings[$key]
            ?? null;

        return (is_int($bound) || is_float($bound)) ? $bound : null;
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function resolveLengthBound(
        string $key,
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): ?int {
        $bound = $itemSchema[$key]
            ?? $instance?->constraints[$key]
            ?? $storage?->settings[$key]
            ?? null;

        return is_int($bound) && $bound >= 0 ? $bound : null;
    }

    /**
     * @param array<string, mixed> $itemSchema
     *
     * @return list<string>
     */
    private function resolveEnumOptions(
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): array {
        $rawEnum = $itemSchema['enum']
            ?? $instance?->constraints['enum']
            ?? $storage?->settings['enum']
            ?? null;

        if (!is_array($rawEnum)) {
            return [];
        }

        $options = [];
        foreach ($rawEnum as $candidate) {
            if (is_string($candidate)) {
                $options[] = $candidate;
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function resolveTargetEntityType(
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): ?string {
        $raw = $itemSchema['x-target-entity-type']
            ?? $instance?->constraints['target_entity_type']
            ?? $storage?->settings['target_entity_type']
            ?? null;

        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param array<string, mixed> $itemSchema
     *
     * @return list<string>
     */
    private function resolveTargetBundles(
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): array {
        $raw = $itemSchema['x-target-bundles']
            ?? $instance?->constraints['target_bundles']
            ?? $storage?->settings['target_bundles']
            ?? null;

        if (!is_array($raw)) {
            return [];
        }

        $bundles = [];
        foreach ($raw as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }

            $trimmed = trim($candidate);
            if ($trimmed !== '' && !in_array($trimmed, $bundles, true)) {
                $bundles[] = $trimmed;
            }
        }

        return $bundles;
    }

    /**
     * @param array<string, mixed> $itemSchema
     */
    private function resolveTextFormat(
        string $fieldType,
        array $itemSchema,
        ?FieldInstanceDefinition $instance,
        ?FieldStorageDefinition $storage,
    ): ?string {
        if ($fieldType !== 'text') {
            return null;
        }

        $candidates = [
            $itemSchema['format'] ?? null,
            $itemSchema['x-phrame-text-format'] ?? null,
            $instance?->constraints['format'] ?? null,
            $storage?->settings['format'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array($candidate, TextFieldType::ALLOWED_FORMATS, true)) {
                return $candidate;
            }
        }

        if (($itemSchema['contentMediaType'] ?? null) === 'text/markdown') {
            return 'markdown';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $propertySchema
     */
    private function resolveWeight(
        array $propertySchema,
        ?FieldInstanceDefinition $instance,
    ): int {
        $schemaWeight = $propertySchema['x-phrame-weight'] ?? null;
        if (is_int($schemaWeight)) {
            return $schemaWeight;
        }

        return $instance !== null ? $instance->weight : 0;
    }

    /**
     * @param list<ValidationError> $errors
     *
     * @return list<mixed>|null
     */
    private function coerceMultiple(
        FormFieldDescriptor $descriptor,
        bool $hasInput,
        mixed $rawValue,
        ?FieldFormWidgetInterface $widget,
        array &$errors,
    ): ?array {
        if (!$hasInput || $rawValue === null) {
            return null;
        }

        if (is_array($rawValue)) {
            $rawItems = array_values($rawValue);
        } elseif (is_string($rawValue)) {
            if (trim($rawValue) === '') {
                return null;
            }

            if (self::isJsonLikeField($descriptor)) {
                $rawItems = [$rawValue];
            } else {
                $parts = preg_split('/\r\n|\r|\n/', $rawValue);
                $rawItems = is_array($parts) ? $parts : [$rawValue];
            }
        } else {
            $rawItems = [$rawValue];
        }

        $coercedItems = [];
        foreach ($rawItems as $index => $rawItem) {
            $itemPath = sprintf('/%s/%d', $descriptor->name, $index);

            if ($widget !== null) {
                $result = $widget->coerce($rawItem, $descriptor, $itemPath);
                if (!$result->isValid()) {
                    foreach ($result->errors as $error) {
                        $errors[] = $error;
                    }

                    continue;
                }

                if ($result->isEmpty()) {
                    continue;
                }

                $coercedItems[] = $result->value;
                continue;
            }

            if ($rawItem === null || (is_string($rawItem) && trim($rawItem) === '')) {
                continue;
            }

            $coercedItem = $this->coerceSingleValue($descriptor, $rawItem, $itemPath, $errors);
            if ($coercedItem !== null) {
                $coercedItems[] = $coercedItem;
            }
        }

        return $coercedItems === [] ? null : $coercedItems;
    }

    private function isEmptyScalarInput(string $fieldType, mixed $rawValue): bool
    {
        if ($rawValue === null) {
            return true;
        }

        if (!is_string($rawValue)) {
            return false;
        }

        if ($fieldType === 'string' || $fieldType === 'text') {
            return $rawValue === '';
        }

        return trim($rawValue) === '';
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceSingleValue(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): mixed {
        return match ($descriptor->fieldType) {
            'integer' => $this->coerceInteger($descriptor, $rawValue, $path, $errors),
            'float' => $this->coerceFloat($descriptor, $rawValue, $path, $errors),
            'boolean' => $this->coerceBoolean($descriptor, $rawValue, $path, $errors),
            'datetime' => $this->coerceDateTime($descriptor, $rawValue, $path, $errors),
            'json' => $this->coerceJson($descriptor, $rawValue, $path, $errors),
            'url' => $this->coerceUrl($descriptor, $rawValue, $path, $errors),
            'email' => $this->coerceEmail($descriptor, $rawValue, $path, $errors),
            'color' => $this->coerceColor($descriptor, $rawValue, $path, $errors),
            'slug', 'entity_reference' => $this->coerceTrimmedString($descriptor, $rawValue, $path, $errors),
            'string', 'text' => $this->coerceString($descriptor, $rawValue, $path, $errors),
            default => $this->coerceFallbackValue($descriptor, $rawValue, $path, $errors),
        };
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceFallbackValue(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): mixed {
        if ($descriptor->schemaType === 'object' || $descriptor->schemaType === 'array') {
            return $this->coerceJson($descriptor, $rawValue, $path, $errors);
        }

        if ($descriptor->schemaType === 'integer') {
            return $this->coerceInteger($descriptor, $rawValue, $path, $errors);
        }

        if ($descriptor->schemaType === 'number') {
            return $this->coerceFloat($descriptor, $rawValue, $path, $errors);
        }

        if ($descriptor->schemaType === 'boolean') {
            return $this->coerceBoolean($descriptor, $rawValue, $path, $errors);
        }

        if ($descriptor->schemaType === null) {
            return match ($descriptor->inputType) {
                'json' => $this->coerceJson($descriptor, $rawValue, $path, $errors),
                'number' => $this->coerceFloat($descriptor, $rawValue, $path, $errors),
                'checkbox' => $this->coerceBoolean($descriptor, $rawValue, $path, $errors),
                default => $this->coerceString($descriptor, $rawValue, $path, $errors),
            };
        }

        return $this->coerceString($descriptor, $rawValue, $path, $errors);
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceInteger(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?int {
        if (is_int($rawValue)) {
            return $rawValue;
        }

        if (is_string($rawValue)) {
            $trimmed = trim($rawValue);
            if (preg_match(self::INTEGER_REGEX, $trimmed) === 1) {
                $parsed = filter_var($trimmed, FILTER_VALIDATE_INT);
                if ($parsed !== false) {
                    return $parsed;
                }
            }
        }

        $errors[] = new ValidationError(
            path: $path,
            message: sprintf('Field "%s" must be a valid integer.', $descriptor->name),
            keyword: 'type',
        );

        return null;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceFloat(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?float {
        if ((is_int($rawValue) || is_float($rawValue)) && is_finite((float) $rawValue)) {
            return (float) $rawValue;
        }

        if (is_string($rawValue)) {
            $trimmed = trim($rawValue);
            if (preg_match(self::FLOAT_REGEX, $trimmed) === 1) {
                $parsed = (float) $trimmed;
                if (is_finite($parsed)) {
                    return $parsed;
                }
            }
        }

        $errors[] = new ValidationError(
            path: $path,
            message: sprintf('Field "%s" must be a valid number.', $descriptor->name),
            keyword: 'type',
        );

        return null;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceBoolean(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?bool {
        $parsed = self::parseBooleanFlag($rawValue);
        if ($parsed !== null) {
            return $parsed;
        }

        $errors[] = new ValidationError(
            path: $path,
            message: sprintf('Field "%s" must be a valid boolean value.', $descriptor->name),
            keyword: 'type',
        );

        return null;
    }

    private static function parseBooleanFlag(mixed $rawValue): ?bool
    {
        if (is_bool($rawValue)) {
            return $rawValue;
        }

        if ($rawValue === 1) {
            return true;
        }

        if ($rawValue === 0) {
            return false;
        }

        if (is_string($rawValue)) {
            $normalized = strtolower(trim($rawValue));
            if (in_array($normalized, self::TRUTHY_STRINGS, true)) {
                return true;
            }

            if (in_array($normalized, self::FALSY_STRINGS, true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * Coerces a single-value color submission, supporting both direct hex strings and
     * the optional-color composite payload (`['enabled' => '0'|'1', 'value' => '#rrggbb']`)
     * so untouched or cleared optional color fields never silently default to `#000000`.
     *
     * @param list<ValidationError> $errors
     */
    private function coerceColorSubmission(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if ($rawValue === null) {
            return null;
        }

        if (is_array($rawValue)) {
            if (!array_key_exists('enabled', $rawValue) && !array_key_exists('value', $rawValue)) {
                $errors[] = new ValidationError(
                    path: $path,
                    message: sprintf('Field "%s" must be a valid 6-digit hex color (#rrggbb).', $descriptor->name),
                    keyword: 'type',
                );

                return null;
            }

            $enabledRaw = array_key_exists('enabled', $rawValue) && $rawValue['enabled'] !== null
                ? $rawValue['enabled']
                : false;
            $enabled = self::parseBooleanFlag($enabledRaw);

            if ($enabled === null) {
                $errors[] = new ValidationError(
                    path: $path,
                    message: sprintf('Field "%s" enabled flag must be a valid boolean value.', $descriptor->name),
                    keyword: 'type',
                );

                return null;
            }

            if (!$enabled) {
                return null;
            }

            $rawValue = $rawValue['value'] ?? null;
        }

        if ($this->isEmptyScalarInput('color', $rawValue)) {
            return null;
        }

        return $this->coerceColor($descriptor, $rawValue, $path, $errors);
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceUrl(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid URL.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        if (preg_match(self::CONTROL_CHAR_REGEX, $rawValue) !== 0) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must not contain control characters.', $descriptor->name),
                keyword: 'format',
            );

            return null;
        }

        $trimmed = trim($rawValue);

        if (
            preg_match(self::CONTROL_OR_WHITESPACE_REGEX, $trimmed) !== 0
            || filter_var($trimmed, FILTER_VALIDATE_URL) === false
        ) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid URL.', $descriptor->name),
                keyword: 'format',
            );

            return null;
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        if (!is_string($scheme) || in_array(strtolower($scheme), UrlFieldType::DANGEROUS_SCHEMES, true)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" uses an unsupported or unsafe URL scheme.', $descriptor->name),
                keyword: 'format',
            );

            return null;
        }

        return $trimmed;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceEmail(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid email address.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        if (preg_match(self::CONTROL_CHAR_REGEX, $rawValue) !== 0) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must not contain control characters.', $descriptor->name),
                keyword: 'format',
            );

            return null;
        }

        $trimmed = trim($rawValue);
        if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid email address.', $descriptor->name),
                keyword: 'format',
            );

            return null;
        }

        return $trimmed;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceColor(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid 6-digit hex color (#rrggbb).', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        if (preg_match(self::CONTROL_CHAR_REGEX, $rawValue) !== 0) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid 6-digit hex color (#rrggbb).', $descriptor->name),
                keyword: 'pattern',
            );

            return null;
        }

        $trimmed = trim($rawValue);
        if (preg_match(self::COLOR_HEX_REGEX, $trimmed) !== 1) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid 6-digit hex color (#rrggbb).', $descriptor->name),
                keyword: 'pattern',
            );

            return null;
        }

        return strtolower($trimmed);
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceDateTime(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a datetime string.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        $trimmed = trim($rawValue);

        if (preg_match(self::DATETIME_LOCAL_MINUTE_REGEX, $trimmed) === 1) {
            return str_replace('t', 'T', $trimmed) . ':00Z';
        }

        if (preg_match(self::DATETIME_LOCAL_SECOND_REGEX, $trimmed) === 1) {
            return str_replace('t', 'T', $trimmed) . 'Z';
        }

        return $trimmed;
    }

    /**
     * @param list<ValidationError> $errors
     *
     * @return array<array-key, mixed>|null
     */
    private function coerceJson(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?array {
        if (is_array($rawValue)) {
            return $rawValue;
        }

        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a valid JSON object or array.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        try {
            $decoded = json_decode(trim($rawValue), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" contains invalid JSON: %s.', $descriptor->name, $exception->getMessage()),
                keyword: 'type',
            );

            return null;
        }

        if (!is_array($decoded)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must decode to a JSON object or array.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        return $decoded;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceTrimmedString(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a string.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        return trim(self::normalizeLineEndings($rawValue));
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function coerceString(
        FormFieldDescriptor $descriptor,
        mixed $rawValue,
        string $path,
        array &$errors,
    ): ?string {
        if (!is_string($rawValue)) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Field "%s" must be a string.', $descriptor->name),
                keyword: 'type',
            );

            return null;
        }

        return self::normalizeLineEndings($rawValue);
    }

    private static function normalizeLineEndings(string $value): string
    {
        return str_replace(["\r\n", "\r"], "\n", $value);
    }
}
