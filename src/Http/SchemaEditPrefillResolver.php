<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\Http\RequestHelper;

/**
 * Internal collaborator for `SchemaAdminController` that builds default Schema Builder
 * form state and resolves `?edit_*` query parameters into prefilled form payloads.
 */
final readonly class SchemaEditPrefillResolver
{
    public function __construct(
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private SchemaGuidedConfigSerializer $guidedSerializer = new SchemaGuidedConfigSerializer(),
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function defaultFormValues(): array
    {
        $emptyGuided = SchemaGuidedConfigSerializer::emptyGuidedValues();

        return [
            'entity_type' => [
                'id' => '',
                'label' => '',
                'description' => '',
                'revisionable' => true,
                'translatable' => false,
            ],
            'bundle' => [
                'entity_type' => '',
                'id' => '',
                'label' => '',
                'description' => '',
                'default_state' => WorkflowState::Draft->value,
                'label_template' => '',
            ],
            'field_storage' => array_merge([
                'entity_type' => '',
                'name' => '',
                'type' => 'string',
                'cardinality' => '1',
                'settings_json' => '',
            ], $emptyGuided),
            'field_instance' => array_merge([
                'entity_type' => '',
                'bundle' => '',
                'field_name' => '',
                'label' => '',
                'description' => '',
                'weight' => '0',
                'required' => false,
                'api_visible' => true,
                'constraints_json' => '',
                'guided_field_type' => '',
            ], $emptyGuided),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultAddFieldValues(): array
    {
        return array_merge([
            'mode' => 'create',
            'name' => '',
            'existing_field_name' => '',
            'type' => 'string',
            'cardinality' => '1',
            'label' => '',
            'description' => '',
            'weight' => '0',
            'required' => false,
            'api_visible' => true,
            'settings_json' => '',
            'constraints_json' => '',
        ], SchemaGuidedConfigSerializer::emptyGuidedValues());
    }

    /**
     * Resolves `?edit_entity_type=...`, `?edit_bundle=...`, `?edit_field_storage=...`, or
     * `?edit_field_instance=...` query parameters into pre-populated form values.
     *
     * @param array<array-key, mixed> $query
     * @param array{
     *     entity_types: list<array{
     *         id: string,
     *         label: string,
     *         description: string,
     *         revisionable: bool,
     *         translatable: bool,
     *         bundles: list<array{
     *             id: string,
     *             label: string,
     *             description: string,
     *             default_state: string,
     *             label_template: ?string,
     *             fields: list<array{
     *                 name: string,
     *                 label: string,
     *                 description: string,
     *                 type: string,
     *                 weight: int,
     *                 required: bool,
     *                 cardinality: string,
     *                 api_visible: bool,
     *                 default_value: mixed,
     *                 constraints: array<string, mixed>,
     *                 has_config_metadata: bool,
     *             }>,
     *             reusable_storages: list<array{name: string, type: string, cardinality_label: string}>,
     *             schema_json: string,
     *         }>,
     *     }>,
     *     field_storages: list<array{
     *         entity_type: string,
     *         name: string,
     *         type: string,
     *         cardinality: int,
     *         cardinality_label: string,
     *         settings: array<string, mixed>,
     *     }>,
     *     bundle_names: list<string>,
     *     stats: array<string, int>,
     * } $model
     *
     * @return array{
     *     form_key: string,
     *     values: array<string, mixed>,
     *     meta: array{type: string, target: string, label: string},
     * }|null
     */
    public function resolve(array $query, array $model): ?array
    {
        $editEntityType = RequestHelper::stringParam($query, 'edit_entity_type');
        if ($editEntityType !== '') {
            foreach ($model['entity_types'] as $et) {
                if ($et['id'] === $editEntityType) {
                    return [
                        'form_key' => 'entity_type',
                        'values' => [
                            'id' => $et['id'],
                            'label' => $et['label'],
                            'description' => $et['description'],
                            'revisionable' => $et['revisionable'],
                            'translatable' => $et['translatable'],
                        ],
                        'meta' => [
                            'type' => 'entity_type',
                            'target' => $et['id'],
                            'label' => sprintf('Entity Type "%s" (%s)', $et['label'], $et['id']),
                        ],
                    ];
                }
            }
        }

        $editBundle = RequestHelper::stringParam($query, 'edit_bundle');
        if ($editBundle !== '' && str_contains($editBundle, '.')) {
            [$etId, $bundleId] = explode('.', $editBundle, 2);
            $bundle = SchemaModelLoader::findBundleInModel($model['entity_types'], $etId, $bundleId);
            if ($bundle !== null) {
                return [
                    'form_key' => 'bundle',
                    'values' => [
                        'entity_type' => $etId,
                        'id' => $bundle['id'],
                        'label' => $bundle['label'],
                        'description' => $bundle['description'],
                        'default_state' => $bundle['default_state'],
                        'label_template' => $bundle['label_template'] ?? '',
                    ],
                    'meta' => [
                        'type' => 'bundle',
                        'target' => $editBundle,
                        'label' => sprintf('Bundle "%s" (%s.%s)', $bundle['label'], $etId, $bundle['id']),
                    ],
                ];
            }
        }

        $editStorage = RequestHelper::stringParam($query, 'edit_field_storage');
        if ($editStorage !== '' && str_contains($editStorage, '.')) {
            [$etId, $fieldName] = explode('.', $editStorage, 2);
            foreach ($model['field_storages'] as $storage) {
                if ($storage['entity_type'] === $etId && $storage['name'] === $fieldName) {
                    $remainingSettings = $this->guidedSerializer->stripGuidedKeys(
                        $storage['type'],
                        $storage['settings'],
                        isStorage: true,
                    );
                    $settingsJson = $remainingSettings !== []
                        ? $this->diffViewBuilder->encodeCanonicalJson($remainingSettings)
                        : '';

                    return [
                        'form_key' => 'field_storage',
                        'values' => array_merge([
                            'entity_type' => $storage['entity_type'],
                            'name' => $storage['name'],
                            'type' => $storage['type'],
                            'cardinality' => (string) $storage['cardinality'],
                            'settings_json' => $settingsJson,
                        ], $this->guidedSerializer->extractGuidedFormValues($storage['settings'])),
                        'meta' => [
                            'type' => 'field_storage',
                            'target' => $editStorage,
                            'label' => sprintf('Field Storage "%s.%s"', $storage['entity_type'], $storage['name']),
                        ],
                    ];
                }
            }
        }

        $editInstance = RequestHelper::stringParam($query, 'edit_field_instance');
        if ($editInstance !== '') {
            $parts = explode('.', $editInstance, 3);
            if (count($parts) === 3) {
                [$etId, $bundleId, $fieldName] = $parts;
                $bundle = SchemaModelLoader::findBundleInModel($model['entity_types'], $etId, $bundleId);
                if ($bundle !== null) {
                    foreach ($bundle['fields'] as $field) {
                        if ($field['name'] === $fieldName) {
                            $remainingConstraints = $this->guidedSerializer->stripGuidedKeys(
                                $field['type'],
                                $field['constraints'],
                                isStorage: false,
                            );
                            $constraintsJson = $remainingConstraints !== []
                                ? $this->diffViewBuilder->encodeCanonicalJson($remainingConstraints)
                                : '';

                            return [
                                'form_key' => 'field_instance',
                                'values' => array_merge([
                                    'entity_type' => $etId,
                                    'bundle' => $bundleId,
                                    'field_name' => $field['name'],
                                    'label' => $field['label'],
                                    'description' => $field['description'],
                                    'weight' => (string) $field['weight'],
                                    'required' => $field['required'],
                                    'api_visible' => $field['api_visible'],
                                    'constraints_json' => $constraintsJson,
                                    'guided_field_type' => $field['type'],
                                ], $this->guidedSerializer->extractGuidedFormValues($field['constraints'])),
                                'meta' => [
                                    'type' => 'field_instance',
                                    'target' => $editInstance,
                                    'label' => sprintf('Field Instance "%s" (%s.%s.%s)', $field['label'], $etId, $bundleId, $field['name']),
                                ],
                            ];
                        }
                    }
                }
            }
        }

        return null;
    }
}
