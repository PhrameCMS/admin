<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

/**
 * Serializes and extracts type-aware guided settings/constraints fields for the Schema Builder UI,
 * merging them cleanly with optional Advanced JSON payloads.
 */
final readonly class SchemaGuidedConfigSerializer
{
    /** @var list<string> */
    public const array ALLOWED_TEXT_FORMATS = ['plain', 'markdown', 'html'];

    /**
     * Merges guided storage settings with optional Advanced JSON settings for a given field type.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>|null $advancedJson
     *
     * @return array<string, mixed>|null|string Merged settings array, null when empty, or error string.
     */
    public function buildStorageSettings(string $fieldType, array $form, ?array $advancedJson): array|string|null
    {
        $merged = $advancedJson ?? [];

        if ($fieldType === 'text') {
            $format = AdminRequestHelper::stringParam($form, 'guided_text_format');
            if ($format !== '') {
                if (!in_array($format, self::ALLOWED_TEXT_FORMATS, true)) {
                    return sprintf(
                        'Text format must be one of: %s.',
                        implode(', ', self::ALLOWED_TEXT_FORMATS),
                    );
                }
                $merged['format'] = $format;
            }
        } elseif ($fieldType === 'entity_reference') {
            $targetEntityType = AdminRequestHelper::stringParam($form, 'guided_target_entity_type');
            if ($targetEntityType !== '') {
                $merged['target_entity_type'] = $targetEntityType;
            }

            $targetBundles = self::parseBundleList($form['guided_target_bundles'] ?? null);
            if ($targetBundles !== []) {
                $merged['target_bundles'] = $targetBundles;
            }
        } elseif ($fieldType === 'string') {
            $stringError = $this->applyStringRules($form, $merged);
            if ($stringError !== null) {
                return $stringError;
            }
        } elseif ($fieldType === 'integer' || $fieldType === 'float') {
            $numericError = $this->applyNumericRules($fieldType, $form, $merged);
            if ($numericError !== null) {
                return $numericError;
            }
        }

        return $merged !== [] ? $merged : null;
    }

    /**
     * Merges guided field-instance constraints with optional Advanced JSON constraints for a given field type.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>|null $advancedJson
     *
     * @return array<string, mixed>|null|string Merged constraints array, null when empty, or error string.
     */
    public function buildInstanceConstraints(string $fieldType, array $form, ?array $advancedJson): array|string|null
    {
        $merged = $advancedJson ?? [];

        if ($fieldType === 'text') {
            $format = AdminRequestHelper::stringParam($form, 'guided_text_format');
            if ($format !== '') {
                if (!in_array($format, self::ALLOWED_TEXT_FORMATS, true)) {
                    return sprintf(
                        'Text format must be one of: %s.',
                        implode(', ', self::ALLOWED_TEXT_FORMATS),
                    );
                }
                $merged['format'] = $format;
            }
        } elseif ($fieldType === 'entity_reference') {
            $targetBundles = self::parseBundleList($form['guided_target_bundles'] ?? null);
            if ($targetBundles !== []) {
                $merged['target_bundles'] = $targetBundles;
            }
        } elseif ($fieldType === 'string') {
            $stringError = $this->applyStringRules($form, $merged);
            if ($stringError !== null) {
                return $stringError;
            }
        } elseif ($fieldType === 'integer' || $fieldType === 'float') {
            $numericError = $this->applyNumericRules($fieldType, $form, $merged);
            if ($numericError !== null) {
                return $numericError;
            }
        }

        return $merged !== [] ? $merged : null;
    }

    /**
     * Splits guided inputs for 1-step "+ Add Field" (storage creation + bundle attachment) into
     * storage settings (`format`, `target_entity_type`, `target_bundles`) and instance constraints
     * (`maxLength`, `enum`, `minimum`, `maximum`).
     *
     * @param array<array-key, mixed> $form
     * @param array<string, mixed>|null $advancedSettings
     * @param array<string, mixed>|null $advancedConstraints
     *
     * @return array{settings: array<string, mixed>|null, constraints: array<string, mixed>|null}|string
     */
    public function buildOneStepConfig(
        string $fieldType,
        array $form,
        ?array $advancedSettings,
        ?array $advancedConstraints,
    ): array|string {
        $settings = $advancedSettings ?? [];
        $constraints = $advancedConstraints ?? [];

        if ($fieldType === 'text') {
            $format = AdminRequestHelper::stringParam($form, 'guided_text_format');
            if ($format !== '') {
                if (!in_array($format, self::ALLOWED_TEXT_FORMATS, true)) {
                    return sprintf(
                        'Text format must be one of: %s.',
                        implode(', ', self::ALLOWED_TEXT_FORMATS),
                    );
                }
                $settings['format'] = $format;
            }
        } elseif ($fieldType === 'entity_reference') {
            $targetEntityType = AdminRequestHelper::stringParam($form, 'guided_target_entity_type');
            if ($targetEntityType !== '') {
                $settings['target_entity_type'] = $targetEntityType;
            }

            $targetBundles = self::parseBundleList($form['guided_target_bundles'] ?? null);
            if ($targetBundles !== []) {
                $settings['target_bundles'] = $targetBundles;
            }
        } elseif ($fieldType === 'string') {
            $stringError = $this->applyStringRules($form, $constraints);
            if ($stringError !== null) {
                return $stringError;
            }
        } elseif ($fieldType === 'integer' || $fieldType === 'float') {
            $numericError = $this->applyNumericRules($fieldType, $form, $constraints);
            if ($numericError !== null) {
                return $numericError;
            }
        }

        return [
            'settings' => $settings !== [] ? $settings : null,
            'constraints' => $constraints !== [] ? $constraints : null,
        ];
    }

    /**
     * Extracts guided form field values from an existing settings or constraints associative array.
     *
     * @param array<string, mixed> $config
     *
     * @return array{
     *     guided_text_format: string,
     *     guided_target_entity_type: string,
     *     guided_target_bundles: string,
     *     guided_max_length: string,
     *     guided_allowed_values: string,
     *     guided_min: string,
     *     guided_max: string,
     * }
     */
    public function extractGuidedFormValues(array $config): array
    {
        $textFormat = is_string($config['format'] ?? null) ? trim($config['format']) : '';
        $targetEntityType = is_string($config['target_entity_type'] ?? null) ? trim($config['target_entity_type']) : '';

        $targetBundles = '';
        if (is_array($config['target_bundles'] ?? null)) {
            $bundleItems = [];
            foreach ($config['target_bundles'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $bundleItems[] = trim($item);
                }
            }
            $targetBundles = implode(', ', $bundleItems);
        }

        $maxLength = is_int($config['maxLength'] ?? null) ? (string) $config['maxLength'] : '';

        $allowedValues = '';
        if (is_array($config['enum'] ?? null)) {
            $enumItems = [];
            foreach ($config['enum'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $enumItems[] = trim($item);
                }
            }
            $allowedValues = implode("\n", $enumItems);
        }

        $min = '';
        if (is_int($config['minimum'] ?? null) || is_float($config['minimum'] ?? null)) {
            $min = (string) $config['minimum'];
        }

        $max = '';
        if (is_int($config['maximum'] ?? null) || is_float($config['maximum'] ?? null)) {
            $max = (string) $config['maximum'];
        }

        return [
            'guided_text_format' => $textFormat,
            'guided_target_entity_type' => $targetEntityType,
            'guided_target_bundles' => $targetBundles,
            'guided_max_length' => $maxLength,
            'guided_allowed_values' => $allowedValues,
            'guided_min' => $min,
            'guided_max' => $max,
        ];
    }

    /**
     * Strips keys managed by the guided UI for the given field type so that Advanced JSON
     * prefill during edit only retains non-guided keys (allowing users to clear guided fields).
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function stripGuidedKeys(string $fieldType, array $config, bool $isStorage): array
    {
        $remaining = $config;

        if ($fieldType === 'text') {
            if (is_string($remaining['format'] ?? null) && in_array(trim($remaining['format']), self::ALLOWED_TEXT_FORMATS, true)) {
                unset($remaining['format']);
            }
        } elseif ($fieldType === 'entity_reference') {
            if ($isStorage) {
                unset($remaining['target_entity_type']);
            }
            unset($remaining['target_bundles']);
        } elseif ($fieldType === 'string') {
            unset($remaining['maxLength'], $remaining['enum']);
        } elseif ($fieldType === 'integer' || $fieldType === 'float') {
            unset($remaining['minimum'], $remaining['maximum']);
        }

        return $remaining;
    }

    /**
     * Collects raw guided form field strings from a submitted form to preserve user input on 422/preview.
     *
     * @param array<array-key, mixed> $form
     *
     * @return array{
     *     guided_text_format: string,
     *     guided_target_entity_type: string,
     *     guided_target_bundles: string,
     *     guided_max_length: string,
     *     guided_allowed_values: string,
     *     guided_min: string,
     *     guided_max: string,
     * }
     */
    public function collectSubmittedGuidedValues(array $form): array
    {
        $rawBundles = $form['guided_target_bundles'] ?? '';
        $bundlesString = is_array($rawBundles)
            ? implode(', ', self::parseBundleList($rawBundles))
            : (is_string($rawBundles) ? trim($rawBundles) : '');

        return [
            'guided_text_format' => AdminRequestHelper::stringParam($form, 'guided_text_format'),
            'guided_target_entity_type' => AdminRequestHelper::stringParam($form, 'guided_target_entity_type'),
            'guided_target_bundles' => $bundlesString,
            'guided_max_length' => AdminRequestHelper::stringParam($form, 'guided_max_length'),
            'guided_allowed_values' => is_string($form['guided_allowed_values'] ?? null)
                ? trim($form['guided_allowed_values'])
                : '',
            'guided_min' => AdminRequestHelper::stringParam($form, 'guided_min'),
            'guided_max' => AdminRequestHelper::stringParam($form, 'guided_max'),
        ];
    }

    /**
     * @return array{
     *     guided_text_format: string,
     *     guided_target_entity_type: string,
     *     guided_target_bundles: string,
     *     guided_max_length: string,
     *     guided_allowed_values: string,
     *     guided_min: string,
     *     guided_max: string,
     * }
     */
    public static function emptyGuidedValues(): array
    {
        return [
            'guided_text_format' => '',
            'guided_target_entity_type' => '',
            'guided_target_bundles' => '',
            'guided_max_length' => '',
            'guided_allowed_values' => '',
            'guided_min' => '',
            'guided_max' => '',
        ];
    }

    /**
     * @param array<array-key, mixed> $form
     * @param array<string, mixed> $target
     */
    private function applyStringRules(array $form, array &$target): ?string
    {
        $rawMaxLength = AdminRequestHelper::stringParam($form, 'guided_max_length');
        if ($rawMaxLength !== '') {
            if (preg_match('/\A\d+\z/', $rawMaxLength) !== 1) {
                return 'Max Length must be a non-negative integer.';
            }
            $target['maxLength'] = (int) $rawMaxLength;
        }

        $rawAllowed = $form['guided_allowed_values'] ?? null;
        if (is_string($rawAllowed) && trim($rawAllowed) !== '') {
            $lines = preg_split('/\R/', $rawAllowed);
            $enum = [];
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed !== '' && !in_array($trimmed, $enum, true)) {
                        $enum[] = $trimmed;
                    }
                }
            }
            if ($enum !== []) {
                $target['enum'] = $enum;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $form
     * @param array<string, mixed> $target
     */
    private function applyNumericRules(string $fieldType, array $form, array &$target): ?string
    {
        $rawMin = AdminRequestHelper::stringParam($form, 'guided_min');
        $rawMax = AdminRequestHelper::stringParam($form, 'guided_max');

        $min = null;
        $max = null;

        if ($rawMin !== '') {
            $parsedMin = self::parseNumericBound($rawMin, $fieldType, 'Minimum');
            if (is_string($parsedMin)) {
                return $parsedMin;
            }
            $min = $parsedMin;
            $target['minimum'] = $min;
        }

        if ($rawMax !== '') {
            $parsedMax = self::parseNumericBound($rawMax, $fieldType, 'Maximum');
            if (is_string($parsedMax)) {
                return $parsedMax;
            }
            $max = $parsedMax;
            $target['maximum'] = $max;
        }

        if ($min !== null && $max !== null && $min > $max) {
            return 'Minimum bound cannot exceed Maximum bound.';
        }

        return null;
    }

    private static function parseNumericBound(string $raw, string $fieldType, string $label): int|float|string
    {
        if ($fieldType === 'integer') {
            if (preg_match('/\A-?\d+\z/', $raw) !== 1) {
                return sprintf('%s bound for an integer field must be a whole number.', $label);
            }

            return (int) $raw;
        }

        if (!is_numeric($raw) || !is_finite((float) $raw)) {
            return sprintf('%s bound for a float field must be a valid number.', $label);
        }

        return preg_match('/\A-?\d+\z/', $raw) === 1 ? (int) $raw : (float) $raw;
    }

    /**
     * @return list<string>
     */
    private static function parseBundleList(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            foreach ($raw as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    $trimmed = trim($candidate);
                    if (!in_array($trimmed, $items, true)) {
                        $items[] = $trimmed;
                    }
                }
            }

            return $items;
        }

        if (is_string($raw) && trim($raw) !== '') {
            $parts = preg_split('/[\r\n,]+/', $raw);
            if (is_array($parts)) {
                foreach ($parts as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '' && !in_array($trimmed, $items, true)) {
                        $items[] = $trimmed;
                    }
                }
            }
        }

        return $items;
    }
}
