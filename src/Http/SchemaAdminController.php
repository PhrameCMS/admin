<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use JsonException;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Schema\Config\BundleConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\EntityTypeConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldInstanceConfigSchemaProvider;
use PhrameCms\Entity\Schema\Config\FieldStorageConfigSchemaProvider;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Http\HttpRequestContext;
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
        'field_order_saved' => 'Bundle field order saved successfully.',
        'field_order_unchanged' => 'No field order changes detected.',
        'bundle_field_added' => 'Field added to bundle successfully.',
        'field_instance_detached' => 'Field instance detached from bundle successfully.',
        'field_storage_deleted' => 'Field storage deleted successfully.',
        'bundle_deleted' => 'Bundle deleted successfully.',
        'entity_type_deleted' => 'Entity type deleted successfully.',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private ?FieldTypeRegistryInterface $fieldTypeRegistry = null,
        private ?OperationRegistry $operationRegistry = null,
        private SchemaGuidedConfigSerializer $guidedSerializer = new SchemaGuidedConfigSerializer(),
        private ?PolicyEnforcerInterface $policyEnforcer = null,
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
            editQuery: $query,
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
            openAdvancedForms: true,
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
            openAdvancedForms: true,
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
        $guidedValues = $this->guidedSerializer->collectSubmittedGuidedValues($form);

        $formValues = [
            'field_storage' => array_merge([
                'entity_type' => $entityType,
                'name' => $name,
                'type' => $type,
                'cardinality' => $rawCardinality !== '' ? $rawCardinality : '1',
                'settings_json' => $rawSettingsJson,
            ], $guidedValues),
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
                    openAdvancedForms: true,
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
                    openAdvancedForms: true,
                );
            }
            $settings = $parsedSettings;
        }

        $mergedSettings = $this->guidedSerializer->buildStorageSettings($type, $form, $settings);
        if (is_string($mergedSettings)) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$mergedSettings],
                formValues: $formValues,
                status: 422,
                openAdvancedForms: true,
            );
        }

        $input = [
            'entity_type' => $entityType,
            'name' => $name,
            'type' => $type,
            'cardinality' => $cardinality,
        ];
        if ($mergedSettings !== null) {
            $input['settings'] = $mergedSettings;
        }

        $confirmFields = [
            ['name' => 'entity_type', 'value' => $entityType],
            ['name' => 'name', 'value' => $name],
            ['name' => 'type', 'value' => $type],
            ['name' => 'cardinality', 'value' => (string) $cardinality],
        ];
        $confirmSettingsJson = $mergedSettings !== null
            ? $this->diffViewBuilder->encodeCanonicalJson($mergedSettings)
            : $rawSettingsJson;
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
            openAdvancedForms: true,
        );
    }

    public function attachFieldInstance(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-field-instance-attach');
        if ($this->policyEnforcer !== null) {
            try {
                $this->policyEnforcer->assertAllowed(
                    actor: $context->actor,
                    operation: 'field_instance.attach',
                    requiredPermissions: ['schema.modify'],
                );
            } catch (AuthorizationException $exception) {
                return $this->renderForbidden($request, $exception->getMessage());
            }
        }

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
        $guidedFieldType = self::stringParam($form, 'guided_field_type');
        $guidedValues = $this->guidedSerializer->collectSubmittedGuidedValues($form);

        $formValues = [
            'field_instance' => array_merge([
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'field_name' => $fieldName,
                'label' => $label,
                'description' => $description,
                'weight' => $rawWeight !== '' ? $rawWeight : '0',
                'required' => $required,
                'api_visible' => $apiVisible,
                'constraints_json' => $rawConstraintsJson,
                'guided_field_type' => $guidedFieldType,
            ], $guidedValues),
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
                    openAdvancedForms: true,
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
                    openAdvancedForms: true,
                );
            }
            $constraints = $parsedConstraints;
        }

        $resolvedFieldType = $guidedFieldType !== ''
            ? $guidedFieldType
            : $this->resolveStorageFieldType($context, $entityType, $fieldName);
        if ($resolvedFieldType !== '') {
            $mergedConstraints = $this->guidedSerializer->buildInstanceConstraints($resolvedFieldType, $form, $constraints);
            if (is_string($mergedConstraints)) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$mergedConstraints],
                    formValues: $formValues,
                    status: 422,
                    openAdvancedForms: true,
                );
            }
            $constraints = $mergedConstraints;
        }

        $existingDefault = $this->resolveExistingFieldInstanceDefaultValue($context, $entityType, $bundle, $fieldName);
        if ($existingDefault['forbidden']) {
            return $this->renderForbidden(
                $request,
                'Editing an existing field instance requires "config.read" permission so existing default values are preserved.',
            );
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
        if ($existingDefault['default_value'] !== null) {
            $input['default_value'] = $existingDefault['default_value'];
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
        $confirmConstraintsJson = $constraints !== null
            ? $this->diffViewBuilder->encodeCanonicalJson($constraints)
            : $rawConstraintsJson;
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
            openAdvancedForms: true,
        );
    }

    public function reorderBundleFields(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-field-order');
        if ($this->policyEnforcer !== null) {
            try {
                $this->policyEnforcer->assertAllowed(
                    actor: $context->actor,
                    operation: 'field_instance.attach',
                    requiredPermissions: ['schema.modify'],
                );
            } catch (AuthorizationException $exception) {
                return $this->renderForbidden($request, $exception->getMessage());
            }
        }

        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $bundle = self::stringParam($form, 'bundle');
        $rawWeights = $form['weights'] ?? null;

        if ($entityType === '' || $bundle === '' || !is_array($rawWeights) || $rawWeights === []) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: ['Entity type, bundle, and field weights are required to save field order.'],
                status: 422,
            );
        }

        /** @var array<string, int> $parsedWeights */
        $parsedWeights = [];
        foreach ($rawWeights as $fieldName => $rawWeight) {
            if (!is_string($fieldName) || trim($fieldName) === '') {
                continue;
            }

            if (is_int($rawWeight)) {
                $parsedWeights[$fieldName] = $rawWeight;

                continue;
            }

            $weightStr = is_string($rawWeight) ? trim($rawWeight) : '';
            $validated = filter_var($weightStr, FILTER_VALIDATE_INT);
            if ($validated === false) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [sprintf('Weight for field "%s" must be an integer.', $fieldName)],
                    status: 422,
                );
            }

            $parsedWeights[$fieldName] = $validated;
        }

        if ($parsedWeights === []) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: ['No valid field weights were submitted.'],
                status: 422,
            );
        }

        $model = $this->loadSchemaModel($context, enforceReadPermission: false);
        if ($model instanceof AuthorizationException) {
            return $this->renderForbidden($request, $model->getMessage());
        }

        $bundleData = self::findBundleInModel($model['entity_types'], $entityType, $bundle);
        if ($bundleData === null) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [sprintf('Bundle "%s.%s" was not found.', $entityType, $bundle)],
                status: 422,
            );
        }

        $storageLookup = [];
        foreach ($model['field_storages'] as $storage) {
            if ($storage['entity_type'] === $entityType) {
                $storageLookup[$storage['name']] = $storage;
            }
        }

        $beforeWeights = [];
        $afterWeights = [];
        $changedFields = [];

        foreach ($bundleData['fields'] as $field) {
            $name = $field['name'];
            $currentWeight = $field['weight'];
            $newWeight = $parsedWeights[$name] ?? $currentWeight;
            $beforeWeights[$name] = $currentWeight;
            $afterWeights[$name] = $newWeight;

            if ($newWeight !== $currentWeight) {
                if (!$field['has_config_metadata']) {
                    return $this->renderForbidden(
                        $request,
                        'Reordering bundle fields requires "config.read" permission so existing field constraints, default values, and visibility settings are preserved.',
                    );
                }

                $changedFields[] = [
                    'field' => $field,
                    'weight' => $newWeight,
                    'storage' => $storageLookup[$name] ?? null,
                ];
            }
        }

        $confirmFields = [
            ['name' => 'entity_type', 'value' => $entityType],
            ['name' => 'bundle', 'value' => $bundle],
        ];
        foreach ($afterWeights as $fieldName => $weightVal) {
            $confirmFields[] = ['name' => sprintf('weights[%s]', $fieldName), 'value' => (string) $weightVal];
        }

        if ($changedFields === []) {
            if ($dryRun) {
                $preview = $this->diffViewBuilder->buildObjectDiff(
                    title: sprintf('Dry-Run Preview — Reorder Fields (%s.%s)', $entityType, $bundle),
                    target: sprintf('entity.bundle.%s.%s', $entityType, $bundle),
                    before: $beforeWeights,
                    after: $afterWeights,
                    changed: false,
                    confirmAction: '/admin/schema/field-order',
                    confirmLabel: 'Save Field Order Live',
                    confirmFields: $confirmFields,
                );

                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    dryRunPreview: $preview,
                    status: 200,
                );
            }

            return $this->responder->redirect('/admin/schema?status=field_order_unchanged');
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        if ($this->schemaApplySupportsWeight()) {
            $applyFields = [];
            foreach ($changedFields as $entry) {
                $field = $entry['field'];
                $storage = $entry['storage'];
                $instancePayload = [
                    'bundle' => $bundle,
                    'label' => $field['label'],
                    'required' => $field['required'],
                    'api_visible' => $field['api_visible'],
                    'weight' => $entry['weight'],
                ];
                if ($field['description'] !== '') {
                    $instancePayload['description'] = $field['description'];
                }
                if ($field['default_value'] !== null) {
                    $instancePayload['default_value'] = $field['default_value'];
                }
                if ($field['constraints'] !== []) {
                    $instancePayload['constraints'] = $field['constraints'];
                }

                $fieldPayload = [
                    'entity_type' => $entityType,
                    'name' => $field['name'],
                    'type' => $storage !== null ? $storage['type'] : $field['type'],
                    'cardinality' => $storage !== null ? $storage['cardinality'] : 1,
                    'instances' => [$instancePayload],
                ];
                if ($storage !== null && $storage['settings'] !== []) {
                    $fieldPayload['settings'] = $storage['settings'];
                }
                $applyFields[] = $fieldPayload;
            }

            try {
                $result = $this->operationBus->execute(new OperationRequest(
                    operation: 'schema.apply',
                    input: ['fields' => $applyFields],
                    context: $executionContext,
                ));
            } catch (AuthorizationException $exception) {
                return $this->renderForbidden($request, $exception->getMessage());
            } catch (ValidationException $exception) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: self::extractValidationMessages($exception),
                    status: 422,
                );
            } catch (EntityException|ConfigException|OperationNotFoundException $exception) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$exception->getMessage()],
                    status: 422,
                );
            }

            if ($dryRun) {
                $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];
                $changed = ($result->data['changed'] ?? true) === true;
                $preview = $this->diffViewBuilder->buildConfigDiff(
                    rawDiff: $rawDiff,
                    title: sprintf('Dry-Run Preview — Reorder Fields (%s.%s)', $entityType, $bundle),
                    isDryRun: true,
                    summary: $changed
                        ? sprintf('Atomically updating %d field weight(s) on %s.%s via schema.apply.', count($changedFields), $entityType, $bundle)
                        : 'No field weight changes detected.',
                    confirmAction: '/admin/schema/field-order',
                    confirmLabel: 'Save Field Order Live',
                    confirmFields: $confirmFields,
                );

                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    dryRunPreview: $preview,
                    status: 200,
                );
            }

            return $this->responder->redirect('/admin/schema?status=field_order_saved');
        }

        // Fallback when installed schema.apply does not yet expose `weight` on instances[]:
        // execute field_instance.attach per changed field through OperationBus with full RBAC & dry-run.
        try {
            foreach ($changedFields as $entry) {
                $field = $entry['field'];
                $attachInput = [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'field_name' => $field['name'],
                    'label' => $field['label'],
                    'weight' => $entry['weight'],
                    'required' => $field['required'],
                    'api_visible' => $field['api_visible'],
                ];
                if ($field['description'] !== '') {
                    $attachInput['description'] = $field['description'];
                }
                if ($field['default_value'] !== null) {
                    $attachInput['default_value'] = $field['default_value'];
                }
                if ($field['constraints'] !== []) {
                    $attachInput['constraints'] = $field['constraints'];
                }

                $this->operationBus->execute(new OperationRequest(
                    operation: 'field_instance.attach',
                    input: $attachInput,
                    context: $executionContext,
                ));
            }
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (EntityException|ConfigException|OperationNotFoundException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: sprintf('Dry-Run Preview — Reorder Fields (%s.%s)', $entityType, $bundle),
                target: sprintf('entity.bundle.%s.%s', $entityType, $bundle),
                before: $beforeWeights,
                after: $afterWeights,
                changed: true,
                confirmAction: '/admin/schema/field-order',
                confirmLabel: 'Save Field Order Live',
                confirmFields: $confirmFields,
            );

            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/schema?status=field_order_saved');
    }

    public function addBundleField(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-bundle-add-field');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $bundle = self::stringParam($form, 'bundle');
        $mode = self::stringParam($form, 'mode') === 'reuse' ? 'reuse' : 'create';
        $name = $mode === 'reuse'
            ? self::stringParam($form, 'existing_field_name')
            : self::stringParam($form, 'name');
        $type = self::stringParam($form, 'type');
        $rawCardinality = self::stringParam($form, 'cardinality');
        $label = self::stringParam($form, 'label');
        $description = self::stringParam($form, 'description');
        $rawWeight = self::stringParam($form, 'weight');
        $required = self::isTruthyFlag($form['required'] ?? null);
        $apiVisible = array_key_exists('api_visible', $form)
            ? self::isTruthyFlag($form['api_visible'])
            : true;
        $rawSettingsJson = self::stringParam($form, 'settings_json');
        $rawConstraintsJson = self::stringParam($form, 'constraints_json');
        $guidedValues = $this->guidedSerializer->collectSubmittedGuidedValues($form);

        $bundleKey = $entityType . '.' . $bundle;
        $addFieldValues = array_merge([
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'mode' => $mode,
            'name' => $mode === 'create' ? $name : '',
            'existing_field_name' => $mode === 'reuse' ? $name : '',
            'type' => $type !== '' ? $type : 'string',
            'cardinality' => $rawCardinality !== '' ? $rawCardinality : '1',
            'label' => $label,
            'description' => $description,
            'weight' => $rawWeight !== '' ? $rawWeight : '0',
            'required' => $required,
            'api_visible' => $apiVisible,
            'settings_json' => $rawSettingsJson,
            'constraints_json' => $rawConstraintsJson,
        ], $guidedValues);

        if ($entityType === '' || $bundle === '') {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: ['Entity type and bundle are required to add a field.'],
                activeAddFieldBundle: $bundleKey,
                addFieldValues: $addFieldValues,
                status: 422,
            );
        }

        $weight = 0;
        if ($rawWeight !== '') {
            $parsedWeight = filter_var($rawWeight, FILTER_VALIDATE_INT);
            if ($parsedWeight === false) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: ['Weight must be an integer (e.g. 0, 10, or 20).'],
                    activeAddFieldBundle: $bundleKey,
                    addFieldValues: $addFieldValues,
                    status: 422,
                );
            }
            $weight = $parsedWeight;
        }

        $advancedConstraints = null;
        if ($rawConstraintsJson !== '') {
            $parsedConstraints = self::decodeOptionalJsonObject($rawConstraintsJson, 'Constraints JSON');
            if (is_string($parsedConstraints)) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$parsedConstraints],
                    activeAddFieldBundle: $bundleKey,
                    addFieldValues: $addFieldValues,
                    status: 422,
                );
            }
            $advancedConstraints = $parsedConstraints;
        }

        if ($mode === 'reuse') {
            if ($name === '') {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: ['Please select an existing field storage to reuse.'],
                    activeAddFieldBundle: $bundleKey,
                    addFieldValues: $addFieldValues,
                    status: 422,
                );
            }

            $storageType = $this->resolveStorageFieldType($context, $entityType, $name);
            $constraints = $storageType !== ''
                ? $this->guidedSerializer->buildInstanceConstraints($storageType, $form, $advancedConstraints)
                : $advancedConstraints;
            if (is_string($constraints)) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$constraints],
                    activeAddFieldBundle: $bundleKey,
                    addFieldValues: $addFieldValues,
                    status: 422,
                );
            }

            $attachInput = [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'field_name' => $name,
                'label' => $label,
                'weight' => $weight,
                'required' => $required,
                'api_visible' => $apiVisible,
            ];
            if ($description !== '') {
                $attachInput['description'] = $description;
            }
            if ($constraints !== null) {
                $attachInput['constraints'] = $constraints;
            }

            $confirmFields = [
                ['name' => 'entity_type', 'value' => $entityType],
                ['name' => 'bundle', 'value' => $bundle],
                ['name' => 'mode', 'value' => 'reuse'],
                ['name' => 'existing_field_name', 'value' => $name],
                ['name' => 'label', 'value' => $label],
                ['name' => 'description', 'value' => $description],
                ['name' => 'weight', 'value' => (string) $weight],
                ['name' => 'required', 'value' => $required ? '1' : '0'],
                ['name' => 'api_visible', 'value' => $apiVisible ? '1' : '0'],
            ];
            if ($constraints !== null) {
                $confirmFields[] = ['name' => 'constraints_json', 'value' => $this->diffViewBuilder->encodeCanonicalJson($constraints)];
            }

            return $this->executeSchemaMutation(
                request: $request,
                context: $context,
                operation: 'field_instance.attach',
                input: $attachInput,
                dryRun: $dryRun,
                previewTitle: sprintf('Dry-Run Preview — Reuse Field "%s" on %s.%s', $name, $entityType, $bundle),
                confirmAction: '/admin/schema/bundles/add-field',
                confirmLabel: 'Attach Field Live',
                confirmFields: $confirmFields,
                successStatus: 'bundle_field_added',
                formValues: [],
                activeAddFieldBundle: $bundleKey,
                addFieldValues: $addFieldValues,
            );
        }

        // Create new field storage + attach field instance atomically via schema.apply
        $cardinality = 1;
        if ($rawCardinality !== '') {
            if (preg_match('/\A-?\d+\z/', $rawCardinality) !== 1) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: ['Cardinality must be an integer (1, greater than 1, or -1 for unlimited).'],
                    activeAddFieldBundle: $bundleKey,
                    addFieldValues: $addFieldValues,
                    status: 422,
                );
            }
            $cardinality = (int) $rawCardinality;
        }

        $advancedSettings = null;
        if ($rawSettingsJson !== '') {
            $parsedSettings = self::decodeOptionalJsonObject($rawSettingsJson, 'Settings JSON');
            if (is_string($parsedSettings)) {
                return $this->renderSchemaPage(
                    request: $request,
                    context: $context,
                    formErrors: [$parsedSettings],
                    activeAddFieldBundle: $bundleKey,
                    addFieldValues: $addFieldValues,
                    status: 422,
                );
            }
            $advancedSettings = $parsedSettings;
        }

        $oneStepConfig = $this->guidedSerializer->buildOneStepConfig(
            fieldType: $type,
            form: $form,
            advancedSettings: $advancedSettings,
            advancedConstraints: $advancedConstraints,
        );
        if (is_string($oneStepConfig)) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$oneStepConfig],
                activeAddFieldBundle: $bundleKey,
                addFieldValues: $addFieldValues,
                status: 422,
            );
        }

        $instanceInput = [
            'bundle' => $bundle,
            'label' => $label,
            'required' => $required,
            'api_visible' => $apiVisible,
        ];
        if ($description !== '') {
            $instanceInput['description'] = $description;
        }
        if ($oneStepConfig['constraints'] !== null) {
            $instanceInput['constraints'] = $oneStepConfig['constraints'];
        }
        $applySupportsWeight = $this->schemaApplySupportsWeight();
        if ($applySupportsWeight) {
            $instanceInput['weight'] = $weight;
        }

        $fieldPayload = [
            'entity_type' => $entityType,
            'name' => $name,
            'type' => $type,
            'cardinality' => $cardinality,
            'instances' => [$instanceInput],
        ];
        if ($oneStepConfig['settings'] !== null) {
            $fieldPayload['settings'] = $oneStepConfig['settings'];
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'schema.apply',
                input: ['fields' => [$fieldPayload]],
                context: $executionContext,
            ));

            if (!$dryRun && $weight !== 0 && !$applySupportsWeight) {
                $weightInput = [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'field_name' => $name,
                    'label' => $label,
                    'weight' => $weight,
                    'required' => $required,
                    'api_visible' => $apiVisible,
                ];
                if ($description !== '') {
                    $weightInput['description'] = $description;
                }
                if ($oneStepConfig['constraints'] !== null) {
                    $weightInput['constraints'] = $oneStepConfig['constraints'];
                }

                $this->operationBus->execute(new OperationRequest(
                    operation: 'field_instance.attach',
                    input: $weightInput,
                    context: $executionContext,
                ));
            }
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                activeAddFieldBundle: $bundleKey,
                addFieldValues: $addFieldValues,
                status: 422,
            );
        } catch (EntityException|ConfigException|OperationNotFoundException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                activeAddFieldBundle: $bundleKey,
                addFieldValues: $addFieldValues,
                status: 422,
            );
        }

        if ($dryRun) {
            $confirmFields = [
                ['name' => 'entity_type', 'value' => $entityType],
                ['name' => 'bundle', 'value' => $bundle],
                ['name' => 'mode', 'value' => 'create'],
                ['name' => 'name', 'value' => $name],
                ['name' => 'type', 'value' => $type],
                ['name' => 'cardinality', 'value' => (string) $cardinality],
                ['name' => 'label', 'value' => $label],
                ['name' => 'description', 'value' => $description],
                ['name' => 'weight', 'value' => (string) $weight],
                ['name' => 'required', 'value' => $required ? '1' : '0'],
                ['name' => 'api_visible', 'value' => $apiVisible ? '1' : '0'],
            ];
            if ($oneStepConfig['settings'] !== null) {
                $confirmFields[] = ['name' => 'settings_json', 'value' => $this->diffViewBuilder->encodeCanonicalJson($oneStepConfig['settings'])];
            }
            if ($oneStepConfig['constraints'] !== null) {
                $confirmFields[] = ['name' => 'constraints_json', 'value' => $this->diffViewBuilder->encodeCanonicalJson($oneStepConfig['constraints'])];
            }

            $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];
            $changed = ($result->data['changed'] ?? true) === true;
            $preview = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: sprintf('Dry-Run Preview — Add Field "%s" to %s.%s', $name, $entityType, $bundle),
                isDryRun: true,
                summary: $changed
                    ? sprintf('Creates field storage %s.%s and attaches it to %s.%s atomically via schema.apply.', $entityType, $name, $entityType, $bundle)
                    : 'No schema changes detected.',
                confirmAction: '/admin/schema/bundles/add-field',
                confirmLabel: 'Create & Attach Field Live',
                confirmFields: $confirmFields,
            );

            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                activeAddFieldBundle: $bundleKey,
                addFieldValues: $addFieldValues,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/schema?status=bundle_field_added');
    }

    public function detachFieldInstance(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-field-instance-detach');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $bundle = self::stringParam($form, 'bundle');
        $fieldName = self::stringParam($form, 'field_name');

        return $this->executeSchemaDeleteMutation(
            request: $request,
            context: $context,
            operation: 'field_instance.detach',
            input: [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'field_name' => $fieldName,
            ],
            dryRun: $dryRun,
            previewTitle: sprintf('Dry-Run Preview — Detach Field "%s" from %s.%s', $fieldName, $entityType, $bundle),
            confirmAction: '/admin/schema/field-instances/detach',
            confirmLabel: 'Detach Field Instance Live',
            confirmFields: [
                ['name' => 'entity_type', 'value' => $entityType],
                ['name' => 'bundle', 'value' => $bundle],
                ['name' => 'field_name', 'value' => $fieldName],
            ],
            successStatus: 'field_instance_detached',
        );
    }

    public function deleteFieldStorage(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-field-storage-delete');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $name = self::stringParam($form, 'name');

        return $this->executeSchemaDeleteMutation(
            request: $request,
            context: $context,
            operation: 'field_storage.delete',
            input: [
                'entity_type' => $entityType,
                'name' => $name,
            ],
            dryRun: $dryRun,
            previewTitle: sprintf('Dry-Run Preview — Delete Field Storage "%s.%s"', $entityType, $name),
            confirmAction: '/admin/schema/field-storages/delete',
            confirmLabel: 'Delete Field Storage Live',
            confirmFields: [
                ['name' => 'entity_type', 'value' => $entityType],
                ['name' => 'name', 'value' => $name],
            ],
            successStatus: 'field_storage_deleted',
        );
    }

    public function deleteBundle(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-bundle-delete');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $entityType = self::stringParam($form, 'entity_type');
        $id = self::stringParam($form, 'id');

        return $this->executeSchemaDeleteMutation(
            request: $request,
            context: $context,
            operation: 'bundle.delete',
            input: [
                'entity_type' => $entityType,
                'id' => $id,
            ],
            dryRun: $dryRun,
            previewTitle: sprintf('Dry-Run Preview — Delete Bundle "%s.%s"', $entityType, $id),
            confirmAction: '/admin/schema/bundles/delete',
            confirmLabel: 'Delete Bundle Live',
            confirmFields: [
                ['name' => 'entity_type', 'value' => $entityType],
                ['name' => 'id', 'value' => $id],
            ],
            successStatus: 'bundle_deleted',
        );
    }

    public function deleteEntityType(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-schema-entity-type-delete');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $id = self::stringParam($form, 'id');

        return $this->executeSchemaDeleteMutation(
            request: $request,
            context: $context,
            operation: 'entity_type.delete',
            input: ['id' => $id],
            dryRun: $dryRun,
            previewTitle: sprintf('Dry-Run Preview — Delete Entity Type "%s"', $id),
            confirmAction: '/admin/schema/entity-types/delete',
            confirmLabel: 'Delete Entity Type Live',
            confirmFields: [
                ['name' => 'id', 'value' => $id],
            ],
            successStatus: 'entity_type_deleted',
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param list<array{name: string, value: string}> $confirmFields
     * @param array<string, array<string, mixed>> $formValues
     * @param array<string, mixed>|null $addFieldValues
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
        bool $openAdvancedForms = false,
        ?string $activeAddFieldBundle = null,
        ?array $addFieldValues = null,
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
                openAdvancedForms: $openAdvancedForms,
                activeAddFieldBundle: $activeAddFieldBundle,
                addFieldValues: $addFieldValues,
            );
        } catch (EntityException|ConfigException|OperationNotFoundException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                formValues: $formValues,
                status: 422,
                openAdvancedForms: $openAdvancedForms,
                activeAddFieldBundle: $activeAddFieldBundle,
                addFieldValues: $addFieldValues,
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
                openAdvancedForms: $openAdvancedForms,
                activeAddFieldBundle: $activeAddFieldBundle,
                addFieldValues: $addFieldValues,
            );
        }

        return $this->responder->redirect('/admin/schema?status=' . $successStatus);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<array{name: string, value: string}> $confirmFields
     */
    private function executeSchemaDeleteMutation(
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
        } catch (OperationNotFoundException) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [sprintf('Operation "%s" is not available in the installed phramecms/entity version.', $operation)],
                status: 422,
            );
        } catch (ValidationException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (EntityException|ConfigException $exception) {
            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);
            $target = $result->target ?? $operation;
            $impactSummary = self::formatDeleteImpactSummary($operation, $result->data['impact'] ?? null);

            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: $previewTitle,
                target: $target,
                before: $diff['before'],
                after: $diff['after'],
                changed: true,
                confirmAction: $confirmAction,
                confirmLabel: $confirmLabel,
                confirmFields: $confirmFields,
            );
            if ($impactSummary !== null) {
                $preview['summary'] = $impactSummary;
            }

            return $this->renderSchemaPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/schema?status=' . $successStatus);
    }

    /**
     * @param list<string> $formErrors
     * @param array<string, mixed>|null $dryRunPreview
     * @param array<string, array<string, mixed>> $formValues
     * @param array<array-key, mixed> $editQuery
     * @param array<string, mixed>|null $addFieldValues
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
        array $editQuery = [],
        bool $openAdvancedForms = false,
        ?string $activeAddFieldBundle = null,
        ?array $addFieldValues = null,
    ): ResponseInterface {
        $model = $this->loadSchemaModel($context, $enforceReadPermission);
        if ($model instanceof AuthorizationException) {
            return $this->renderForbidden($request, $model->getMessage());
        }

        $emptyGuided = SchemaGuidedConfigSerializer::emptyGuidedValues();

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

        $editing = null;
        if ($editQuery !== []) {
            $resolvedEdit = $this->resolveEditPrefill($editQuery, $model);
            if ($resolvedEdit !== null) {
                $formKey = $resolvedEdit['form_key'];
                $formValues[$formKey] = array_merge($resolvedEdit['values'], $formValues[$formKey] ?? []);
                $editing = $resolvedEdit['meta'];
                $openAdvancedForms = true;
            }

            if ($activeAddFieldBundle === null) {
                $requestedAddField = self::stringParam($editQuery, 'add_field');
                if ($requestedAddField !== '') {
                    $activeAddFieldBundle = $requestedAddField;
                }
            }
        }

        $mergedForms = [];
        foreach ($defaults as $key => $defaultFields) {
            $mergedForms[$key] = array_merge($defaultFields, $formValues[$key] ?? []);
        }

        $defaultAddField = array_merge([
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
        ], $emptyGuided);

        $mergedAddField = $addFieldValues !== null
            ? array_merge($defaultAddField, $addFieldValues)
            : $defaultAddField;

        $advancedOpen = $openAdvancedForms || $model['entity_types'] === [];

        return $this->responder->renderPage(
            request: $request,
            template: 'schema/index.html.twig',
            pageTitle: 'Schema Builder',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'forms' => $mergedForms,
                'editing' => $editing,
                'advanced_forms_open' => $advancedOpen,
                'active_add_field_bundle' => $activeAddFieldBundle,
                'add_field_form' => $mergedAddField,
                'field_types' => $this->resolveFieldTypeOptions(),
                'workflow_states' => WorkflowState::values(),
                'entity_types' => $model['entity_types'],
                'field_storages' => $model['field_storages'],
                'bundle_names' => $model['bundle_names'],
                'stats' => $model['stats'],
                'capabilities' => [
                    'detach_field_instance' => $this->hasOperation('field_instance.detach'),
                    'delete_field_storage' => $this->hasOperation('field_storage.delete'),
                    'delete_bundle' => $this->hasOperation('bundle.delete'),
                    'delete_entity_type' => $this->hasOperation('entity_type.delete'),
                    'schema_apply' => $this->hasOperation('schema.apply'),
                ],
            ],
            status: $status,
        );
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
    private function resolveEditPrefill(array $query, array $model): ?array
    {
        $editEntityType = self::stringParam($query, 'edit_entity_type');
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

        $editBundle = self::stringParam($query, 'edit_bundle');
        if ($editBundle !== '' && str_contains($editBundle, '.')) {
            [$etId, $bundleId] = explode('.', $editBundle, 2);
            $bundle = self::findBundleInModel($model['entity_types'], $etId, $bundleId);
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

        $editStorage = self::stringParam($query, 'edit_field_storage');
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

        $editInstance = self::stringParam($query, 'edit_field_instance');
        if ($editInstance !== '') {
            $parts = explode('.', $editInstance, 3);
            if (count($parts) === 3) {
                [$etId, $bundleId, $fieldName] = $parts;
                $bundle = self::findBundleInModel($model['entity_types'], $etId, $bundleId);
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

        /** @var array<string, array{entity_type: string, name: string, type: string, cardinality: int, cardinality_label: string, settings: array<string, mixed>}> $storageMap */
        $storageMap = [];
        foreach ($configStorages as $data) {
            $entityType = is_string($data['entityType'] ?? null) ? $data['entityType'] : '';
            $name = is_string($data['name'] ?? null) ? $data['name'] : '';
            if ($entityType === '' || $name === '') {
                continue;
            }

            $cardinality = is_int($data['cardinality'] ?? null) ? $data['cardinality'] : 1;
            $settings = is_array($data['settings'] ?? null)
                ? self::normalizeStringKeyedArray($data['settings'])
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
            $entityType = is_string($data['entityType'] ?? null) ? $data['entityType'] : '';
            $bundleId = is_string($data['bundle'] ?? null) ? $data['bundle'] : '';
            $fieldName = is_string($data['fieldName'] ?? null) ? $data['fieldName'] : '';
            if ($entityType === '' || $bundleId === '' || $fieldName === '') {
                continue;
            }

            $constraints = is_array($data['constraints'] ?? null)
                ? self::normalizeStringKeyedArray($data['constraints'])
                : [];

            $instanceMetaMap[$entityType][$bundleId][$fieldName] = [
                'label' => is_string($data['label'] ?? null) && $data['label'] !== '' ? $data['label'] : $fieldName,
                'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                'required' => (bool) ($data['required'] ?? false),
                'api_visible' => is_bool($data['apiVisible'] ?? null) ? $data['apiVisible'] : true,
                'weight' => is_int($data['weight'] ?? null) ? $data['weight'] : 0,
                'default_value' => $data['defaultValue'] ?? null,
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
     * When `config.read` is denied and the field instance already exists (or existence cannot be
     * verified), returns `forbidden: true` so the caller fails closed with 403 rather than wiping data.
     *
     * @return array{forbidden: bool, default_value: mixed}
     */
    private function resolveExistingFieldInstanceDefaultValue(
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
            'default_value' => $data['defaultValue'] ?? null,
        ];
    }

    /**
     * Checks via `entity.schema` whether a field instance already exists on the bundle.
     * Returns `true` if the field exists or if `entity.schema` authorization fails (fail closed).
     */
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
     * Looks up the field type of a field storage via OperationBus (`config.get`) when not passed explicitly.
     */
    private function resolveStorageFieldType(ExecutionContext $context, string $entityType, string $fieldName): string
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
        } catch (AuthorizationException|OperationNotFoundException|ConfigException) {
            return '';
        }

        if (($getResult->data['exists'] ?? false) === true && is_array($getResult->data['data'] ?? null)) {
            $type = $getResult->data['data']['type'] ?? null;

            return is_string($type) ? $type : '';
        }

        return '';
    }

    private function hasOperation(string $operationName): bool
    {
        return $this->operationRegistry !== null && $this->operationRegistry->has($operationName);
    }

    /**
     * Checks whether the registered `schema.apply` operation accepts `weight` on `fields[].instances[]`.
     */
    private function schemaApplySupportsWeight(): bool
    {
        if ($this->operationRegistry === null || !$this->operationRegistry->has('schema.apply')) {
            return false;
        }

        $schema = $this->operationRegistry->get('schema.apply')->metadata()->inputSchema;
        $properties = $schema['properties'] ?? null;
        if (!is_array($properties)) {
            return false;
        }

        $fields = $properties['fields'] ?? null;
        if (!is_array($fields) || !is_array($fields['items'] ?? null) || !is_array($fields['items']['properties'] ?? null)) {
            return false;
        }

        $instances = $fields['items']['properties']['instances'] ?? null;
        if (!is_array($instances) || !is_array($instances['items'] ?? null) || !is_array($instances['items']['properties'] ?? null)) {
            return false;
        }

        return array_key_exists('weight', $instances['items']['properties']);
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
    private static function findBundleInModel(array $entityTypes, string $entityTypeId, string $bundleId): ?array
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

    private static function formatDeleteImpactSummary(string $operation, mixed $rawImpact): ?string
    {
        if (!is_array($rawImpact)) {
            return null;
        }

        if ($operation === 'field_instance.detach') {
            $entityCount = is_int($rawImpact['entity_count'] ?? null) ? $rawImpact['entity_count'] : 0;
            $preserves = ($rawImpact['preserves_revisions'] ?? true) === true;

            return sprintf(
                'Impact check: %d existing %s in this bundle (%s). Review the diff below before detaching live.',
                $entityCount,
                $entityCount === 1 ? 'entity' : 'entities',
                $preserves ? 'immutable historical revisions are preserved' : 'revisions affected',
            );
        }

        if ($operation === 'field_storage.delete') {
            $attached = is_int($rawImpact['attached_bundle_count'] ?? null) ? $rawImpact['attached_bundle_count'] : 0;

            return sprintf(
                'Impact check: %d attached bundles remaining. Safe to delete field storage.',
                $attached,
            );
        }

        if ($operation === 'bundle.delete') {
            $entityCount = is_int($rawImpact['entity_count'] ?? null) ? $rawImpact['entity_count'] : 0;

            return sprintf(
                'Impact check: %d entities, 0 attached fields, 0 incoming references. Safe to delete bundle.',
                $entityCount,
            );
        }

        if ($operation === 'entity_type.delete') {
            return 'Impact check: 0 remaining bundles, 0 field storages, 0 incoming references. Safe to delete entity type.';
        }

        return null;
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
        return $this->responder->forbidden($request, $message);
    }

    private function createExecutionContext(ServerRequestInterface $request, string $defaultCorrelationId): ExecutionContext
    {
        return HttpRequestContext::fromRequest($request, $defaultCorrelationId)->toExecutionContext();
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function extractFormData(ServerRequestInterface $request): array
    {
        return RequestHelper::extractFormData($request);
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function stringParam(array $form, string $key): string
    {
        return RequestHelper::stringParam($form, $key);
    }

    private static function isTruthyFlag(mixed $value): bool
    {
        return RequestHelper::isTruthyFlag($value);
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
        return RequestHelper::extractValidationMessages($exception);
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
