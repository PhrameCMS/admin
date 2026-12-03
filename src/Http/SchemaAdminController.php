<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use JsonException;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\ActorInterface;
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
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class SchemaAdminController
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

    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'entity_type_created' => 'Entity type saved successfully.',
        'bundle_created' => 'Bundle saved successfully.',
        'field_storage_created' => 'Field storage saved successfully.',
        'field_instance_attached' => 'Field instance attached to bundle successfully.',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponder $responder,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private ?FieldTypeRegistryInterface $fieldTypeRegistry = null,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-index');
        $query = $request->getQueryParams();

        return $this->renderSchemaPage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query),
            enforceReadPermission: true,
        );
    }

    public function createEntityType(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-entity-type-create');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $id = self::stringParam($form, 'id');
        $label = self::stringParam($form, 'label');
        $description = self::stringParam($form, 'description');
        $hasRevisionable = array_key_exists('revisionable', $form);
        $revisionable = $hasRevisionable ? self::isTruthyFlag($form['revisionable']) : true;
        $hasTranslatable = array_key_exists('translatable', $form);
        $translatable = $hasTranslatable ? self::isTruthyFlag($form['translatable']) : false;

        $formValues = [
            'entity_type' => [
                'id' => $id,
                'label' => $label,
                'description' => $description,
                'revisionable' => $revisionable,
                'translatable' => $translatable,
            ],
        ];

        $input = [
            'id' => $id,
            'label' => $label,
        ];
        if ($description !== '') {
            $input['description'] = $description;
        }
        if ($hasRevisionable) {
            $input['revisionable'] = $revisionable;
        }
        if ($hasTranslatable) {
            $input['translatable'] = $translatable;
        }

        return $this->executeSchemaMutation(
            request: $request,
            context: $context,
            operation: 'entity_type.create',
            input: $input,
            dryRun: $dryRun,
            previewTitle: 'Dry-Run Preview — Save Entity Type',
            confirmAction: '/admin/schema/entity-types',
            confirmLabel: 'Apply Entity Type Live',
            confirmFields: [
                ['name' => 'id', 'value' => $id],
                ['name' => 'label', 'value' => $label],
                ['name' => 'description', 'value' => $description],
                ['name' => 'revisionable', 'value' => $revisionable ? '1' : '0'],
                ['name' => 'translatable', 'value' => $translatable ? '1' : '0'],
            ],
            successStatus: 'entity_type_created',
            formValues: $formValues,
        );
    }

    public function createBundle(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-bundle-create');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $id = self::stringParam($form, 'id');
        $label = self::stringParam($form, 'label');
        $description = self::stringParam($form, 'description');
        $defaultState = self::stringParam($form, 'default_state');
        $labelTemplate = self::stringParam($form, 'label_template');

        $formValues = [
            'bundle' => [
                'entity_type' => $entityType,
                'id' => $id,
                'label' => $label,
                'description' => $description,
                'default_state' => $defaultState !== '' ? $defaultState : WorkflowState::Draft->value,
                'label_template' => $labelTemplate,
            ],
        ];

        $input = [
            'entity_type' => $entityType,
            'id' => $id,
            'label' => $label,
        ];
        if ($description !== '') {
            $input['description'] = $description;
        }
        if ($defaultState !== '') {
            $input['default_state'] = $defaultState;
        }
        if ($labelTemplate !== '') {
            $input['label_template'] = $labelTemplate;
        }

        $confirmFields = [
            ['name' => 'entity_type', 'value' => $entityType],
            ['name' => 'id', 'value' => $id],
            ['name' => 'label', 'value' => $label],
            ['name' => 'description', 'value' => $description],
        ];
        if ($defaultState !== '') {
            $confirmFields[] = ['name' => 'default_state', 'value' => $defaultState];
        }
        if ($labelTemplate !== '') {
            $confirmFields[] = ['name' => 'label_template', 'value' => $labelTemplate];
        }

        return $this->executeSchemaMutation(
            request: $request,
            context: $context,
            operation: 'bundle.create',
            input: $input,
            dryRun: $dryRun,
            previewTitle: 'Dry-Run Preview — Save Bundle',
            confirmAction: '/admin/schema/bundles',
            confirmLabel: 'Apply Bundle Live',
            confirmFields: $confirmFields,
            successStatus: 'bundle_created',
            formValues: $formValues,
        );
    }

    public function createFieldStorage(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-field-storage-create');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $name = self::stringParam($form, 'name');
        $type = self::stringParam($form, 'type');
        $rawCardinality = self::stringParam($form, 'cardinality');
        $rawSettingsJson = self::stringParam($form, 'settings_json');

        $formValues = [
            'field_storage' => [
                'entity_type' => $entityType,
                'name' => $name,
                'type' => $type,
                'cardinality' => $rawCardinality !== '' ? $rawCardinality : '1',
                'settings_json' => $rawSettingsJson,
            ],
        ];

        $cardinality = 1;
        if ($rawCardinality !== '') {
            if (preg_match('/\A-?\d+\z/', $rawCardinality) !== 1) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: ['Cardinality must be an integer (1, greater than 1, or -1 for unlimited).'],
                    formValues: $formValues,
                    status: 422,
                );
            }
            $cardinality = (int) $rawCardinality;
        }

        $settings = null;
        if (array_key_exists('settings', $form) && is_array($form['settings'])) {
            $settings = self::normalizeStringKeyedArray($form['settings']);
        } elseif ($rawSettingsJson !== '') {
            $parsedSettings = self::decodeOptionalJsonObject($rawSettingsJson, 'Settings JSON');
            if (is_string($parsedSettings)) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$parsedSettings],
                    formValues: $formValues,
                    status: 422,
                );
            }
            $settings = $parsedSettings;
        }

        $input = [
            'entity_type' => $entityType,
            'name' => $name,
            'type' => $type,
            'cardinality' => $cardinality,
        ];
        if ($settings !== null) {
            $input['settings'] = $settings;
        }

        $confirmFields = [
            ['name' => 'entity_type', 'value' => $entityType],
            ['name' => 'name', 'value' => $name],
            ['name' => 'type', 'value' => $type],
            ['name' => 'cardinality', 'value' => (string) $cardinality],
        ];
        $confirmSettingsJson = $rawSettingsJson !== ''
            ? $rawSettingsJson
            : ($settings !== null ? $this->diffViewBuilder->encodeCanonicalJson($settings) : '');
        if ($confirmSettingsJson !== '') {
            $confirmFields[] = ['name' => 'settings_json', 'value' => $confirmSettingsJson];
        }

        return $this->executeSchemaMutation(
            request: $request,
            context: $context,
            operation: 'field_storage.create',
            input: $input,
            dryRun: $dryRun,
            previewTitle: 'Dry-Run Preview — Save Field Storage',
            confirmAction: '/admin/schema/field-storages',
            confirmLabel: 'Apply Field Storage Live',
            confirmFields: $confirmFields,
            successStatus: 'field_storage_created',
            formValues: $formValues,
        );
    }

    public function attachFieldInstance(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-field-instance-attach');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $bundle = self::stringParam($form, 'bundle');
        $fieldName = self::stringParam($form, 'field_name');
        $label = self::stringParam($form, 'label');
        $description = self::stringParam($form, 'description');
        $rawWeight = self::stringParam($form, 'weight');
        $hasRequired = array_key_exists('required', $form);
        $required = $hasRequired && self::isTruthyFlag($form['required']);
        $hasApiVisible = array_key_exists('api_visible', $form);
        $apiVisible = $hasApiVisible ? self::isTruthyFlag($form['api_visible']) : true;
        $rawConstraintsJson = self::stringParam($form, 'constraints_json');

        $formValues = [
            'field_instance' => [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'field_name' => $fieldName,
                'label' => $label,
                'description' => $description,
                'weight' => $rawWeight !== '' ? $rawWeight : '0',
                'required' => $required,
                'api_visible' => $apiVisible,
                'constraints_json' => $rawConstraintsJson,
            ],
        ];

        $weight = null;
        if ($rawWeight !== '') {
            $parsedWeight = filter_var($rawWeight, FILTER_VALIDATE_INT);
            if ($parsedWeight === false) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: ['Weight must be an integer (e.g. -10, 0, or 10).'],
                    formValues: $formValues,
                    status: 422,
                );
            }
            $weight = $parsedWeight;
        }

        $constraints = null;
        if (array_key_exists('constraints', $form) && is_array($form['constraints'])) {
            $constraints = self::normalizeStringKeyedArray($form['constraints']);
        } elseif ($rawConstraintsJson !== '') {
            $parsedConstraints = self::decodeOptionalJsonObject($rawConstraintsJson, 'Constraints JSON');
            if (is_string($parsedConstraints)) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$parsedConstraints],
                    formValues: $formValues,
                    status: 422,
                );
            }
            $constraints = $parsedConstraints;
        }

        $input = [
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'field_name' => $fieldName,
            'label' => $label,
        ];
        if ($description !== '') {
            $input['description'] = $description;
        }
        if ($weight !== null) {
            $input['weight'] = $weight;
        }
        if ($hasRequired) {
            $input['required'] = $required;
        }
        if ($hasApiVisible) {
            $input['api_visible'] = $apiVisible;
        }
        if ($constraints !== null) {
            $input['constraints'] = $constraints;
        }

        $confirmFields = [
            ['name' => 'entity_type', 'value' => $entityType],
            ['name' => 'bundle', 'value' => $bundle],
            ['name' => 'field_name', 'value' => $fieldName],
            ['name' => 'label', 'value' => $label],
            ['name' => 'description', 'value' => $description],
            ['name' => 'required', 'value' => $required ? '1' : '0'],
            ['name' => 'api_visible', 'value' => $apiVisible ? '1' : '0'],
        ];
        if ($weight !== null) {
            $confirmFields[] = ['name' => 'weight', 'value' => (string) $weight];
        }
        $confirmConstraintsJson = $rawConstraintsJson !== ''
            ? $rawConstraintsJson
            : ($constraints !== null ? $this->diffViewBuilder->encodeCanonicalJson($constraints) : '');
        if ($confirmConstraintsJson !== '') {
            $confirmFields[] = ['name' => 'constraints_json', 'value' => $confirmConstraintsJson];
        }

        return $this->executeSchemaMutation(
            request: $request,
            context: $context,
            operation: 'field_instance.attach',
            input: $input,
            dryRun: $dryRun,
            previewTitle: 'Dry-Run Preview — Attach Field Instance',
            confirmAction: '/admin/schema/field-instances',
            confirmLabel: 'Attach Field Instance Live',
            confirmFields: $confirmFields,
            successStatus: 'field_instance_attached',
            formValues: $formValues,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param list<array{name: string, value: string}> $confirmFields
     * @param array<string, array<string, mixed>> $formValues
     */
    private function executeSchemaMutation(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $operation,
        array $input,
        bool $dryRun,
        string $previewTitle,
        string $confirmAction,
        string $confirmLabel,
        array $confirmFields,
        string $successStatus,
        array $formValues,
    ): ResponseInterface {
        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: $operation,
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                formValues: $formValues,
                status: 422,
            );
        } catch (EntityException|ConfigException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                formValues: $formValues,
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);
            $changed = (bool) ($result->data['changed'] ?? true);
            $target = $result->target ?? $operation;

            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: $previewTitle,
                target: $target,
                before: $diff['before'],
                after: $diff['after'],
                changed: $changed,
                confirmAction: $confirmAction,
                confirmLabel: $confirmLabel,
                confirmFields: $confirmFields,
            );

            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                formValues: $formValues,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/schema?status=' . $successStatus);
    }

    /**
     * @param list<string> $formErrors
     * @param array<string, mixed>|null $dryRunPreview
     * @param array<string, array<string, mixed>> $formValues
     */
    private function renderSchemaPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        ?array $dryRunPreview = null,
        array $formValues = [],
        int $status = 200,
        bool $enforceReadPermission = false,
    ): ResponseInterface {
        $model = $this->loadSchemaModel($context, $enforceReadPermission);
        if ($model instanceof AuthorizationException) {
            return $this->renderForbidden($request, $model->getMessage());
        }

        $defaults = [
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
            'field_storage' => [
                'entity_type' => '',
                'name' => '',
                'type' => 'string',
                'cardinality' => '1',
                'settings_json' => '',
            ],
            'field_instance' => [
                'entity_type' => '',
                'bundle' => '',
                'field_name' => '',
                'label' => '',
                'description' => '',
                'weight' => '0',
                'required' => false,
                'api_visible' => true,
                'constraints_json' => '',
            ],
        ];

        $mergedForms = [];
        foreach ($defaults as $key => $defaultFields) {
            $mergedForms[$key] = array_merge($defaultFields, $formValues[$key] ?? []);
        }

        return $this->responder->renderPage(
            request: $request,
            template: 'schema/index.html.twig',
            pageTitle: 'Schema Builder',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'forms' => $mergedForms,
                'field_types' => $this->resolveFieldTypeOptions(),
                'workflow_states' => WorkflowState::values(),
                'entity_types' => $model['entity_types'],
                'field_storages' => $model['field_storages'],
                'bundle_names' => $model['bundle_names'],
                'stats' => $model['stats'],
            ],
            status: $status,
        );
    }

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
     *                 type: string,
     *                 weight: int,
     *                 required: bool,
     *                 cardinality: string,
     *                 api_visible: bool,
     *             }>,
     *             schema_json: string,
     *         }>,
     *     }>,
     *     field_storages: list<array{
     *         entity_type: string,
     *         name: string,
     *         type: string,
     *         cardinality: int,
     *         cardinality_label: string,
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
    private function loadSchemaModel(ExecutionContext $context, bool $enforceReadPermission): array|AuthorizationException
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
            $entityType = is_string($data['entityType'] ?? null) ? $data['entityType'] : '';
            $bundleId = is_string($data['id'] ?? null) ? $data['id'] : '';
            if ($entityType === '' || $bundleId === '') {
                continue;
            }

            $rawLabelTemplate = $data['labelTemplate'] ?? null;
            $labelTemplate = is_string($rawLabelTemplate) && trim($rawLabelTemplate) !== ''
                ? trim($rawLabelTemplate)
                : null;

            $bundleMetaMap[$entityType][$bundleId] = [
                'id' => $bundleId,
                'label' => is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : $bundleId,
                'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                'default_state' => is_string($data['defaultState'] ?? null) ? $data['defaultState'] : WorkflowState::Draft->value,
                'label_template' => $labelTemplate,
            ];
        }

        /** @var array<string, array{entity_type: string, name: string, type: string, cardinality: int, cardinality_label: string}> $storageMap */
        $storageMap = [];
        foreach ($configStorages as $data) {
            $entityType = is_string($data['entityType'] ?? null) ? $data['entityType'] : '';
            $name = is_string($data['name'] ?? null) ? $data['name'] : '';
            if ($entityType === '' || $name === '') {
                continue;
            }

            $cardinality = is_int($data['cardinality'] ?? null) ? $data['cardinality'] : 1;
            $storageMap[$entityType . '.' . $name] = [
                'entity_type' => $entityType,
                'name' => $name,
                'type' => is_string($data['type'] ?? null) ? $data['type'] : 'string',
                'cardinality' => $cardinality,
                'cardinality_label' => self::formatCardinality($cardinality),
            ];
        }

        /** @var array<string, array<string, array<string, array{label: string, required: bool, api_visible: bool, weight: int}>>> $instanceMetaMap */
        $instanceMetaMap = [];
        foreach ($configInstances as $data) {
            $entityType = is_string($data['entityType'] ?? null) ? $data['entityType'] : '';
            $bundleId = is_string($data['bundle'] ?? null) ? $data['bundle'] : '';
            $fieldName = is_string($data['fieldName'] ?? null) ? $data['fieldName'] : '';
            if ($entityType === '' || $bundleId === '' || $fieldName === '') {
                continue;
            }

            $instanceMetaMap[$entityType][$bundleId][$fieldName] = [
                'label' => is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : $fieldName,
                'required' => (bool) ($data['required'] ?? false),
                'api_visible' => is_bool($data['apiVisible'] ?? null) ? $data['apiVisible'] : true,
                'weight' => is_int($data['weight'] ?? null) ? $data['weight'] : 0,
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
                foreach ($properties as $fieldName => $propSchema) {
                    if (!is_string($fieldName) || !is_array($propSchema)) {
                        continue;
                    }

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
                        'type' => $fieldType,
                        'weight' => $weight,
                        'required' => $instMeta !== null ? $instMeta['required'] : isset($requiredLookup[$fieldName]),
                        'cardinality' => $cardinalityLabel,
                        'api_visible' => $instMeta !== null ? $instMeta['api_visible'] : true,
                    ];
                }

                usort(
                    $fields,
                    static fn(array $a, array $b): int => ($a['weight'] <=> $b['weight']) ?: strcmp($a['name'], $b['name']),
                );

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

        ksort($storageMap, SORT_STRING);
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
                $entries[] = self::normalizeStringKeyedArray($getResult->data['data']);
            }
        }

        return $entries;
    }

    /**
     * @return list<array{type: string, label: string}>
     */
    private function resolveFieldTypeOptions(): array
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

    private function renderForbidden(ServerRequestInterface $request, string $message): ResponseInterface
    {
        return $this->responder->error(
            request: $request,
            status: 403,
            title: 'Permission Denied',
            message: $message !== '' ? $message : 'You do not have permission to perform this action.',
        );
    }

    private function createExecutionContext(ServerRequestInterface $request, string $defaultCorrelationId): ExecutionContext
    {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        if (!$actorAttr instanceof ActorInterface) {
            throw new AdminException('Authenticated actor is required to access schema administration.');
        }

        $correlationAttr = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
        $correlationId = is_string($correlationAttr) && $correlationAttr !== ''
            ? $correlationAttr
            : $defaultCorrelationId;

        return new ExecutionContext(
            actor: $actorAttr,
            correlationId: $correlationId,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function extractFormData(ServerRequestInterface $request): array
    {
        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && $parsedBody !== []) {
            return $parsedBody;
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            $rawBody = (string) $request->getBody();
            if ($rawBody !== '') {
                $decoded = [];
                parse_str($rawBody, $decoded);

                return $decoded;
            }
        }

        return is_array($parsedBody) ? $parsedBody : [];
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function stringParam(array $form, string $key): string
    {
        $value = $form[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private static function isTruthyFlag(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    /**
     * @return array<string, mixed>|string Returns decoded associative array or error message string.
     */
    private static function decodeOptionalJsonObject(string $rawJson, string $fieldLabel): array|string
    {
        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return sprintf('%s must be valid JSON: %s', $fieldLabel, $exception->getMessage());
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return sprintf('%s must be a JSON object (e.g. {"maxLength": 255}).', $fieldLabel);
        }

        return self::normalizeStringKeyedArray($decoded);
    }

    /**
     * @return list<string>
     */
    private static function extractValidationMessages(ValidationException $exception): array
    {
        $messages = [];
        foreach ($exception->errors() as $error) {
            $messages[] = $error->path !== ''
                ? sprintf('%s: %s', $error->path, $error->message)
                : $error->message;
        }

        if ($messages === []) {
            $messages[] = $exception->getMessage();
        }

        return $messages;
    }

    /**
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null}
     */
    private static function extractObjectDiffArrays(mixed $rawDiff): array
    {
        if (!is_array($rawDiff)) {
            return ['before' => null, 'after' => null];
        }

        $before = is_array($rawDiff['before'] ?? null) ? self::normalizeStringKeyedArray($rawDiff['before']) : null;
        $after = is_array($rawDiff['after'] ?? null) ? self::normalizeStringKeyedArray($rawDiff['after']) : null;

        return [
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * @param array<array-key, mixed> $input
     *
     * @return array<string, mixed>
     */
    private static function normalizeStringKeyedArray(array $input): array
    {
        $normalized = [];
        foreach ($input as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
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

    /**
     * @param array<array-key, mixed> $query
     */
    private static function resolveStatusNotice(array $query): ?string
    {
        $status = $query['status'] ?? null;
        if (!is_string($status)) {
            return null;
        }

        return self::STATUS_NOTICES[$status] ?? null;
    }
}
