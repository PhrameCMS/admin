<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\Config\BundleConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\EntityTypeConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldInstanceConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldStorageConfigSchemaProvider;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;

/**
 * Internal collaborator for `SchemaAdminController` responsible for loading content-model
 * definitions and field metadata strictly via `OperationBus`.
 */
final readonly class SchemaModelLoader
{
    /** @var array<string, string> */
    private const array BUILTIN_FIELD_TYPES = [
        'string' => 'String (Single-line text)',
        'text' => 'Text (Multi-line / rich text)',
        'integer' => 'Integer',
        'float' => 'Float (Decimal number)',
        'boolean' => 'Boolean (True / False)',
        'datetime' => 'Date & Time (ISO 8601)',
        'json' => 'JSON (Structured data)',
        'slug' => 'Slug (URL-safe identifier)',
        'entity_reference' => 'Entity Reference',
        'url' => 'URL (Web address)',
        'email' => 'Email (Email address)',
        'color' => 'Color (6-digit hex #rrggbb)',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private ?FieldTypeRegistryInterface $fieldTypeRegistry = null,
    ) {}

    /**
     * Loads content-model definitions strictly through OperationBus (`entity.schema`, plus
     * optional `config.list` / `config.get` enrichment when the actor also holds `config.read`).
     *
     * @return AuthorizationException|array{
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
     *     stats: array{
     *         entity_type_count: int,
     *         bundle_count: int,
     *         field_storage_count: int,
     *         field_instance_count: int,
     *     },
     * }
     */
    public function loadSchemaModel(ExecutionContext $context, bool $enforceReadPermission): array|AuthorizationException
    {
        $rawSchemas = [];

        try {
            $schemaResult = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: $context,
            ));
            $rawSchemas = is_array($schemaResult->data['schemas'] ?? null) ? $schemaResult->data['schemas'] : [];
        } catch (AuthorizationException $exception) {
            if ($enforceReadPermission) {
                return $exception;
            }
        } catch (OperationNotFoundException) {
            $rawSchemas = [];
        }

        // Optional enrichment through OperationBus (config.list + config.get) so entity types
        // with zero bundles and unattached field storages are also displayed.
        $configEntityTypes = $this->loadConfigEntriesByPrefix($context, EntityTypeConfigSchemaProvider::PREFIX);
        $configBundles = $this->loadConfigEntriesByPrefix($context, BundleConfigSchemaProvider::PREFIX);
        $configStorages = $this->loadConfigEntriesByPrefix($context, FieldStorageConfigSchemaProvider::PREFIX);
        $configInstances = $this->loadConfigEntriesByPrefix($context, FieldInstanceConfigSchemaProvider::PREFIX);

        /** @var array<string, array{id: string, label: string, description: string, revisionable: bool, translatable: bool}> $entityTypeMap */
        $entityTypeMap = [];
        foreach ($configEntityTypes as $data) {
            $id = is_string($data['id'] ?? null) ? $data['id'] : '';
            if ($id === '') {
                continue;
            }

            $entityTypeMap[$id] = [
                'id' => $id,
                'label' => is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : $id,
                'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                'revisionable' => is_bool($data['revisionable'] ?? null) ? $data['revisionable'] : true,
                'translatable' => is_bool($data['translatable'] ?? null) ? $data['translatable'] : false,
            ];
        }

        /** @var array<string, array<string, array{id: string, label: string, description: string, default_state: string, label_template: ?string}>> $bundleMetaMap */
        $bundleMetaMap = [];
        foreach ($configBundles as $data) {
            $entityType = is_string($data['entity_type'] ?? null) ? $data['entity_type'] : '';
            $bundleId = is_string($data['id'] ?? null) ? $data['id'] : '';
            if ($entityType === '' || $bundleId === '') {
                continue;
            }

            $rawLabelTemplate = $data['label_template'] ?? null;
            $labelTemplate = is_string($rawLabelTemplate) && trim($rawLabelTemplate) !== ''
                ? trim($rawLabelTemplate)
                : null;

            $bundleMetaMap[$entityType][$bundleId] = [
                'id' => $bundleId,
                'label' => is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : $bundleId,
                'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                'default_state' => is_string($data['default_state'] ?? null) ? $data['default_state'] : WorkflowState::Draft->value,
                'label_template' => $labelTemplate,
            ];
        }

        /** @var array<string, array{entity_type: string, name: string, type: string, cardinality: int, cardinality_label: string, settings: array<string, mixed>}> $storageMap */
        $storageMap = [];
        foreach ($configStorages as $data) {
            $entityType = is_string($data['entity_type'] ?? null) ? $data['entity_type'] : '';
            $name = is_string($data['name'] ?? null) ? $data['name'] : '';
            if ($entityType === '' || $name === '') {
                continue;
            }

            $cardinality = is_int($data['cardinality'] ?? null) ? $data['cardinality'] : 1;
            $settings = is_array($data['settings'] ?? null)
                ? DiffViewBuilder::normalizeStringKeyedArray($data['settings'])
                : [];
            $storageMap[$entityType . '.' . $name] = [
                'entity_type' => $entityType,
                'name' => $name,
                'type' => is_string($data['type'] ?? null) ? $data['type'] : 'string',
                'cardinality' => $cardinality,
                'cardinality_label' => self::formatCardinality($cardinality),
                'settings' => $settings,
            ];
        }

        /** @var array<string, array<string, array<string, array{label: string, description: string, required: bool, api_visible: bool, weight: int, default_value: mixed, constraints: array<string, mixed>}>>> $instanceMetaMap */
        $instanceMetaMap = [];
        foreach ($configInstances as $data) {
            $entityType = is_string($data['entity_type'] ?? null) ? $data['entity_type'] : '';
            $bundleId = is_string($data['bundle'] ?? null) ? $data['bundle'] : '';
            $fieldName = is_string($data['field_name'] ?? null) ? $data['field_name'] : '';
            if ($entityType === '' || $bundleId === '' || $fieldName === '') {
                continue;
            }

            $constraints = is_array($data['constraints'] ?? null)
                ? DiffViewBuilder::normalizeStringKeyedArray($data['constraints'])
                : [];

            $instanceMetaMap[$entityType][$bundleId][$fieldName] = [
                'label' => is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : $fieldName,
                'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                'required' => (bool) ($data['required'] ?? false),
                'api_visible' => is_bool($data['api_visible'] ?? null) ? $data['api_visible'] : true,
                'weight' => is_int($data['weight'] ?? null) ? $data['weight'] : 0,
                'default_value' => $data['default_value'] ?? null,
                'constraints' => $constraints,
            ];
        }

        // Ensure entity types present in entity.schema are included even without config.read
        foreach ($rawSchemas as $entityType => $bundleMap) {
            if (!is_string($entityType) || !is_array($bundleMap)) {
                continue;
            }

            if (!isset($entityTypeMap[$entityType])) {
                $entityTypeMap[$entityType] = [
                    'id' => $entityType,
                    'label' => $entityType,
                    'description' => '',
                    'revisionable' => true,
                    'translatable' => false,
                ];
            }
        }

        ksort($entityTypeMap, SORT_STRING);
        ksort($storageMap, SORT_STRING);

        $entityTypes = [];
        $allBundleNames = [];
        $totalBundles = 0;
        $totalInstances = 0;

        foreach ($entityTypeMap as $entityTypeId => $entityTypeMeta) {
            $compiledBundlesForType = is_array($rawSchemas[$entityTypeId] ?? null) ? $rawSchemas[$entityTypeId] : [];
            $bundleIds = array_values(array_unique([
                ...array_keys($bundleMetaMap[$entityTypeId] ?? []),
                ...array_filter(array_keys($compiledBundlesForType), 'is_string'),
            ]));
            sort($bundleIds, SORT_STRING);

            $storagesForEntityType = [];
            foreach ($storageMap as $storageInfo) {
                if ($storageInfo['entity_type'] === $entityTypeId) {
                    $storagesForEntityType[] = $storageInfo;
                }
            }

            $bundles = [];
            foreach ($bundleIds as $bundleId) {
                $compiled = is_array($compiledBundlesForType[$bundleId] ?? null)
                    ? $compiledBundlesForType[$bundleId]
                    : [];
                $meta = $bundleMetaMap[$entityTypeId][$bundleId] ?? null;

                $bundleLabel = $meta !== null
                    ? $meta['label']
                    : (is_string($compiled['title'] ?? null) && $compiled['title'] !== '' ? $compiled['title'] : $bundleId);
                $bundleDesc = $meta !== null
                    ? $meta['description']
                    : (is_string($compiled['description'] ?? null) ? $compiled['description'] : '');
                $defaultState = $meta !== null ? $meta['default_state'] : WorkflowState::Draft->value;
                $compiledLabelTemplate = $compiled['x-phrame-label-template'] ?? null;
                $labelTemplate = $meta !== null
                    ? $meta['label_template']
                    : (is_string($compiledLabelTemplate) && trim($compiledLabelTemplate) !== ''
                        ? trim($compiledLabelTemplate)
                        : null);

                $properties = is_array($compiled['properties'] ?? null) ? $compiled['properties'] : [];
                $requiredFields = is_array($compiled['required'] ?? null) ? $compiled['required'] : [];
                $requiredLookup = [];
                foreach ($requiredFields as $reqField) {
                    if (is_string($reqField)) {
                        $requiredLookup[$reqField] = true;
                    }
                }

                $fields = [];
                $attachedFieldNames = [];
                foreach ($properties as $fieldName => $propSchema) {
                    if (!is_string($fieldName) || !is_array($propSchema)) {
                        continue;
                    }

                    $attachedFieldNames[$fieldName] = true;
                    $storageInfo = $storageMap[$entityTypeId . '.' . $fieldName] ?? null;
                    $instMeta = $instanceMetaMap[$entityTypeId][$bundleId][$fieldName] ?? null;

                    $fieldType = $storageInfo !== null
                        ? $storageInfo['type']
                        : self::inferSchemaType($propSchema);
                    $cardinalityLabel = $storageInfo !== null
                        ? $storageInfo['cardinality_label']
                        : (($propSchema['type'] ?? null) === 'array' ? 'Multiple' : 'Single (1)');

                    $weight = is_int($propSchema['x-phrame-weight'] ?? null)
                        ? $propSchema['x-phrame-weight']
                        : ($instMeta !== null ? $instMeta['weight'] : 0);

                    $fields[] = [
                        'name' => $fieldName,
                        'label' => $instMeta !== null
                            ? $instMeta['label']
                            : (is_string($propSchema['title'] ?? null) && $propSchema['title'] !== '' ? $propSchema['title'] : $fieldName),
                        'description' => $instMeta !== null
                            ? $instMeta['description']
                            : (is_string($propSchema['description'] ?? null) ? $propSchema['description'] : ''),
                        'type' => $fieldType,
                        'weight' => $weight,
                        'required' => $instMeta !== null ? $instMeta['required'] : isset($requiredLookup[$fieldName]),
                        'cardinality' => $cardinalityLabel,
                        'api_visible' => $instMeta !== null ? $instMeta['api_visible'] : true,
                        'default_value' => $instMeta !== null ? $instMeta['default_value'] : ($propSchema['default'] ?? null),
                        'constraints' => $instMeta !== null ? $instMeta['constraints'] : [],
                        'has_config_metadata' => $instMeta !== null && $storageInfo !== null,
                    ];
                }

                usort(
                    $fields,
                    static fn(array $a, array $b): int => ($a['weight'] <=> $b['weight']) ?: strcmp($a['name'], $b['name']),
                );

                $reusableStorages = [];
                foreach ($storagesForEntityType as $storageInfo) {
                    if (!isset($attachedFieldNames[$storageInfo['name']])) {
                        $reusableStorages[] = [
                            'name' => $storageInfo['name'],
                            'type' => $storageInfo['type'],
                            'cardinality_label' => $storageInfo['cardinality_label'],
                        ];
                    }
                }

                $totalInstances += count($fields);
                ++$totalBundles;
                $allBundleNames[] = $bundleId;

                $bundles[] = [
                    'id' => $bundleId,
                    'label' => $bundleLabel,
                    'description' => $bundleDesc,
                    'default_state' => $defaultState,
                    'label_template' => $labelTemplate,
                    'fields' => $fields,
                    'reusable_storages' => $reusableStorages,
                    'schema_json' => $this->diffViewBuilder->encodeCanonicalJson($compiled),
                ];
            }

            $entityTypes[] = [
                'id' => $entityTypeMeta['id'],
                'label' => $entityTypeMeta['label'],
                'description' => $entityTypeMeta['description'],
                'revisionable' => $entityTypeMeta['revisionable'],
                'translatable' => $entityTypeMeta['translatable'],
                'bundles' => $bundles,
            ];
        }

        $fieldStorages = array_values($storageMap);
        $uniqueBundleNames = array_values(array_unique($allBundleNames));
        sort($uniqueBundleNames, SORT_STRING);

        return [
            'entity_types' => $entityTypes,
            'field_storages' => $fieldStorages,
            'bundle_names' => $uniqueBundleNames,
            'stats' => [
                'entity_type_count' => count($entityTypes),
                'bundle_count' => $totalBundles,
                'field_storage_count' => count($fieldStorages),
                'field_instance_count' => $totalInstances,
            ],
        ];
    }

    /**
     * Loads the existing `defaultValue` of a field instance via OperationBus (`config.get`)
     * so editing label/weight/constraints through the Admin UI does not silently wipe it to `null`.
     *
     * @return array{forbidden: bool, default_value: mixed}
     */
    public function resolveExistingFieldInstanceDefaultValue(
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        string $fieldName,
    ): array {
        try {
            $getResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.get',
                input: [
                    'name' => sprintf(
                        '%s%s.%s.%s',
                        FieldInstanceConfigSchemaProvider::PREFIX,
                        $entityType,
                        $bundle,
                        $fieldName,
                    ),
                ],
                context: $context,
            ));
        } catch (AuthorizationException) {
            return [
                'forbidden' => $this->fieldInstanceExistsOrUnknownInSchema($context, $entityType, $bundle, $fieldName),
                'default_value' => null,
            ];
        } catch (ValidationException|OperationNotFoundException|ConfigException) {
            return ['forbidden' => false, 'default_value' => null];
        }

        $data = $getResult->data['data'] ?? null;
        if (!is_array($data)) {
            return ['forbidden' => false, 'default_value' => null];
        }

        return [
            'forbidden' => false,
            'default_value' => $data['default_value'] ?? null,
        ];
    }

    /**
     * Looks up the field type of a field storage via OperationBus (`config.get`) when not passed explicitly.
     */
    public function resolveStorageFieldType(ExecutionContext $context, string $entityType, string $fieldName): string
    {
        if ($entityType === '' || $fieldName === '') {
            return '';
        }

        try {
            $getResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => sprintf('%s%s.%s', FieldStorageConfigSchemaProvider::PREFIX, $entityType, $fieldName)],
                context: $context,
            ));
        } catch (AuthorizationException|ValidationException|OperationNotFoundException|ConfigException) {
            return '';
        }

        if (($getResult->data['exists'] ?? false) === true && is_array($getResult->data['data'] ?? null)) {
            $type = $getResult->data['data']['type'] ?? null;

            return is_string($type) ? $type : '';
        }

        return '';
    }

    /**
     * @return list<array{type: string, label: string}>
     */
    public function resolveFieldTypeOptions(): array
    {
        $options = [];
        foreach (self::BUILTIN_FIELD_TYPES as $type => $label) {
            $options[$type] = [
                'type' => $type,
                'label' => $label,
            ];
        }

        if ($this->fieldTypeRegistry !== null) {
            $customTypes = [];
            foreach ($this->fieldTypeRegistry->all() as $fieldType) {
                $typeName = $fieldType->type();
                if (!isset($options[$typeName])) {
                    $customTypes[] = $typeName;
                }
            }
            sort($customTypes, SORT_STRING);

            foreach ($customTypes as $typeName) {
                $options[$typeName] = [
                    'type' => $typeName,
                    'label' => ucwords(str_replace('_', ' ', $typeName)),
                ];
            }
        }

        return array_values($options);
    }

    /**
     * @param list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     revisionable: bool,
     *     translatable: bool,
     *     bundles: list<array{
     *         id: string,
     *         label: string,
     *         description: string,
     *         default_state: string,
     *         label_template: ?string,
     *         fields: list<array{
     *             name: string,
     *             label: string,
     *             description: string,
     *             type: string,
     *             weight: int,
     *             required: bool,
     *             cardinality: string,
     *             api_visible: bool,
     *             default_value: mixed,
     *             constraints: array<string, mixed>,
     *             has_config_metadata: bool,
     *         }>,
     *         reusable_storages: list<array{name: string, type: string, cardinality_label: string}>,
     *         schema_json: string,
     *     }>,
     * }> $entityTypes
     *
     * @return array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     default_state: string,
     *     label_template: ?string,
     *     fields: list<array{
     *         name: string,
     *         label: string,
     *         description: string,
     *         type: string,
     *         weight: int,
     *         required: bool,
     *         cardinality: string,
     *         api_visible: bool,
     *         default_value: mixed,
     *         constraints: array<string, mixed>,
     *         has_config_metadata: bool,
     *     }>,
     *     reusable_storages: list<array{name: string, type: string, cardinality_label: string}>,
     *     schema_json: string,
     * }|null
     */
    public static function findBundleInModel(array $entityTypes, string $entityTypeId, string $bundleId): ?array
    {
        foreach ($entityTypes as $et) {
            if ($et['id'] !== $entityTypeId) {
                continue;
            }

            foreach ($et['bundles'] as $bundle) {
                if ($bundle['id'] === $bundleId) {
                    return $bundle;
                }
            }
        }

        return null;
    }

    private function fieldInstanceExistsOrUnknownInSchema(
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        string $fieldName,
    ): bool {
        try {
            $schemaResult = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                ],
                context: $context,
            ));
        } catch (AuthorizationException) {
            return true;
        } catch (EntityException|ValidationException|OperationNotFoundException) {
            return false;
        }

        $schema = $schemaResult->data['schema'] ?? null;
        if (!is_array($schema) || !is_array($schema['properties'] ?? null)) {
            return false;
        }

        return array_key_exists($fieldName, $schema['properties']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadConfigEntriesByPrefix(ExecutionContext $context, string $prefix): array
    {
        try {
            $listResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.list',
                input: ['prefix' => $prefix],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException|ConfigException) {
            return [];
        }

        $names = is_array($listResult->data['names'] ?? null) ? $listResult->data['names'] : [];
        $entries = [];

        foreach ($names as $name) {
            if (!is_string($name)) {
                continue;
            }

            try {
                $getResult = $this->operationBus->execute(new OperationRequest(
                    operation: 'config.get',
                    input: ['name' => $name],
                    context: $context,
                ));
            } catch (AuthorizationException|OperationNotFoundException|ConfigException) {
                continue;
            }

            if (($getResult->data['exists'] ?? false) === true && is_array($getResult->data['data'] ?? null)) {
                $entries[] = DiffViewBuilder::normalizeStringKeyedArray($getResult->data['data']);
            }
        }

        return $entries;
    }

    private static function formatCardinality(int $cardinality): string
    {
        if ($cardinality === FieldStorageDefinition::UNLIMITED_CARDINALITY) {
            return 'Unlimited (-1)';
        }

        if ($cardinality === 1) {
            return 'Single (1)';
        }

        return sprintf('Up to %d', $cardinality);
    }

    /**
     * @param array<array-key, mixed> $propSchema
     */
    private static function inferSchemaType(array $propSchema): string
    {
        $type = $propSchema['type'] ?? null;
        if ($type === 'array' && is_array($propSchema['items'] ?? null)) {
            $itemType = $propSchema['items']['type'] ?? null;

            return is_string($itemType) ? $itemType . '[]' : 'array';
        }

        return is_string($type) ? $type : 'mixed';
    }
}
