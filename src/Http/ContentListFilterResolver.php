<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Form\EntityReferenceOptionResolver;
use PhrameCms\Admin\Form\EntityReferenceOptions;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Core\Operation\ExecutionContext;

/**
 * Resolves the primary keyword search field and scalar exact-match field filters
 * (enum, entity_reference, boolean) for a bundle's admin content list view.
 */
final readonly class ContentListFilterResolver
{
    private const string LABEL_TEMPLATE_TOKEN_PATTERN = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var list<string> */
    private const array PREFERRED_LABEL_FIELDS = ['title', 'name', 'label'];

    /**
     * @param array<string, mixed> $bundleSchema
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<array-key, mixed> $query
     */
    public function resolve(
        array $bundleSchema,
        array $descriptors,
        array $query,
        ExecutionContext $context,
        EntityReferenceOptionResolver $referenceOptionResolver,
        bool $resolveReferenceOptions = true,
    ): ContentListFilterState {
        $searchDescriptor = self::resolvePrimarySearchDescriptor($bundleSchema, $descriptors);

        $rawQ = $query['q'] ?? null;
        $searchQuery = ($searchDescriptor !== null && is_string($rawQ)) ? trim($rawQ) : '';

        /** @var array<string, mixed> $entityListFilters */
        $entityListFilters = [];
        if ($searchDescriptor !== null && $searchQuery !== '') {
            $entityListFilters[$searchDescriptor->name] = ['contains' => $searchQuery];
        }

        /** @var list<array{descriptor: FormFieldDescriptor, kind: 'enum'|'entity_reference'|'boolean'}> $filterable */
        $filterable = [];
        $referenceDescriptors = [];

        foreach ($descriptors as $descriptor) {
            if ($descriptor->multiple) {
                continue;
            }

            if ($searchDescriptor !== null && $descriptor->name === $searchDescriptor->name) {
                continue;
            }

            if ($descriptor->enumOptions !== []) {
                $filterable[] = ['descriptor' => $descriptor, 'kind' => 'enum'];
                continue;
            }

            if ($descriptor->fieldType === 'entity_reference') {
                $filterable[] = ['descriptor' => $descriptor, 'kind' => 'entity_reference'];
                $referenceDescriptors[] = $descriptor;
                continue;
            }

            if ($descriptor->fieldType === 'boolean') {
                $filterable[] = ['descriptor' => $descriptor, 'kind' => 'boolean'];
            }
        }

        $resolvedReferences = $resolveReferenceOptions && $referenceDescriptors !== []
            ? $referenceOptionResolver->resolveForDescriptors($referenceDescriptors, $context)
            : [];

        $rawFilterMap = is_array($query['filter'] ?? null) ? $query['filter'] : [];

        $fieldFilters = [];
        /** @var array<string, string> $activeQueryFilters */
        $activeQueryFilters = [];

        foreach ($filterable as $entry) {
            $descriptor = $entry['descriptor'];
            $kind = $entry['kind'];
            $fieldName = $descriptor->name;

            $rawSubmitted = $rawFilterMap[$fieldName] ?? null;
            $submitted = is_string($rawSubmitted) ? trim($rawSubmitted) : '';

            if ($kind === 'enum') {
                $value = ($submitted !== '' && in_array($submitted, $descriptor->enumOptions, true))
                    ? $submitted
                    : '';

                $options = array_map(
                    static fn(string $option): array => [
                        'value' => $option,
                        'label' => AdminPresenter::humanizeEnumValue($option),
                    ],
                    $descriptor->enumOptions,
                );

                if ($value !== '') {
                    $activeQueryFilters[$fieldName] = $value;
                    $entityListFilters[$fieldName] = $value;
                }

                $fieldFilters[] = [
                    'name' => $fieldName,
                    'label' => $descriptor->label,
                    'kind' => 'enum',
                    'mode' => EntityReferenceOptions::MODE_SELECT,
                    'value' => $value,
                    'options' => $options,
                    'help_text' => null,
                ];
                continue;
            }

            if ($kind === 'entity_reference') {
                $refOptions = $resolvedReferences[$fieldName] ?? EntityReferenceOptions::text();
                $options = $refOptions->options;
                $value = $submitted;

                if ($value !== '') {
                    $activeQueryFilters[$fieldName] = $value;
                    $entityListFilters[$fieldName] = $value;

                    if ($refOptions->mode === EntityReferenceOptions::MODE_SELECT && !self::hasOptionValue($options, $value)) {
                        $options[] = [
                            'value' => $value,
                            'label' => $value,
                        ];
                    }
                }

                $fieldFilters[] = [
                    'name' => $fieldName,
                    'label' => $descriptor->label,
                    'kind' => 'entity_reference',
                    'mode' => $refOptions->mode,
                    'value' => $value,
                    'options' => $options,
                    'help_text' => $refOptions->helpText,
                ];
                continue;
            }

            // boolean
            $normalizedBool = self::normalizeBooleanFilter($submitted);
            $value = $normalizedBool === null ? '' : ($normalizedBool ? '1' : '0');

            if ($normalizedBool !== null) {
                $activeQueryFilters[$fieldName] = $value;
                $entityListFilters[$fieldName] = $normalizedBool;
            }

            $fieldFilters[] = [
                'name' => $fieldName,
                'label' => $descriptor->label,
                'kind' => 'boolean',
                'mode' => EntityReferenceOptions::MODE_SELECT,
                'value' => $value,
                'options' => [
                    ['value' => '1', 'label' => 'Yes'],
                    ['value' => '0', 'label' => 'No'],
                ],
                'help_text' => null,
            ];
        }

        return new ContentListFilterState(
            searchFieldName: $searchDescriptor?->name,
            searchFieldLabel: $searchDescriptor?->label,
            searchQuery: $searchQuery,
            fieldFilters: $fieldFilters,
            activeQueryFilters: $activeQueryFilters,
            entityListFilters: $entityListFilters,
        );
    }

    /**
     * @param array<string, mixed> $bundleSchema
     * @param list<FormFieldDescriptor> $descriptors
     */
    private static function resolvePrimarySearchDescriptor(array $bundleSchema, array $descriptors): ?FormFieldDescriptor
    {
        /** @var array<string, FormFieldDescriptor> $scalarByName */
        $scalarByName = [];
        foreach ($descriptors as $descriptor) {
            if (!$descriptor->multiple) {
                $scalarByName[$descriptor->name] = $descriptor;
            }
        }

        $labelTemplate = $bundleSchema['x-phrame-label-template'] ?? null;
        if (is_string($labelTemplate) && trim($labelTemplate) !== '') {
            $matches = [];
            if (preg_match_all(self::LABEL_TEMPLATE_TOKEN_PATTERN, $labelTemplate, $matches) > 0) {
                foreach ($matches[1] as $token) {
                    if (isset($scalarByName[$token]) && self::isSearchableLabelField($scalarByName[$token])) {
                        return $scalarByName[$token];
                    }
                }
            }
        }

        foreach (self::PREFERRED_LABEL_FIELDS as $preferred) {
            if (
                isset($scalarByName[$preferred])
                && self::isSearchableLabelField($scalarByName[$preferred])
                && $scalarByName[$preferred]->enumOptions === []
            ) {
                return $scalarByName[$preferred];
            }
        }

        foreach ($descriptors as $descriptor) {
            if (!$descriptor->multiple && $descriptor->fieldType === 'string' && $descriptor->enumOptions === []) {
                return $descriptor;
            }
        }

        foreach ($descriptors as $descriptor) {
            if (!$descriptor->multiple && $descriptor->fieldType === 'text' && $descriptor->enumOptions === []) {
                return $descriptor;
            }
        }

        return null;
    }

    private static function isSearchableLabelField(FormFieldDescriptor $descriptor): bool
    {
        return !$descriptor->multiple && in_array($descriptor->fieldType, ['string', 'text'], true);
    }

    private static function normalizeBooleanFilter(string $submitted): ?bool
    {
        return match (strtolower($submitted)) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }

    /**
     * @param list<array{value: string, label: string}> $options
     */
    private static function hasOptionValue(array $options, string $value): bool
    {
        foreach ($options as $option) {
            if ($option['value'] === $value) {
                return true;
            }
        }

        return false;
    }
}
