<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Url\EntityUrlResolver;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Form\EntityReferenceOptionResolver;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\Http\SafeUrlValidator;
use PhrameCms\User\Http\HttpRequestContext;
use PhrameCms\User\Security\ActorLabelResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ContentAdminController
{
    public const int DEFAULT_LIST_LIMIT = 20;
    public const int MAX_LIST_LIMIT = 500;
    public const int MAX_BULK_IDS = 100;
    public const string DEFAULT_SORT = ContentQueryHelper::DEFAULT_SORT;
    public const string DEFAULT_SORT_DIR = ContentQueryHelper::DEFAULT_SORT_DIR;

    /** @var list<int> */
    public const array PER_PAGE_OPTIONS = [20, 50, 100];

    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'created' => 'Content item created successfully.',
        'updated' => 'Content item updated (new revision saved).',
        'transitioned' => 'Workflow state updated successfully.',
        'deleted' => 'Content item deleted permanently.',
        'restored' => 'Revision restored successfully (new revision saved).',
    ];

    private ContentQueryHelper $queryHelper;

    public function __construct(
        private OperationBus $operationBus,
        private SchemaFormMapper $schemaFormMapper,
        private AdminResponderInterface $responder,
        private FormViewBuilder $formViewBuilder = new FormViewBuilder(),
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
        private ?EntityReferenceOptionResolver $referenceOptionResolver = null,
        private ContentListFilterResolver $listFilterResolver = new ContentListFilterResolver(),
        private ?EntityUrlResolver $entityUrlResolver = null,
        ?PolicyEnforcerInterface $policyEnforcer = null,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        ?ContentQueryHelper $queryHelper = null,
    ) {
        $this->queryHelper = $queryHelper ?? new ContentQueryHelper(
            operationBus: $operationBus,
            schemaRegistry: $schemaRegistry,
            policyEnforcer: $policyEnforcer,
        );
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-content-index');

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        }

        $rawSchemas = is_array($result->data['schemas'] ?? null) ? $result->data['schemas'] : [];

        $groups = [];
        foreach ($rawSchemas as $entityType => $bundleMap) {
            if (!is_string($entityType) || !is_array($bundleMap)) {
                continue;
            }

            $bundles = [];
            foreach ($bundleMap as $bundleId => $compiledSchema) {
                if (!is_string($bundleId) || !is_array($compiledSchema)) {
                    continue;
                }

                $title = is_string($compiledSchema['title'] ?? null) && $compiledSchema['title'] !== ''
                    ? $compiledSchema['title']
                    : $bundleId;
                $description = is_string($compiledSchema['description'] ?? null)
                    ? $compiledSchema['description']
                    : '';
                $properties = is_array($compiledSchema['properties'] ?? null)
                    ? $compiledSchema['properties']
                    : [];

                $bundles[] = [
                    'entity_type' => $entityType,
                    'bundle' => $bundleId,
                    'title' => $title,
                    'description' => $description,
                    'field_count' => count($properties),
                    'item_count' => $this->queryHelper->countBundleItems($entityType, $bundleId, $context),
                ];
            }

            $groups[] = [
                'entity_type' => $entityType,
                'bundles' => $bundles,
            ];
        }

        return $this->responder->renderPage(
            request: $request,
            template: 'content/index.html.twig',
            pageTitle: 'Content',
            context: [
                'entity_groups' => $groups,
            ],
        );
    }

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-list');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $query = $request->getQueryParams();

        return $this->renderListPage(
            request: $request,
            context: $context,
            entityType: $entityType,
            bundle: $bundle,
            bundleSchema: $bundleSchema,
            query: $query,
            statusNotice: self::resolveStatusNotice($query),
        );
    }

    public function bulk(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-bulk');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $form = RequestHelper::extractFormData($request);
        $returnQuery = ContentBulkActionHelper::extractBulkReturnQuery($form);
        $parsedAction = ContentBulkActionHelper::parseBulkAction($form['action'] ?? null);

        if ($parsedAction === null) {
            return $this->renderListPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                query: $returnQuery,
                bulkErrors: ['Please select a valid bulk action.'],
                status: 422,
            );
        }

        $ids = ContentBulkActionHelper::extractBulkIds($form['ids'] ?? null);
        if ($ids === []) {
            return $this->renderListPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                query: $returnQuery,
                bulkErrors: ['Select at least one content item to perform a bulk action.'],
                status: 422,
            );
        }

        if (count($ids) > self::MAX_BULK_IDS) {
            return $this->renderListPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                query: $returnQuery,
                bulkErrors: [sprintf(
                    'Bulk actions are limited to at most %d items per request (received %d).',
                    self::MAX_BULK_IDS,
                    count($ids),
                )],
                status: 422,
            );
        }

        $succeededCount = 0;
        $skippedCount = 0;
        $deniedCount = 0;
        $firstAuthError = null;
        /** @var list<string> $errors */
        $errors = [];

        foreach ($ids as $id) {
            try {
                $entityResult = $this->operationBus->execute(new OperationRequest(
                    operation: 'entity.get',
                    input: ['id' => $id],
                    context: $context,
                ));
            } catch (AuthorizationException $exception) {
                $deniedCount++;
                $firstAuthError ??= $exception->getMessage();
                $errors[] = sprintf('%s: %s', $id, $exception->getMessage());
                continue;
            } catch (EntityNotFoundException|ValidationException|EntityException $exception) {
                $errors[] = sprintf('%s: %s', $id, $exception->getMessage());
                continue;
            }

            $rawEntity = is_array($entityResult->data['entity'] ?? null) ? $entityResult->data['entity'] : null;
            if ($rawEntity === null) {
                $errors[] = sprintf('%s: Entity was not found.', $id);
                continue;
            }

            $actualEntityType = is_string($rawEntity['entity_type'] ?? null) ? $rawEntity['entity_type'] : '';
            $actualBundle = is_string($rawEntity['bundle'] ?? null) ? $rawEntity['bundle'] : '';
            if ($actualEntityType !== $entityType || $actualBundle !== $bundle) {
                $errors[] = sprintf('%s: Entity does not belong to bundle "%s.%s".', $id, $entityType, $bundle);
                continue;
            }

            $rawFields = is_array($rawEntity['fields'] ?? null) ? $rawEntity['fields'] : [];
            $itemLabel = AdminPresenter::resolveEntityDisplayLabel($rawEntity, $rawFields, $id);
            $currentState = is_string($rawEntity['state'] ?? null) ? $rawEntity['state'] : '';

            if ($parsedAction['type'] === 'transition') {
                $targetState = $parsedAction['state'];
                if ($currentState === $targetState->value) {
                    $skippedCount++;
                    continue;
                }

                try {
                    $this->operationBus->execute(new OperationRequest(
                        operation: 'entity.transition',
                        input: [
                            'id' => $id,
                            'state' => $targetState->value,
                        ],
                        context: $context,
                    ));
                    $succeededCount++;
                } catch (AuthorizationException $exception) {
                    $deniedCount++;
                    $firstAuthError ??= $exception->getMessage();
                    $errors[] = sprintf('%s (%s): %s', $itemLabel, $id, $exception->getMessage());
                } catch (InvalidWorkflowTransitionException|ValidationException|EntityNotFoundException|EntityException $exception) {
                    $errors[] = sprintf('%s (%s): %s', $itemLabel, $id, $exception->getMessage());
                }
                continue;
            }

            try {
                $this->operationBus->execute(new OperationRequest(
                    operation: 'entity.delete',
                    input: ['id' => $id],
                    context: $context,
                ));
                $succeededCount++;
            } catch (AuthorizationException $exception) {
                $deniedCount++;
                $firstAuthError ??= $exception->getMessage();
                $errors[] = sprintf('%s (%s): %s', $itemLabel, $id, $exception->getMessage());
            } catch (EntityReferencedException|ValidationException|EntityNotFoundException|EntityException $exception) {
                $errors[] = sprintf('%s (%s): %s', $itemLabel, $id, $exception->getMessage());
            }
        }

        if ($succeededCount === 0 && $deniedCount > 0) {
            return $this->renderForbidden(
                $request,
                $firstAuthError ?? 'You do not have permission to perform this bulk action.',
            );
        }

        if ($errors !== []) {
            $summaryNotice = ContentBulkActionHelper::formatBulkSummary($parsedAction, $succeededCount, $skippedCount);

            return $this->renderListPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                query: $returnQuery,
                statusNotice: $summaryNotice,
                bulkErrors: $errors,
                status: ($succeededCount > 0 || $skippedCount > 0) ? 200 : 422,
            );
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $resolver = $this->referenceOptionResolver ?? new EntityReferenceOptionResolver($this->operationBus);
        $filterState = $this->listFilterResolver->resolve(
            bundleSchema: $bundleSchema,
            descriptors: $descriptors,
            query: $returnQuery,
            context: $context,
            referenceOptionResolver: $resolver,
            resolveReferenceOptions: false,
        );

        $rawState = is_string($returnQuery['state'] ?? null) ? trim($returnQuery['state']) : '';
        $stateFilter = $rawState !== '' ? WorkflowState::tryFrom($rawState) : null;
        $limit = ContentQueryHelper::parsePositiveInt($returnQuery['limit'] ?? null, self::DEFAULT_LIST_LIMIT, 1, self::MAX_LIST_LIMIT);
        $sortSpec = ContentQueryHelper::parseSortParams($returnQuery);

        /** @var array<string, string|int> $statusParams */
        $statusParams = $parsedAction['type'] === 'transition'
            ? [
                'status' => 'bulk_transitioned',
                'bulk_state' => $parsedAction['state']->value,
                'bulk_ok' => $succeededCount,
                'bulk_skipped' => $skippedCount,
            ]
            : [
                'status' => 'bulk_deleted',
                'bulk_ok' => $succeededCount,
            ];

        $basePath = sprintf('/admin/content/%s/%s', rawurlencode($entityType), rawurlencode($bundle));

        return $this->responder->redirect(
            $filterState->buildListUrl(
                basePath: $basePath,
                state: $stateFilter?->value,
                limit: $limit,
                extraParams: $statusParams,
                sort: $sortSpec['key'],
                dir: $sortSpec['dir'],
            ),
        );
    }

    public function createForm(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-create-form');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);

        return $this->renderContentForm(
            request: $request,
            context: $context,
            mode: 'create',
            entityType: $entityType,
            bundle: $bundle,
            bundleSchema: $bundleSchema,
            descriptors: $descriptors,
            fieldValues: [],
            isRawSubmission: false,
            entity: null,
        );
    }

    public function createSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-create-submit');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);

        $form = RequestHelper::extractFormData($request);
        $submittedFields = self::extractSubmittedFields($form, $descriptors);
        $selectedState = is_string($form['state'] ?? null) ? trim($form['state']) : '';
        $logMessage = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        try {
            $coercedFields = $this->schemaFormMapper->coerceSubmission(
                descriptors: $descriptors,
                submitted: $submittedFields,
                includeNullForEmptyOptional: false,
            );
        } catch (ValidationException $exception) {
            $mapped = $this->formViewBuilder->mapValidationException($exception, $descriptors);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'create',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: null,
                selectedState: $selectedState,
                logMessage: $logMessage,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                status: 422,
            );
        }

        $opInput = [
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'fields' => $coercedFields,
        ];
        if ($selectedState !== '') {
            $opInput['state'] = $selectedState;
        }
        if ($logMessage !== '') {
            $opInput['log_message'] = $logMessage;
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.create',
                input: $opInput,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'create',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: null,
                selectedState: $selectedState,
                logMessage: $logMessage,
                permissionError: $exception->getMessage(),
                status: 403,
            );
        } catch (ValidationException $exception) {
            $mapped = $this->formViewBuilder->mapValidationException($exception, $descriptors);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'create',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: null,
                selectedState: $selectedState,
                logMessage: $logMessage,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                status: 422,
            );
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        } catch (EntityException $exception) {
            $mapped = $this->formViewBuilder->mapEntityException($exception, $descriptors);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'create',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: null,
                selectedState: $selectedState,
                logMessage: $logMessage,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'create',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: null,
                selectedState: $selectedState,
                logMessage: $logMessage,
                dryRunPreview: $this->diffViewBuilder->buildDiffPreview(
                    'Create',
                    $diff['before'],
                    $diff['after'],
                    self::descriptorLabelMap($descriptors),
                ),
                status: 200,
            );
        }

        $createdEntity = is_array($result->data['entity'] ?? null) ? $result->data['entity'] : [];
        $createdId = is_string($createdEntity['id'] ?? null) ? $createdEntity['id'] : '';

        if ($createdId !== '') {
            return $this->responder->redirect(
                sprintf('/admin/content/%s/%s/%s/edit?status=created', rawurlencode($entityType), rawurlencode($bundle), rawurlencode($createdId)),
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s?status=created', rawurlencode($entityType), rawurlencode($bundle)),
        );
    }

    public function editForm(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $id = RequestHelper::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-edit-form');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);

        return $this->renderContentForm(
            request: $request,
            context: $context,
            mode: 'edit',
            entityType: $entityType,
            bundle: $bundle,
            bundleSchema: $bundleSchema,
            descriptors: $descriptors,
            fieldValues: $entity['fields'],
            isRawSubmission: false,
            entity: $entity,
            statusNotice: self::resolveStatusNotice($request->getQueryParams()),
        );
    }

    public function editSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $id = RequestHelper::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-edit-submit');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);

        $form = RequestHelper::extractFormData($request);
        $submittedFields = self::extractSubmittedFields($form, $descriptors);
        $logMessage = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        try {
            $coercedFields = $this->schemaFormMapper->coerceFullUpdateSubmission(
                descriptors: $descriptors,
                submitted: $submittedFields,
            );
        } catch (ValidationException $exception) {
            $mapped = $this->formViewBuilder->mapValidationException($exception, $descriptors);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: $entity,
                logMessage: $logMessage,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                status: 422,
            );
        }

        $opInput = [
            'id' => $id,
            'fields' => $coercedFields,
        ];
        if ($logMessage !== '') {
            $opInput['log_message'] = $logMessage;
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.update',
                input: $opInput,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: $entity,
                logMessage: $logMessage,
                permissionError: $exception->getMessage(),
                status: 403,
            );
        } catch (ValidationException $exception) {
            $mapped = $this->formViewBuilder->mapValidationException($exception, $descriptors);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: $entity,
                logMessage: $logMessage,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                status: 422,
            );
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        } catch (EntityException $exception) {
            $mapped = $this->formViewBuilder->mapEntityException($exception, $descriptors);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: $entity,
                logMessage: $logMessage,
                fieldErrors: $mapped['field_errors'],
                formErrors: $mapped['form_errors'],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: $entity,
                logMessage: $logMessage,
                dryRunPreview: $this->diffViewBuilder->buildDiffPreview(
                    'Update',
                    $diff['before'],
                    $diff['after'],
                    self::descriptorLabelMap($descriptors),
                ),
                status: 200,
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s/%s/edit?status=updated', rawurlencode($entityType), rawurlencode($bundle), rawurlencode($id)),
        );
    }

    public function transition(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $id = RequestHelper::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-transition');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $form = RequestHelper::extractFormData($request);
        $targetState = is_string($form['state'] ?? null) ? trim($form['state']) : '';
        $logMessage = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);
        $returnTo = is_string($form['return_to'] ?? null) ? trim($form['return_to']) : 'edit';

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);

        $opInput = [
            'id' => $id,
            'state' => $targetState,
        ];
        if ($logMessage !== '') {
            $opInput['log_message'] = $logMessage;
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.transition',
                input: $opInput,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                permissionError: $exception->getMessage(),
                status: 403,
            );
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        } catch (InvalidWorkflowTransitionException|ValidationException|EntityException $exception) {
            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                dryRunPreview: $this->diffViewBuilder->buildDiffPreview(
                    sprintf('Transition to %s', $targetState),
                    $diff['before'],
                    $diff['after'],
                    self::descriptorLabelMap($descriptors),
                ),
                status: 200,
            );
        }

        if ($returnTo === 'list') {
            $returnQuery = ContentBulkActionHelper::extractBulkReturnQuery($form);
            if ($returnQuery !== []) {
                $resolver = $this->referenceOptionResolver ?? new EntityReferenceOptionResolver($this->operationBus);
                $filterState = $this->listFilterResolver->resolve(
                    bundleSchema: $bundleSchema,
                    descriptors: $descriptors,
                    query: $returnQuery,
                    context: $context,
                    referenceOptionResolver: $resolver,
                    resolveReferenceOptions: false,
                );
                $rawReturnState = is_string($returnQuery['state'] ?? null) ? trim($returnQuery['state']) : '';
                $returnStateFilter = $rawReturnState !== '' ? WorkflowState::tryFrom($rawReturnState) : null;
                $returnLimit = ContentQueryHelper::parsePositiveInt($returnQuery['limit'] ?? null, self::DEFAULT_LIST_LIMIT, 1, self::MAX_LIST_LIMIT);
                $returnOffset = ContentQueryHelper::parseNonNegativeInt($returnQuery['offset'] ?? null, 0);
                $returnSort = ContentQueryHelper::parseSortParams($returnQuery);
                $basePath = sprintf('/admin/content/%s/%s', rawurlencode($entityType), rawurlencode($bundle));

                return $this->responder->redirect(
                    $filterState->buildListUrl(
                        basePath: $basePath,
                        state: $returnStateFilter?->value,
                        limit: $returnLimit,
                        offset: $returnOffset > 0 ? $returnOffset : null,
                        extraParams: ['status' => 'transitioned'],
                        sort: $returnSort['key'],
                        dir: $returnSort['dir'],
                    ),
                );
            }

            return $this->responder->redirect(
                sprintf('/admin/content/%s/%s?status=transitioned', rawurlencode($entityType), rawurlencode($bundle)),
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s/%s/edit?status=transitioned', rawurlencode($entityType), rawurlencode($bundle), rawurlencode($id)),
        );
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $id = RequestHelper::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-delete');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.delete',
                input: ['id' => $id],
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                permissionError: $exception->getMessage(),
                status: 403,
            );
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        } catch (ValidationException|EntityException $exception) {
            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                dryRunPreview: $this->diffViewBuilder->buildDiffPreview(
                    'Delete',
                    $diff['before'],
                    $diff['after'],
                    self::descriptorLabelMap($descriptors),
                ),
                status: 200,
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s?status=deleted', rawurlencode($entityType), rawurlencode($bundle)),
        );
    }

    public function revisions(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $id = RequestHelper::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-revisions');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $loadedRevisions = $this->loadEntityRevisions($request, $context, $id);
        if ($loadedRevisions instanceof ResponseInterface) {
            return $loadedRevisions;
        }

        return $this->renderRevisionsPage(
            request: $request,
            context: $context,
            entityType: $entityType,
            bundle: $bundle,
            bundleSchema: $bundleSchema,
            entity: $entity,
            rawRevisions: $loadedRevisions['revisions'],
            totalCount: $loadedRevisions['count'],
            statusNotice: self::resolveStatusNotice($request->getQueryParams()),
        );
    }

    public function restoreRevision(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = RequestHelper::routeParam($request, 'entity_type');
        $bundle = RequestHelper::routeParam($request, 'bundle');
        $id = RequestHelper::routeParam($request, 'id');
        $targetRevisionId = RequestHelper::routeParam($request, 'revision_id');
        $context = $this->createExecutionContext($request, 'admin-content-revision-restore');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $loadedRevisions = $this->loadEntityRevisions($request, $context, $id);
        if ($loadedRevisions instanceof ResponseInterface) {
            return $loadedRevisions;
        }

        $rawRevisions = $loadedRevisions['revisions'];
        $totalCount = $loadedRevisions['count'];

        $targetRevision = null;
        $targetRevisionNumber = 0;
        foreach ($rawRevisions as $index => $rawRevision) {
            if (!is_array($rawRevision)) {
                continue;
            }

            $revId = is_string($rawRevision['revision_id'] ?? null) ? $rawRevision['revision_id'] : '';
            if ($revId !== '' && $revId === $targetRevisionId) {
                $targetRevision = $rawRevision;
                $targetRevisionNumber = max(1, $totalCount - (int) $index);
                break;
            }
        }

        if ($targetRevision === null) {
            return $this->responder->error(
                $request,
                404,
                'Not Found',
                sprintf('Revision "%s" was not found for entity "%s".', $targetRevisionId, $id),
            );
        }

        if ($targetRevisionId === $entity['revision_id']) {
            if (!$this->queryHelper->canUpdateBundle($context->actor, $entityType, $bundle)) {
                return $this->renderForbidden($request, 'You do not have permission to update this content item.');
            }

            return $this->renderRevisionsPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                entity: $entity,
                rawRevisions: $rawRevisions,
                totalCount: $totalCount,
                restoreErrors: ['The selected revision is already the current revision.'],
                status: 422,
            );
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $fieldLabels = self::descriptorLabelMap($descriptors);
        $rawTargetFields = is_array($targetRevision['fields'] ?? null) ? $targetRevision['fields'] : [];
        $restoreFields = ContentQueryHelper::buildRestoreFieldsPayload($rawTargetFields, $entity['fields'], $descriptors);

        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);
        $submittedLog = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $logMessage = $submittedLog !== ''
            ? $submittedLog
            : sprintf('Restored from revision #%d', $targetRevisionNumber);

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.update',
                input: [
                    'id' => $id,
                    'fields' => $restoreFields,
                    'log_message' => $logMessage,
                ],
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        } catch (ValidationException|EntityException $exception) {
            return $this->renderRevisionsPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                entity: $entity,
                rawRevisions: $rawRevisions,
                totalCount: $totalCount,
                restoreErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff ?? $result->data['diff'] ?? null);
            $diffPreview = $this->diffViewBuilder->buildDiffPreview(
                sprintf('Restore revision #%d', $targetRevisionNumber),
                $diff['before'],
                $diff['after'],
                $fieldLabels,
            );

            return $this->renderRevisionsPage(
                request: $request,
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                bundleSchema: $bundleSchema,
                entity: $entity,
                rawRevisions: $rawRevisions,
                totalCount: $totalCount,
                restorePreview: [
                    'target_revision_id' => $targetRevisionId,
                    'target_revision_number' => $targetRevisionNumber,
                    'log_message' => $logMessage,
                    'restore_url' => sprintf(
                        '/admin/content/%s/%s/%s/revisions/%s/restore',
                        rawurlencode($entityType),
                        rawurlencode($bundle),
                        rawurlencode($id),
                        rawurlencode($targetRevisionId),
                    ),
                    'diff' => $diffPreview,
                ],
                status: 200,
            );
        }

        return $this->responder->redirect(
            sprintf(
                '/admin/content/%s/%s/%s/revisions?status=restored&restored_from=%d',
                rawurlencode($entityType),
                rawurlencode($bundle),
                rawurlencode($id),
                $targetRevisionNumber,
            ),
        );
    }

    /**
     * @return array{revisions: list<mixed>, count: int}|ResponseInterface
     */
    private function loadEntityRevisions(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $id,
    ): array|ResponseInterface {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.revisions',
                input: ['id' => $id],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        }

        $rawRevisions = is_array($result->data['revisions'] ?? null) ? array_values($result->data['revisions']) : [];
        $totalCount = is_int($result->data['count'] ?? null) ? $result->data['count'] : count($rawRevisions);

        return [
            'revisions' => $rawRevisions,
            'count' => $totalCount,
        ];
    }

    /**
     * @param array<string, mixed> $bundleSchema
     * @param array{
     *     id: string,
     *     title: string,
     *     entity_type: string,
     *     bundle: string,
     *     revision_id: string,
     *     state: string,
     *     created_at: string,
     *     updated_at: string,
     *     created_by: string,
     *     created_by_label: string,
     *     updated_by: string,
     *     updated_by_label: string,
     *     fields: array<string, mixed>,
     *     allowed_transitions: list<string>,
     *     preview_url: ?string,
     * } $entity
     * @param list<mixed> $rawRevisions
     * @param list<string> $restoreErrors
     * @param array<string, mixed>|null $restorePreview
     */
    private function renderRevisionsPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        array $bundleSchema,
        array $entity,
        array $rawRevisions,
        int $totalCount,
        ?string $statusNotice = null,
        array $restoreErrors = [],
        ?array $restorePreview = null,
        int $status = 200,
    ): ResponseInterface {
        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $fieldLabels = self::descriptorLabelMap($descriptors);
        $canUpdate = $this->queryHelper->canUpdateBundle($context->actor, $entityType, $bundle);

        $revisions = [];
        foreach ($rawRevisions as $index => $rawRevision) {
            if (!is_array($rawRevision)) {
                continue;
            }

            $revisionId = is_string($rawRevision['revision_id'] ?? null) ? $rawRevision['revision_id'] : '';
            $revisionNumber = max(1, $totalCount - (int) $index);
            $isCurrent = $revisionId !== '' && $revisionId === $entity['revision_id'];
            $state = is_string($rawRevision['state'] ?? null) ? $rawRevision['state'] : WorkflowState::Draft->value;
            $actorType = is_string($rawRevision['actor_type'] ?? null) ? $rawRevision['actor_type'] : ActorType::System->value;
            $actorId = is_string($rawRevision['actor_id'] ?? null) ? $rawRevision['actor_id'] : '';
            $rawFields = is_array($rawRevision['fields'] ?? null) ? $rawRevision['fields'] : [];

            $previousRaw = is_array($rawRevisions[$index + 1] ?? null) ? $rawRevisions[$index + 1] : null;
            $hasPredecessor = $previousRaw !== null;
            $previousFields = $hasPredecessor && is_array($previousRaw['fields'] ?? null) ? $previousRaw['fields'] : [];
            $previousState = $hasPredecessor && is_string($previousRaw['state'] ?? null) ? $previousRaw['state'] : null;

            $diffRows = $hasPredecessor
                ? $this->diffViewBuilder->buildRevisionFieldDiff($previousFields, $rawFields, $fieldLabels)
                : [];

            $formattedFields = [];
            foreach ($rawFields as $fieldName => $fieldValue) {
                $fieldKey = (string) $fieldName;
                $formattedFields[] = [
                    'name' => $fieldKey,
                    'label' => $fieldLabels[$fieldKey] ?? $fieldKey,
                    'value' => DiffViewBuilder::formatDisplayValue($fieldValue),
                ];
            }

            $revisions[] = [
                'revision_id' => $revisionId,
                'revision_number' => $revisionNumber,
                'is_current' => $isCurrent,
                'can_restore' => $canUpdate && !$isCurrent && $revisionId !== '',
                'restore_url' => sprintf(
                    '/admin/content/%s/%s/%s/revisions/%s/restore',
                    rawurlencode($entityType),
                    rawurlencode($bundle),
                    rawurlencode($entity['id']),
                    rawurlencode($revisionId),
                ),
                'state' => $state,
                'previous_state' => $previousState,
                'has_predecessor' => $hasPredecessor,
                'diff_rows' => $diffRows,
                'actor_type' => $actorType,
                'actor_badge_label' => AdminPresenter::actorTypeLabel($actorType),
                'actor_id' => $actorId,
                'actor_display_name' => $this->resolveActorLabel($actorId, $actorType),
                'log_message' => is_string($rawRevision['log_message'] ?? null) ? $rawRevision['log_message'] : '',
                'created_at' => is_string($rawRevision['created_at'] ?? null) ? $rawRevision['created_at'] : '',
                'fields' => $formattedFields,
            ];
        }

        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

        $bundleUrl = sprintf('/admin/content/%s/%s', rawurlencode($entityType), rawurlencode($bundle));
        $entityEditUrl = sprintf('%s/%s/edit', $bundleUrl, rawurlencode($entity['id']));

        return $this->responder->renderPage(
            request: $request,
            template: 'content/revisions.html.twig',
            pageTitle: sprintf('Revisions — %s', $entity['title']),
            context: [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'bundle_title' => $bundleTitle,
                'entity' => $entity,
                'revisions' => $revisions,
                'revision_count' => $totalCount,
                'can_update' => $canUpdate,
                'status_notice' => $statusNotice,
                'restore_errors' => $restoreErrors,
                'restore_preview' => $restorePreview,
            ],
            status: $status,
            breadcrumbs: [
                ['label' => 'Content', 'href' => '/admin/content'],
                ['label' => $bundleTitle, 'href' => $bundleUrl],
                ['label' => $entity['title'], 'href' => $entityEditUrl],
                ['label' => 'Revisions'],
            ],
        );
    }

    /**
     * @param array<string, mixed> $bundleSchema
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed> $fieldValues
     * @param array{
     *     id: string,
     *     title: string,
     *     entity_type: string,
     *     bundle: string,
     *     revision_id: string,
     *     state: string,
     *     created_at: string,
     *     updated_at: string,
     *     created_by: string,
     *     created_by_label: string,
     *     updated_by: string,
     *     updated_by_label: string,
     *     fields: array<string, mixed>,
     *     allowed_transitions: list<string>,
     * }|null $entity
     * @param array<string, list<string>> $fieldErrors
     * @param list<string> $formErrors
     * @param array<string, mixed>|null $dryRunPreview
     */
    private function renderContentForm(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $mode,
        string $entityType,
        string $bundle,
        array $bundleSchema,
        array $descriptors,
        array $fieldValues,
        bool $isRawSubmission,
        ?array $entity,
        string $selectedState = '',
        string $logMessage = '',
        array $fieldErrors = [],
        array $formErrors = [],
        ?string $permissionError = null,
        ?array $dryRunPreview = null,
        ?string $statusNotice = null,
        int $status = 200,
    ): ResponseInterface {
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);
        $resolver = $this->referenceOptionResolver ?? new EntityReferenceOptionResolver($this->operationBus);
        $referenceOptions = $resolver->resolveForDescriptors($descriptors, $context);

        $fieldViews = $this->formViewBuilder->buildFieldViews(
            descriptors: $descriptors,
            values: $fieldValues,
            fieldErrors: $fieldErrors,
            isRawSubmission: $isRawSubmission,
            referenceOptions: $referenceOptions,
            labelTemplate: self::bundleLabelTemplate($bundleSchema),
            autoSlug: $mode === 'create',
        );

        $pageTitle = $mode === 'edit' && $entity !== null
            ? sprintf('Edit %s — %s', $bundleTitle, $entity['title'])
            : sprintf('Create %s', $bundleTitle);

        $actionUrl = $mode === 'edit' && $entity !== null
            ? sprintf('/admin/content/%s/%s/%s/edit', rawurlencode($entityType), rawurlencode($bundle), rawurlencode($entity['id']))
            : sprintf('/admin/content/%s/%s/create', rawurlencode($entityType), rawurlencode($bundle));

        $bundleDefaultState = $this->queryHelper->resolveBundleDefaultState($entityType, $bundle, $bundleSchema);
        $workflowStateLabels = [];
        foreach (WorkflowState::values() as $wfState) {
            $workflowStateLabels[$wfState] = AdminPresenter::workflowStateLabel($wfState);
        }

        $transitionActions = [];
        $incomingReferences = null;
        $entityRevisionNumber = null;
        $entityStateLabel = null;

        if ($mode === 'edit' && $entity !== null) {
            $entityStateLabel = AdminPresenter::workflowStateLabel($entity['state']);
            foreach ($entity['allowed_transitions'] as $targetState) {
                $transitionActions[] = [
                    'state' => $targetState,
                    'label' => AdminPresenter::workflowTransitionVerb($targetState),
                    'is_primary' => $targetState === WorkflowState::Published->value,
                    'requires_confirm' => $entity['state'] === WorkflowState::Published->value && $targetState !== WorkflowState::Published->value,
                ];
            }

            $incomingReferences = $this->queryHelper->loadIncomingReferences($entity['id'], $context);
            $entityRevisionNumber = $this->queryHelper->resolveCurrentRevisionNumber($entity['id'], $entity['revision_id'], $context);
        }

        $bundleUrl = sprintf('/admin/content/%s/%s', rawurlencode($entityType), rawurlencode($bundle));

        return $this->responder->renderPage(
            request: $request,
            template: 'content/form.html.twig',
            pageTitle: $pageTitle,
            context: [
                'mode' => $mode,
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'bundle_title' => $bundleTitle,
                'bundle_default_state' => $bundleDefaultState->value,
                'bundle_default_state_label' => AdminPresenter::workflowStateLabel($bundleDefaultState->value),
                'action_url' => $actionUrl,
                'fields' => $fieldViews,
                'entity' => $entity,
                'entity_state_label' => $entityStateLabel,
                'entity_revision_number' => $entityRevisionNumber,
                'transition_actions' => $transitionActions,
                'incoming_references' => $incomingReferences,
                'selected_state' => $selectedState,
                'log_message' => $logMessage,
                'workflow_states' => WorkflowState::values(),
                'workflow_state_labels' => $workflowStateLabels,
                'form_errors' => $formErrors,
                'permission_error' => $permissionError,
                'dry_run_preview' => $dryRunPreview,
                'status_notice' => $statusNotice,
            ],
            status: $status,
            breadcrumbs: [
                ['label' => 'Content', 'href' => '/admin/content'],
                ['label' => $bundleTitle, 'href' => $bundleUrl],
                ['label' => $mode === 'edit' && $entity !== null ? $entity['title'] : 'Create'],
            ],
        );
    }

    /**
     * @param array<string, mixed> $bundleSchema
     *
     * @return list<FormFieldDescriptor>
     */
    private function mapBundleFields(array $bundleSchema, string $entityType, string $bundle): array
    {
        if ($this->schemaRegistry === null) {
            return $this->schemaFormMapper->mapFields($bundleSchema);
        }

        return $this->schemaFormMapper->mapFields(
            bundleSchema: $bundleSchema,
            instances: $this->schemaRegistry->listFieldInstances($entityType, $bundle),
            storages: $this->schemaRegistry->listFieldStorages($entityType),
        );
    }

    /**
     * @return array<string, mixed>|ResponseInterface
     */
    private function loadBundleSchema(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $entityType,
        string $bundle,
    ): array|ResponseInterface {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (EntityNotFoundException|ValidationException|EntityException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        }

        $schema = $result->data['schema'] ?? null;
        if (!is_array($schema)) {
            return $this->responder->error($request, 404, 'Not Found', sprintf('Bundle "%s.%s" was not found.', $entityType, $bundle));
        }

        /** @var array<string, mixed> $typedSchema */
        $typedSchema = $schema;

        return $typedSchema;
    }

    /**
     * @return array{
     *     id: string,
     *     title: string,
     *     entity_type: string,
     *     bundle: string,
     *     revision_id: string,
     *     state: string,
     *     created_at: string,
     *     updated_at: string,
     *     created_by: string,
     *     created_by_label: string,
     *     updated_by: string,
     *     updated_by_label: string,
     *     fields: array<string, mixed>,
     *     allowed_transitions: list<string>,
     *     preview_url: ?string,
     * }|ResponseInterface
     */
    private function loadEntityForBundle(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        string $id,
    ): array|ResponseInterface {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.get',
                input: ['id' => $id],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (EntityNotFoundException|ValidationException|EntityException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        }

        $raw = is_array($result->data['entity'] ?? null) ? $result->data['entity'] : null;
        if ($raw === null) {
            return $this->responder->error($request, 404, 'Not Found', sprintf('Entity "%s" was not found.', $id));
        }

        $actualEntityType = is_string($raw['entity_type'] ?? null) ? $raw['entity_type'] : '';
        $actualBundle = is_string($raw['bundle'] ?? null) ? $raw['bundle'] : '';

        if ($actualEntityType !== $entityType || $actualBundle !== $bundle) {
            return $this->responder->error(
                $request,
                404,
                'Not Found',
                sprintf('Entity "%s" does not belong to bundle "%s.%s".', $id, $entityType, $bundle),
            );
        }

        $rawFields = is_array($raw['fields'] ?? null) ? $raw['fields'] : [];
        /** @var array<string, mixed> $fields */
        $fields = [];
        foreach ($rawFields as $fieldKey => $fieldValue) {
            $fields[(string) $fieldKey] = $fieldValue;
        }

        $resolvedId = is_string($raw['id'] ?? null) ? $raw['id'] : $id;
        $stateValue = is_string($raw['state'] ?? null) ? $raw['state'] : WorkflowState::Draft->value;
        $createdBy = is_string($raw['created_by'] ?? null) ? $raw['created_by'] : '';
        $updatedBy = is_string($raw['updated_by'] ?? null) ? $raw['updated_by'] : '';

        return [
            'id' => $resolvedId,
            'title' => AdminPresenter::resolveEntityDisplayLabel($raw, $fields, $resolvedId),
            'entity_type' => $actualEntityType,
            'bundle' => $actualBundle,
            'revision_id' => is_string($raw['revision_id'] ?? null) ? $raw['revision_id'] : '',
            'state' => $stateValue,
            'created_at' => is_string($raw['created_at'] ?? null) ? $raw['created_at'] : '',
            'updated_at' => is_string($raw['updated_at'] ?? null) ? $raw['updated_at'] : '',
            'created_by' => $createdBy,
            'created_by_label' => $this->resolveActorLabel($createdBy),
            'updated_by' => $updatedBy,
            'updated_by_label' => $this->resolveActorLabel($updatedBy),
            'fields' => $fields,
            'allowed_transitions' => self::allowedTransitionsFor($stateValue),
            'preview_url' => $this->resolvePreviewUrl($actualEntityType, $actualBundle, $resolvedId, $fields, $stateValue),
        ];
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
     * @param array<array-key, mixed> $form
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array<string, mixed>
     */
    private static function extractSubmittedFields(array $form, array $descriptors): array
    {
        if (isset($form['fields']) && is_array($form['fields'])) {
            return DiffViewBuilder::normalizeStringKeyedArray($form['fields']);
        }

        $submitted = [];
        foreach ($descriptors as $descriptor) {
            if (array_key_exists($descriptor->name, $form)) {
                $submitted[$descriptor->name] = $form[$descriptor->name];
            }
        }

        return $submitted;
    }

    /**
     * @param array<string, mixed> $bundleSchema
     */
    private static function bundleTitle(array $bundleSchema, string $fallback): string
    {
        $title = $bundleSchema['title'] ?? null;

        return is_string($title) && trim($title) !== '' ? $title : $fallback;
    }

    /**
     * @param array<string, mixed> $bundleSchema
     */
    private static function bundleLabelTemplate(array $bundleSchema): ?string
    {
        $template = $bundleSchema['x-phrame-label-template'] ?? null;

        return is_string($template) && trim($template) !== '' ? $template : null;
    }

    private function resolveActorLabel(string $actorId, ?string $actorType = null): string
    {
        return $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolve($actorId, $actorType)
            : $actorId;
    }

    /**
     * @return list<string>
     */
    private static function allowedTransitionsFor(string $stateValue): array
    {
        $state = WorkflowState::tryFrom($stateValue);
        if ($state === null) {
            return [];
        }

        return array_map(
            static fn(WorkflowState $target): string => $target->value,
            $state->allowedTransitions(),
        );
    }

    /**
     * @param array<string, mixed> $bundleSchema
     * @param array<array-key, mixed> $query
     * @param list<string> $bulkErrors
     */
    private function renderListPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        array $bundleSchema,
        array $query,
        ?string $statusNotice = null,
        array $bulkErrors = [],
        int $status = 200,
    ): ResponseInterface {
        $rawState = is_string($query['state'] ?? null) ? trim($query['state']) : '';
        $stateFilter = $rawState !== '' ? WorkflowState::tryFrom($rawState) : null;

        $limit = ContentQueryHelper::parsePositiveInt($query['limit'] ?? null, self::DEFAULT_LIST_LIMIT, 1, self::MAX_LIST_LIMIT);
        $offset = ContentQueryHelper::parseNonNegativeInt($query['offset'] ?? null, 0);
        $sortSpec = ContentQueryHelper::parseSortParams($query);
        $sortKey = $sortSpec['key'];
        $sortDir = $sortSpec['dir'];

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $resolver = $this->referenceOptionResolver ?? new EntityReferenceOptionResolver($this->operationBus);
        $filterState = $this->listFilterResolver->resolve($bundleSchema, $descriptors, $query, $context, $resolver);

        $listInput = [
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'sort' => ContentQueryHelper::buildEntitySortClauses($sortKey, $sortDir, $filterState->searchFieldName),
            'limit' => $limit,
            'offset' => $offset,
        ];
        if ($stateFilter !== null) {
            $listInput['state'] = $stateFilter->value;
        }
        if ($filterState->entityListFilters !== []) {
            $listInput['filters'] = $filterState->entityListFilters;
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.list',
                input: $listInput,
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (EntityNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Not Found', $exception->getMessage());
        }

        $total = is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;
        $rawItems = is_array($result->data['items'] ?? null) ? $result->data['items'] : [];

        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $id = is_string($rawItem['id'] ?? null) ? $rawItem['id'] : '';
            $fields = is_array($rawItem['fields'] ?? null) ? $rawItem['fields'] : [];
            $stateValue = is_string($rawItem['state'] ?? null) ? $rawItem['state'] : WorkflowState::Draft->value;
            $updatedBy = is_string($rawItem['updated_by'] ?? null) ? $rawItem['updated_by'] : '';

            $normalizedFields = [];
            foreach ($fields as $fieldKey => $fieldValue) {
                $normalizedFields[(string) $fieldKey] = $fieldValue;
            }

            $items[] = [
                'id' => $id,
                'title' => AdminPresenter::resolveEntityDisplayLabel($rawItem, $fields, $id),
                'state' => $stateValue,
                'revision_id' => is_string($rawItem['revision_id'] ?? null) ? $rawItem['revision_id'] : '',
                'updated_at' => is_string($rawItem['updated_at'] ?? null) ? $rawItem['updated_at'] : '',
                'updated_by' => $updatedBy,
                'updated_by_label' => $this->resolveActorLabel($updatedBy),
                'allowed_transitions' => self::allowedTransitionsFor($stateValue),
                'preview_url' => $this->resolvePreviewUrl($entityType, $bundle, $id, $normalizedFields, $stateValue),
            ];
        }

        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);
        $basePath = sprintf('/admin/content/%s/%s', rawurlencode($entityType), rawurlencode($bundle));

        $stateCounts = $this->queryHelper->resolveStateTabCounts(
            entityType: $entityType,
            bundle: $bundle,
            entityListFilters: $filterState->entityListFilters,
            activeStateFilter: $stateFilter,
            activeTotal: $total,
            context: $context,
        );

        $stateTabs = [
            [
                'label' => sprintf('All (%d)', $stateCounts['all']),
                'count' => $stateCounts['all'],
                'active' => $stateFilter === null,
                'url' => $filterState->buildListUrl($basePath, null, $limit, null, [], $sortKey, $sortDir),
            ],
        ];
        foreach (WorkflowState::values() as $wfState) {
            $count = $stateCounts[$wfState] ?? 0;
            $stateTabs[] = [
                'label' => sprintf('%s (%d)', AdminPresenter::workflowStateLabel($wfState), $count),
                'count' => $count,
                'active' => $stateFilter?->value === $wfState,
                'url' => $filterState->buildListUrl($basePath, $wfState, $limit, null, [], $sortKey, $sortDir),
            ];
        }

        $sortColumns = [];
        foreach (['title', 'state', 'updated'] as $columnKey) {
            $isActive = $sortKey === $columnKey;
            $nextDir = $isActive
                ? ($sortDir === 'asc' ? 'desc' : 'asc')
                : ($columnKey === self::DEFAULT_SORT ? 'desc' : 'asc');

            $sortColumns[$columnKey] = [
                'active' => $isActive,
                'direction' => $isActive ? $sortDir : null,
                'aria_sort' => $isActive ? ($sortDir === 'asc' ? 'ascending' : 'descending') : 'none',
                'url' => $filterState->buildListUrl($basePath, $stateFilter?->value, $limit, null, [], $columnKey, $nextDir),
            ];
        }

        $hasPrev = $offset > 0;
        $prevOffset = max(0, $offset - $limit);
        $hasNext = ($offset + count($items)) < $total;
        $nextOffset = $offset + $limit;
        $totalPages = max(1, (int) ceil($total / $limit));
        $currentPage = min($totalPages, (int) floor($offset / $limit) + 1);

        return $this->responder->renderPage(
            request: $request,
            template: 'content/list.html.twig',
            pageTitle: $bundleTitle,
            context: [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'bundle_title' => $bundleTitle,
                'items' => $items,
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'sort' => $sortKey,
                'sort_dir' => $sortDir,
                'sort_columns' => $sortColumns,
                'per_page_options' => self::PER_PAGE_OPTIONS,
                'state_filter' => $stateFilter?->value,
                'state_tabs' => $stateTabs,
                'workflow_states' => WorkflowState::values(),
                'search_field' => $filterState->searchFieldName !== null && $filterState->searchFieldLabel !== null
                    ? [
                        'name' => $filterState->searchFieldName,
                        'label' => $filterState->searchFieldLabel,
                    ]
                    : null,
                'search_query' => $filterState->searchQuery,
                'field_filters' => $filterState->fieldFilters,
                'active_query_filters' => $filterState->activeQueryFilters,
                'has_filter_controls' => $filterState->hasFilterControls(),
                'has_active_filters' => $filterState->hasActiveFilters($stateFilter),
                'clear_filters_url' => $basePath,
                'bulk_action_url' => $basePath . '/bulk',
                'max_bulk_ids' => self::MAX_BULK_IDS,
                'status_notice' => $statusNotice,
                'bulk_errors' => $bulkErrors,
                'pagination' => [
                    'has_prev' => $hasPrev,
                    'prev_offset' => $prevOffset,
                    'prev_url' => $filterState->buildListUrl($basePath, $stateFilter?->value, $limit, $prevOffset, [], $sortKey, $sortDir),
                    'has_next' => $hasNext,
                    'next_offset' => $nextOffset,
                    'next_url' => $filterState->buildListUrl($basePath, $stateFilter?->value, $limit, $nextOffset, [], $sortKey, $sortDir),
                    'showing_from' => $items === [] ? 0 : $offset + 1,
                    'showing_to' => $items === [] ? 0 : min($total, $offset + count($items)),
                    'current_page' => $currentPage,
                    'total_pages' => $totalPages,
                ],
            ],
            status: $status,
            breadcrumbs: [
                ['label' => 'Content', 'href' => '/admin/content'],
                ['label' => $bundleTitle],
            ],
        );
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

        if ($status === 'bulk_transitioned') {
            $rawState = $query['bulk_state'] ?? null;
            $targetState = is_string($rawState) ? WorkflowState::tryFrom($rawState) : null;
            if ($targetState === null) {
                return null;
            }

            $ok = ContentQueryHelper::parseNonNegativeInt($query['bulk_ok'] ?? null, 0);
            $skipped = ContentQueryHelper::parseNonNegativeInt($query['bulk_skipped'] ?? null, 0);

            return ContentBulkActionHelper::formatBulkSummary(['type' => 'transition', 'state' => $targetState], $ok, $skipped);
        }

        if ($status === 'bulk_deleted') {
            $ok = ContentQueryHelper::parseNonNegativeInt($query['bulk_ok'] ?? null, 0);

            return ContentBulkActionHelper::formatBulkSummary(['type' => 'delete'], $ok, 0);
        }

        if ($status === 'restored') {
            $restoredFrom = ContentQueryHelper::parseNonNegativeInt($query['restored_from'] ?? null, 0);
            if ($restoredFrom > 0) {
                return sprintf('Restored from revision #%d (new revision saved).', $restoredFrom);
            }
        }

        return self::STATUS_NOTICES[$status] ?? null;
    }

    /**
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array<string, string>
     */
    private static function descriptorLabelMap(array $descriptors): array
    {
        $map = [];
        foreach ($descriptors as $descriptor) {
            $map[$descriptor->name] = $descriptor->label;
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function resolvePreviewUrl(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string {
        if ($this->entityUrlResolver === null) {
            return null;
        }

        return SafeUrlValidator::sanitizeUrl(
            $this->entityUrlResolver->resolve($entityType, $bundle, $id, $fields, $state),
        );
    }
}
