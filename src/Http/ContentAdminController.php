<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Form\EntityReferenceOptionResolver;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\FormViewBuilder;
use PhrameCms\Admin\Form\SchemaFormMapper;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ContentAdminController
{
    public const int DEFAULT_LIST_LIMIT = 20;
    public const int MAX_LIST_LIMIT = 500;

    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'created' => 'Content item created successfully.',
        'updated' => 'Content item updated (new revision saved).',
        'transitioned' => 'Workflow state updated successfully.',
        'deleted' => 'Content item deleted permanently.',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private SchemaFormMapper $schemaFormMapper,
        private AdminResponder $responder,
        private FormViewBuilder $formViewBuilder = new FormViewBuilder(),
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
        private ?EntityReferenceOptionResolver $referenceOptionResolver = null,
    ) {}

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
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-list');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $query = $request->getQueryParams();
        $rawState = is_string($query['state'] ?? null) ? trim($query['state']) : '';
        $stateFilter = $rawState !== '' ? WorkflowState::tryFrom($rawState) : null;

        $limit = self::parsePositiveInt($query['limit'] ?? null, self::DEFAULT_LIST_LIMIT, 1, self::MAX_LIST_LIMIT);
        $offset = self::parseNonNegativeInt($query['offset'] ?? null, 0);

        $listInput = [
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'sort' => [
                ['field' => 'updated_at', 'direction' => 'desc'],
            ],
            'limit' => $limit,
            'offset' => $offset,
        ];
        if ($stateFilter !== null) {
            $listInput['state'] = $stateFilter->value;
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
            $updatedBy = is_string($rawItem['updatedBy'] ?? null) ? $rawItem['updatedBy'] : '';

            $items[] = [
                'id' => $id,
                'title' => self::resolveEntityDisplayLabel($rawItem, $fields, $id),
                'state' => $stateValue,
                'revision_id' => is_string($rawItem['revisionId'] ?? null) ? $rawItem['revisionId'] : '',
                'updated_at' => is_string($rawItem['updatedAt'] ?? null) ? $rawItem['updatedAt'] : '',
                'updated_by' => $updatedBy,
                'updated_by_label' => $this->resolveActorLabel($updatedBy),
                'allowed_transitions' => self::allowedTransitionsFor($stateValue),
            ];
        }

        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);
        $hasPrev = $offset > 0;
        $prevOffset = max(0, $offset - $limit);
        $hasNext = ($offset + count($items)) < $total;
        $nextOffset = $offset + $limit;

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
                'state_filter' => $stateFilter?->value,
                'workflow_states' => WorkflowState::values(),
                'status_notice' => self::resolveStatusNotice($query),
                'pagination' => [
                    'has_prev' => $hasPrev,
                    'prev_offset' => $prevOffset,
                    'has_next' => $hasNext,
                    'next_offset' => $nextOffset,
                    'showing_from' => $items === [] ? 0 : $offset + 1,
                    'showing_to' => $offset + count($items),
                ],
            ],
        );
    }

    public function createForm(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-create-form');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

        return $this->renderContentForm(
            request: $request,
            context: $context,
            mode: 'create',
            entityType: $entityType,
            bundle: $bundle,
            bundleTitle: $bundleTitle,
            descriptors: $descriptors,
            fieldValues: [],
            isRawSubmission: false,
            entity: null,
        );
    }

    public function createSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $context = $this->createExecutionContext($request, 'admin-content-create-submit');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

        $form = self::extractFormData($request);
        $submittedFields = self::extractSubmittedFields($form, $descriptors);
        $selectedState = is_string($form['state'] ?? null) ? trim($form['state']) : '';
        $logMessage = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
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
            $diff = self::extractDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'create',
                entityType: $entityType,
                bundle: $bundle,
                bundleTitle: $bundleTitle,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: null,
                selectedState: $selectedState,
                logMessage: $logMessage,
                dryRunPreview: $this->formViewBuilder->buildDiffPreview('Create', $diff['before'], $diff['after']),
                status: 200,
            );
        }

        $createdEntity = is_array($result->data['entity'] ?? null) ? $result->data['entity'] : [];
        $createdId = is_string($createdEntity['id'] ?? null) ? $createdEntity['id'] : '';

        if ($createdId !== '') {
            return $this->responder->redirect(
                sprintf('/admin/content/%s/%s/%s/edit?status=created', $entityType, $bundle, rawurlencode($createdId)),
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s?status=created', $entityType, $bundle),
        );
    }

    public function editForm(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $id = self::routeParam($request, 'id');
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
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

        return $this->renderContentForm(
            request: $request,
            context: $context,
            mode: 'edit',
            entityType: $entityType,
            bundle: $bundle,
            bundleTitle: $bundleTitle,
            descriptors: $descriptors,
            fieldValues: $entity['fields'],
            isRawSubmission: false,
            entity: $entity,
            statusNotice: self::resolveStatusNotice($request->getQueryParams()),
        );
    }

    public function editSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $id = self::routeParam($request, 'id');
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
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

        $form = self::extractFormData($request);
        $submittedFields = self::extractSubmittedFields($form, $descriptors);
        $logMessage = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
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
            $diff = self::extractDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleTitle: $bundleTitle,
                descriptors: $descriptors,
                fieldValues: $submittedFields,
                isRawSubmission: true,
                entity: $entity,
                logMessage: $logMessage,
                dryRunPreview: $this->formViewBuilder->buildDiffPreview('Update', $diff['before'], $diff['after']),
                status: 200,
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s/%s/edit?status=updated', $entityType, $bundle, rawurlencode($id)),
        );
    }

    public function transition(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $id = self::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-transition');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $form = self::extractFormData($request);
        $targetState = is_string($form['state'] ?? null) ? trim($form['state']) : '';
        $logMessage = is_string($form['log_message'] ?? null) ? trim($form['log_message']) : '';
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);
        $returnTo = is_string($form['return_to'] ?? null) ? trim($form['return_to']) : 'edit';

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleTitle: $bundleTitle,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                dryRunPreview: $this->formViewBuilder->buildDiffPreview(
                    sprintf('Transition to %s', $targetState),
                    $diff['before'],
                    $diff['after'],
                ),
                status: 200,
            );
        }

        if ($returnTo === 'list') {
            return $this->responder->redirect(
                sprintf('/admin/content/%s/%s?status=transitioned', $entityType, $bundle),
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s/%s/edit?status=transitioned', $entityType, $bundle, rawurlencode($id)),
        );
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $id = self::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-delete');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $descriptors = $this->mapBundleFields($bundleSchema, $entityType, $bundle);
        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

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
                bundleTitle: $bundleTitle,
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
                bundleTitle: $bundleTitle,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractDiffArrays($result->diff ?? $result->data['diff'] ?? null);

            return $this->renderContentForm(
                request: $request,
                context: $context,
                mode: 'edit',
                entityType: $entityType,
                bundle: $bundle,
                bundleTitle: $bundleTitle,
                descriptors: $descriptors,
                fieldValues: $entity['fields'],
                isRawSubmission: false,
                entity: $entity,
                dryRunPreview: $this->formViewBuilder->buildDiffPreview('Delete', $diff['before'], $diff['after']),
                status: 200,
            );
        }

        return $this->responder->redirect(
            sprintf('/admin/content/%s/%s?status=deleted', $entityType, $bundle),
        );
    }

    public function revisions(ServerRequestInterface $request): ResponseInterface
    {
        $entityType = self::routeParam($request, 'entity_type');
        $bundle = self::routeParam($request, 'bundle');
        $id = self::routeParam($request, 'id');
        $context = $this->createExecutionContext($request, 'admin-content-revisions');

        $bundleSchema = $this->loadBundleSchema($request, $context, $entityType, $bundle);
        if ($bundleSchema instanceof ResponseInterface) {
            return $bundleSchema;
        }

        $entity = $this->loadEntityForBundle($request, $context, $entityType, $bundle, $id);
        if ($entity instanceof ResponseInterface) {
            return $entity;
        }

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

        $rawRevisions = is_array($result->data['revisions'] ?? null) ? $result->data['revisions'] : [];
        $totalCount = is_int($result->data['count'] ?? null) ? $result->data['count'] : count($rawRevisions);

        $revisions = [];
        foreach ($rawRevisions as $index => $rawRevision) {
            if (!is_array($rawRevision)) {
                continue;
            }

            $revisionId = is_string($rawRevision['revisionId'] ?? null) ? $rawRevision['revisionId'] : '';
            $actorType = is_string($rawRevision['actorType'] ?? null) ? $rawRevision['actorType'] : ActorType::System->value;
            $actorId = is_string($rawRevision['actorId'] ?? null) ? $rawRevision['actorId'] : '';
            $rawFields = is_array($rawRevision['fields'] ?? null) ? $rawRevision['fields'] : [];

            $formattedFields = [];
            foreach ($rawFields as $fieldName => $fieldValue) {
                $formattedFields[] = [
                    'name' => (string) $fieldName,
                    'value' => FormViewBuilder::formatDisplayValue($fieldValue),
                ];
            }

            $revisions[] = [
                'revision_id' => $revisionId,
                'revision_number' => max(1, $totalCount - (int) $index),
                'is_current' => $revisionId !== '' && $revisionId === $entity['revision_id'],
                'state' => is_string($rawRevision['state'] ?? null) ? $rawRevision['state'] : WorkflowState::Draft->value,
                'actor_type' => $actorType,
                'actor_badge_label' => self::actorBadgeLabel($actorType),
                'actor_id' => $actorId,
                'actor_display_name' => $this->resolveActorLabel($actorId, $actorType),
                'log_message' => is_string($rawRevision['logMessage'] ?? null) ? $rawRevision['logMessage'] : '',
                'created_at' => is_string($rawRevision['createdAt'] ?? null) ? $rawRevision['createdAt'] : '',
                'fields' => $formattedFields,
            ];
        }

        $bundleTitle = self::bundleTitle($bundleSchema, $bundle);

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
            ],
        );
    }

    /**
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
        string $bundleTitle,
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
        $resolver = $this->referenceOptionResolver ?? new EntityReferenceOptionResolver($this->operationBus);
        $referenceOptions = $resolver->resolveForDescriptors($descriptors, $context);

        $fieldViews = $this->formViewBuilder->buildFieldViews(
            descriptors: $descriptors,
            values: $fieldValues,
            fieldErrors: $fieldErrors,
            isRawSubmission: $isRawSubmission,
            referenceOptions: $referenceOptions,
        );

        $pageTitle = $mode === 'edit' && $entity !== null
            ? sprintf('Edit %s — %s', $bundleTitle, $entity['title'])
            : sprintf('Create %s', $bundleTitle);

        $actionUrl = $mode === 'edit' && $entity !== null
            ? sprintf('/admin/content/%s/%s/%s/edit', $entityType, $bundle, rawurlencode($entity['id']))
            : sprintf('/admin/content/%s/%s/create', $entityType, $bundle);

        return $this->responder->renderPage(
            request: $request,
            template: 'content/form.html.twig',
            pageTitle: $pageTitle,
            context: [
                'mode' => $mode,
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'bundle_title' => $bundleTitle,
                'action_url' => $actionUrl,
                'fields' => $fieldViews,
                'entity' => $entity,
                'selected_state' => $selectedState,
                'log_message' => $logMessage,
                'workflow_states' => WorkflowState::values(),
                'form_errors' => $formErrors,
                'permission_error' => $permissionError,
                'dry_run_preview' => $dryRunPreview,
                'status_notice' => $statusNotice,
            ],
            status: $status,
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

        $actualEntityType = is_string($raw['entityType'] ?? null) ? $raw['entityType'] : '';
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
        $createdBy = is_string($raw['createdBy'] ?? null) ? $raw['createdBy'] : '';
        $updatedBy = is_string($raw['updatedBy'] ?? null) ? $raw['updatedBy'] : '';

        return [
            'id' => $resolvedId,
            'title' => self::resolveEntityDisplayLabel($raw, $fields, $resolvedId),
            'entity_type' => $actualEntityType,
            'bundle' => $actualBundle,
            'revision_id' => is_string($raw['revisionId'] ?? null) ? $raw['revisionId'] : '',
            'state' => $stateValue,
            'created_at' => is_string($raw['createdAt'] ?? null) ? $raw['createdAt'] : '',
            'updated_at' => is_string($raw['updatedAt'] ?? null) ? $raw['updatedAt'] : '',
            'created_by' => $createdBy,
            'created_by_label' => $this->resolveActorLabel($createdBy),
            'updated_by' => $updatedBy,
            'updated_by_label' => $this->resolveActorLabel($updatedBy),
            'fields' => $fields,
            'allowed_transitions' => self::allowedTransitionsFor($stateValue),
        ];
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
            throw new AdminException('Authenticated actor is required to access content administration.');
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

    private static function routeParam(ServerRequestInterface $request, string $key): string
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        if (!is_array($params)) {
            return '';
        }

        $value = $params[$key] ?? null;

        return is_string($value) ? $value : '';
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
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array<string, mixed>
     */
    private static function extractSubmittedFields(array $form, array $descriptors): array
    {
        if (isset($form['fields']) && is_array($form['fields'])) {
            $normalized = [];
            foreach ($form['fields'] as $key => $value) {
                $normalized[(string) $key] = $value;
            }

            return $normalized;
        }

        $submitted = [];
        foreach ($descriptors as $descriptor) {
            if (array_key_exists($descriptor->name, $form)) {
                $submitted[$descriptor->name] = $form[$descriptor->name];
            }
        }

        return $submitted;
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
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null}
     */
    private static function extractDiffArrays(mixed $rawDiff): array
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

    /**
     * @param array<string, mixed> $bundleSchema
     */
    private static function bundleTitle(array $bundleSchema, string $fallback): string
    {
        $title = $bundleSchema['title'] ?? null;

        return is_string($title) && trim($title) !== '' ? $title : $fallback;
    }

    /**
     * @param array<array-key, mixed> $rawEntity
     * @param array<array-key, mixed> $fields
     */
    private static function resolveEntityDisplayLabel(array $rawEntity, array $fields, string $fallback): string
    {
        $displayLabel = $rawEntity['displayLabel'] ?? null;
        if (is_string($displayLabel) && trim($displayLabel) !== '') {
            return $displayLabel;
        }

        return self::extractDisplayTitle($fields, $fallback);
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function extractDisplayTitle(array $fields, string $fallback): string
    {
        foreach (['title', 'name', 'label', 'slug'] as $candidate) {
            $value = $fields[$candidate] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return $fallback;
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

    private static function actorBadgeLabel(string $actorType): string
    {
        return match ($actorType) {
            ActorType::Human->value => 'Human',
            ActorType::Agent->value => 'AI Agent',
            default => 'System',
        };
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

    private static function parsePositiveInt(mixed $value, int $default, int $min, int $max): int
    {
        if (is_int($value)) {
            return max($min, min($max, $value));
        }

        if (is_string($value) && preg_match('/\A\d+\z/', trim($value)) === 1) {
            $parsed = (int) trim($value);

            return max($min, min($max, $parsed));
        }

        return $default;
    }

    private static function parseNonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && preg_match('/\A\d+\z/', trim($value)) === 1) {
            return max(0, (int) trim($value));
        }

        return $default;
    }
}
