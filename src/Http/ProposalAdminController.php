<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class ProposalAdminController
{
    public const int DEFAULT_LIMIT = 25;
    public const int MAX_LIMIT = 200;

    /** @var list<string> */
    private const array STATUS_TABS = [
        'pending',
        'approved',
        'rejected',
        'cancelled',
        'all',
    ];

    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'approved' => 'Proposal approved and applied live successfully.',
        'rejected' => 'Proposal rejected and reviewer feedback recorded.',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponder $responder,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?OperationRegistry $operationRegistry = null,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-proposals-index');

        if ($this->operationRegistry !== null && !$this->operationRegistry->has('proposal.list')) {
            return $this->renderUnavailable($request);
        }

        $query = $request->getQueryParams();
        $activeTab = self::normalizeStatusTab($query['status'] ?? null);
        $limit = self::parsePositiveInt($query['limit'] ?? null, self::DEFAULT_LIMIT, 1, self::MAX_LIMIT);
        $offset = self::parseNonNegativeInt($query['offset'] ?? null, 0);

        $input = [
            'limit' => $limit,
            'offset' => $offset,
        ];
        if ($activeTab !== 'all') {
            $input['status'] = $activeTab;
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'proposal.list',
                input: $input,
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderUnavailable($request);
        } catch (ValidationException $exception) {
            return $this->responder->error(
                request: $request,
                status: 422,
                title: 'Invalid Proposal Filter',
                message: implode(' ', self::extractValidationMessages($exception)),
            );
        }

        $rawItems = is_array($result->data['items'] ?? null) ? $result->data['items'] : [];
        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $items[] = $this->normalizeProposal($rawItem);
        }

        $total = is_int($result->data['total'] ?? null) ? $result->data['total'] : count($items);
        $rawCounts = is_array($result->data['counts'] ?? null) ? $result->data['counts'] : [];
        $counts = [
            'pending' => is_int($rawCounts['pending'] ?? null) ? $rawCounts['pending'] : 0,
            'approved' => is_int($rawCounts['approved'] ?? null) ? $rawCounts['approved'] : 0,
            'rejected' => is_int($rawCounts['rejected'] ?? null) ? $rawCounts['rejected'] : 0,
            'cancelled' => is_int($rawCounts['cancelled'] ?? null) ? $rawCounts['cancelled'] : 0,
        ];
        $counts['all'] = $counts['pending'] + $counts['approved'] + $counts['rejected'] + $counts['cancelled'];

        $showingFrom = $total > 0 && $items !== [] ? $offset + 1 : 0;
        $showingTo = $total > 0 && $items !== [] ? min($total, $offset + count($items)) : 0;

        return $this->responder->renderPage(
            request: $request,
            template: 'proposals/index.html.twig',
            pageTitle: 'Proposals',
            context: [
                'active_tab' => $activeTab,
                'status_tabs' => self::STATUS_TABS,
                'counts' => $counts,
                'items' => $items,
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'pagination' => [
                    'has_prev' => $offset > 0,
                    'has_next' => $offset + count($items) < $total,
                    'prev_offset' => max(0, $offset - $limit),
                    'next_offset' => $offset + $limit,
                    'showing_from' => $showingFrom,
                    'showing_to' => $showingTo,
                ],
            ],
        );
    }

    public function view(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-proposals-view');
        $proposalId = self::routeParam($request, 'id');
        if ($proposalId === '') {
            return $this->responder->error($request, 404, 'Not Found', 'Proposal ID is required.');
        }

        if ($this->operationRegistry !== null && !$this->operationRegistry->has('proposal.get')) {
            return $this->renderUnavailable($request);
        }

        $loaded = $this->loadProposal($request, $context, $proposalId);
        if ($loaded instanceof ResponseInterface) {
            return $loaded;
        }

        $query = $request->getQueryParams();

        return $this->renderViewPage(
            request: $request,
            context: $context,
            proposal: $loaded,
            statusNotice: self::resolveStatusNotice($query),
        );
    }

    public function approve(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-proposals-approve');
        $proposalId = self::routeParam($request, 'id');
        if ($proposalId === '') {
            return $this->responder->error($request, 404, 'Not Found', 'Proposal ID is required.');
        }

        if ($this->operationRegistry !== null && !$this->operationRegistry->has('proposal.approve')) {
            return $this->renderUnavailable($request);
        }

        $form = self::extractFormData($request);
        $reviewNote = self::stringParam($form, 'review_note');
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);
        $force = self::isTruthyFlag($form['force'] ?? null);

        $input = [
            'id' => $proposalId,
            'force' => $force,
        ];
        if ($reviewNote !== '') {
            $input['review_note'] = $reviewNote;
        }

        $approveContext = new ExecutionContext(
            actor: $context->actor,
            correlationId: $context->correlationId,
            dryRun: $dryRun,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'proposal.approve',
                input: $input,
                context: $approveContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderUnavailable($request);
        } catch (ValidationException $exception) {
            return $this->renderViewAfterError(
                request: $request,
                context: $context,
                proposalId: $proposalId,
                formErrors: self::extractValidationMessages($exception),
                approveNote: $reviewNote,
                status: 422,
            );
        } catch (Throwable $exception) {
            if (self::isNotFoundException($exception)) {
                return $this->responder->error($request, 404, 'Proposal Not Found', $exception->getMessage());
            }

            if (self::isConflictException($exception)) {
                $conflictDetails = self::extractConflictDetails($exception);

                $loaded = $this->loadProposal($request, $context, $proposalId);
                if ($loaded instanceof ResponseInterface) {
                    return $loaded;
                }

                $freshDiffRaw = $conflictDetails['fresh_diff'];
                $freshDiffView = $freshDiffRaw !== null
                    ? $this->buildProposalDiffView(
                        rawDiff: $freshDiffRaw,
                        title: 'Fresh Diff Against Current State',
                        target: $loaded['target'] ?? $loaded['operation'],
                        isDryRun: true,
                        summary: 'Underlying state changed after this proposal was created. Review the fresh diff below before forcing approval.',
                    )
                    : null;

                return $this->renderViewPage(
                    request: $request,
                    context: $context,
                    proposal: $loaded,
                    conflict: [
                        'message' => $exception->getMessage() !== ''
                            ? $exception->getMessage()
                            : 'This proposal is stale because the target state changed since submission.',
                        'expected_before_hash' => $conflictDetails['expected_before_hash'] ?? $loaded['before_hash'],
                        'actual_before_hash' => $conflictDetails['actual_before_hash'],
                        'fresh_diff' => $freshDiffView,
                    ],
                    approveNote: $reviewNote,
                    status: 409,
                );
            }

            if ($exception instanceof CoreException) {
                return $this->renderViewAfterError(
                    request: $request,
                    context: $context,
                    proposalId: $proposalId,
                    formErrors: [$exception->getMessage()],
                    approveNote: $reviewNote,
                    status: 422,
                );
            }

            throw $exception;
        }

        if ($dryRun) {
            $rawProposal = is_array($result->data['proposal'] ?? null) ? $result->data['proposal'] : null;
            if ($rawProposal !== null) {
                $proposal = $this->normalizeProposal($rawProposal);
            } else {
                $loaded = $this->loadProposal($request, $context, $proposalId);
                if ($loaded instanceof ResponseInterface) {
                    return $loaded;
                }
                $proposal = $loaded;
            }

            $stale = ($result->data['stale'] ?? false) === true;
            $expectedHash = is_string($result->data['expected_before_hash'] ?? null)
                ? $result->data['expected_before_hash']
                : $proposal['before_hash'];
            $actualHash = is_string($result->data['actual_before_hash'] ?? null)
                ? $result->data['actual_before_hash']
                : null;

            $freshDiffRaw = is_array($result->data['diff'] ?? null)
                ? $result->data['diff']
                : (is_array($result->diff) ? $result->diff : null);

            $confirmFields = [];
            if ($reviewNote !== '') {
                $confirmFields[] = ['name' => 'review_note', 'value' => $reviewNote];
            }
            if ($stale) {
                $confirmFields[] = ['name' => 'force', 'value' => '1'];
            }

            $dryRunPreview = $freshDiffRaw !== null
                ? $this->buildProposalDiffView(
                    rawDiff: $freshDiffRaw,
                    title: 'Dry-Run Re-Check — Fresh Proposal Diff',
                    target: $proposal['target'] ?? $proposal['operation'],
                    isDryRun: true,
                    summary: $stale
                        ? 'Target state changed since submission (stale beforeHash). Review carefully before forcing approval.'
                        : 'Target state matches original submission. Review the fresh diff below before applying live.',
                    confirmAction: '/admin/proposals/' . rawurlencode($proposal['id']) . '/approve',
                    confirmLabel: $stale ? 'Force Approve & Apply' : 'Approve & Apply Live',
                    confirmFields: $confirmFields,
                )
                : null;

            return $this->renderViewPage(
                request: $request,
                context: $context,
                proposal: $proposal,
                dryRunPreview: [
                    'stale' => $stale,
                    'expected_before_hash' => $expectedHash,
                    'actual_before_hash' => $actualHash,
                    'diff' => $dryRunPreview,
                ],
                approveNote: $reviewNote,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/proposals/' . rawurlencode($proposalId) . '?status=approved');
    }

    public function reject(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-proposals-reject');
        $proposalId = self::routeParam($request, 'id');
        if ($proposalId === '') {
            return $this->responder->error($request, 404, 'Not Found', 'Proposal ID is required.');
        }

        if ($this->operationRegistry !== null && !$this->operationRegistry->has('proposal.reject')) {
            return $this->renderUnavailable($request);
        }

        $form = self::extractFormData($request);
        $reviewNote = self::stringParam($form, 'review_note');

        $input = ['id' => $proposalId];
        if ($reviewNote !== '') {
            $input['review_note'] = $reviewNote;
        }

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'proposal.reject',
                input: $input,
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderUnavailable($request);
        } catch (ValidationException $exception) {
            return $this->renderViewAfterError(
                request: $request,
                context: $context,
                proposalId: $proposalId,
                formErrors: self::extractValidationMessages($exception),
                rejectNote: $reviewNote,
                status: 422,
            );
        } catch (CoreException $exception) {
            if (self::isNotFoundException($exception)) {
                return $this->responder->error($request, 404, 'Proposal Not Found', $exception->getMessage());
            }

            return $this->renderViewAfterError(
                request: $request,
                context: $context,
                proposalId: $proposalId,
                formErrors: [$exception->getMessage()],
                rejectNote: $reviewNote,
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/proposals/' . rawurlencode($proposalId) . '?status=rejected');
    }

    /**
     * @return array{
     *     id: string,
     *     operation: string,
     *     input: array<array-key, mixed>,
     *     input_json: string,
     *     target: ?string,
     *     display_label: string,
     *     status: string,
     *     diff: ?array<array-key, mixed>,
     *     before_hash: ?string,
     *     after_hash: ?string,
     *     reason: string,
     *     proposed_by: string,
     *     proposed_by_label: string,
     *     proposed_by_type: string,
     *     proposed_by_type_label: string,
     *     on_behalf_of: ?string,
     *     on_behalf_of_label: ?string,
     *     reviewed_by: ?string,
     *     reviewed_by_label: ?string,
     *     review_note: ?string,
     *     applied_correlation_id: ?string,
     *     created_at: string,
     *     updated_at: string,
     *     reviewed_at: ?string,
     * }|ResponseInterface
     */
    private function loadProposal(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $proposalId,
    ): array|ResponseInterface {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'proposal.get',
                input: ['id' => $proposalId],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderUnavailable($request);
        } catch (ValidationException $exception) {
            return $this->responder->error(
                request: $request,
                status: 422,
                title: 'Invalid Proposal Request',
                message: implode(' ', self::extractValidationMessages($exception)),
            );
        } catch (CoreException $exception) {
            if (self::isNotFoundException($exception)) {
                return $this->responder->error($request, 404, 'Proposal Not Found', $exception->getMessage());
            }

            return $this->responder->error($request, 422, 'Unable to Load Proposal', $exception->getMessage());
        }

        $rawProposal = is_array($result->data['proposal'] ?? null) ? $result->data['proposal'] : null;
        if ($rawProposal === null) {
            return $this->responder->error($request, 404, 'Proposal Not Found', sprintf('Proposal "%s" was not found.', $proposalId));
        }

        return $this->normalizeProposal($rawProposal);
    }

    /**
     * @param list<string> $formErrors
     */
    private function renderViewAfterError(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $proposalId,
        array $formErrors,
        string $approveNote = '',
        string $rejectNote = '',
        int $status = 422,
    ): ResponseInterface {
        $loaded = $this->loadProposal($request, $context, $proposalId);
        if ($loaded instanceof ResponseInterface) {
            return $loaded;
        }

        return $this->renderViewPage(
            request: $request,
            context: $context,
            proposal: $loaded,
            formErrors: $formErrors,
            approveNote: $approveNote,
            rejectNote: $rejectNote,
            status: $status,
        );
    }

    /**
     * @param array{
     *     id: string,
     *     operation: string,
     *     input: array<array-key, mixed>,
     *     input_json: string,
     *     target: ?string,
     *     display_label: string,
     *     status: string,
     *     diff: ?array<array-key, mixed>,
     *     before_hash: ?string,
     *     after_hash: ?string,
     *     reason: string,
     *     proposed_by: string,
     *     proposed_by_label: string,
     *     proposed_by_type: string,
     *     proposed_by_type_label: string,
     *     on_behalf_of: ?string,
     *     on_behalf_of_label: ?string,
     *     reviewed_by: ?string,
     *     reviewed_by_label: ?string,
     *     review_note: ?string,
     *     applied_correlation_id: ?string,
     *     created_at: string,
     *     updated_at: string,
     *     reviewed_at: ?string,
     * } $proposal
     * @param list<string> $formErrors
     * @param array{
     *     stale: bool,
     *     expected_before_hash: ?string,
     *     actual_before_hash: ?string,
     *     diff: array<string, mixed>|null,
     * }|null $dryRunPreview
     * @param array{
     *     message: string,
     *     expected_before_hash: ?string,
     *     actual_before_hash: ?string,
     *     fresh_diff: array<string, mixed>|null,
     * }|null $conflict
     */
    private function renderViewPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        array $proposal,
        ?string $statusNotice = null,
        array $formErrors = [],
        ?array $dryRunPreview = null,
        ?array $conflict = null,
        string $approveNote = '',
        string $rejectNote = '',
        int $status = 200,
    ): ResponseInterface {
        $storedDiff = $proposal['diff'] !== null
            ? $this->buildProposalDiffView(
                rawDiff: $proposal['diff'],
                title: 'Proposed Canonical Diff',
                target: $proposal['target'] ?? $proposal['operation'],
                isDryRun: false,
            )
            : null;

        return $this->responder->renderPage(
            request: $request,
            template: 'proposals/view.html.twig',
            pageTitle: 'Proposal — ' . $proposal['display_label'],
            context: [
                'proposal' => $proposal,
                'stored_diff' => $storedDiff,
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'conflict' => $conflict,
                'can_review' => $this->canReview($context->actor),
                'approve_note' => $approveNote,
                'reject_note' => $rejectNote,
            ],
            status: $status,
        );
    }

    /**
     * @param array<array-key, mixed> $raw
     *
     * @return array{
     *     id: string,
     *     operation: string,
     *     input: array<array-key, mixed>,
     *     input_json: string,
     *     target: ?string,
     *     display_label: string,
     *     status: string,
     *     diff: ?array<array-key, mixed>,
     *     before_hash: ?string,
     *     after_hash: ?string,
     *     reason: string,
     *     proposed_by: string,
     *     proposed_by_label: string,
     *     proposed_by_type: string,
     *     proposed_by_type_label: string,
     *     on_behalf_of: ?string,
     *     on_behalf_of_label: ?string,
     *     reviewed_by: ?string,
     *     reviewed_by_label: ?string,
     *     review_note: ?string,
     *     applied_correlation_id: ?string,
     *     created_at: string,
     *     updated_at: string,
     *     reviewed_at: ?string,
     * }
     */
    private function normalizeProposal(array $raw): array
    {
        $id = is_string($raw['id'] ?? null) ? $raw['id'] : '';
        $operation = is_string($raw['operation'] ?? null) ? $raw['operation'] : '';
        $target = is_string($raw['target'] ?? null) && trim($raw['target']) !== '' ? $raw['target'] : null;
        $displayLabel = is_string($raw['displayLabel'] ?? null) && trim($raw['displayLabel']) !== ''
            ? $raw['displayLabel']
            : ($target !== null ? sprintf('%s (%s)', $operation, $target) : $operation);
        $input = is_array($raw['input'] ?? null) ? $raw['input'] : [];
        $diff = is_array($raw['diff'] ?? null) ? $raw['diff'] : null;

        $proposedBy = is_string($raw['proposedBy'] ?? null) ? $raw['proposedBy'] : '';
        $proposedByType = is_string($raw['proposedByType'] ?? null) ? $raw['proposedByType'] : '';
        $onBehalfOf = is_string($raw['onBehalfOf'] ?? null) && trim($raw['onBehalfOf']) !== ''
            ? $raw['onBehalfOf']
            : null;
        $reviewedBy = is_string($raw['reviewedBy'] ?? null) && trim($raw['reviewedBy']) !== ''
            ? $raw['reviewedBy']
            : null;
        $reviewNote = is_string($raw['reviewNote'] ?? null) && trim($raw['reviewNote']) !== ''
            ? $raw['reviewNote']
            : null;
        $appliedCorrelationId = is_string($raw['appliedCorrelationId'] ?? null) && trim($raw['appliedCorrelationId']) !== ''
            ? $raw['appliedCorrelationId']
            : null;
        $beforeHash = is_string($raw['beforeHash'] ?? null) && trim($raw['beforeHash']) !== ''
            ? $raw['beforeHash']
            : null;
        $afterHash = is_string($raw['afterHash'] ?? null) && trim($raw['afterHash']) !== ''
            ? $raw['afterHash']
            : null;
        $reviewedAt = is_string($raw['reviewedAt'] ?? null) && trim($raw['reviewedAt']) !== ''
            ? $raw['reviewedAt']
            : null;

        return [
            'id' => $id,
            'operation' => $operation,
            'input' => $input,
            'input_json' => $this->diffViewBuilder->encodeCanonicalJson($input),
            'target' => $target,
            'display_label' => $displayLabel,
            'status' => is_string($raw['status'] ?? null) ? $raw['status'] : 'pending',
            'diff' => $diff,
            'before_hash' => $beforeHash,
            'after_hash' => $afterHash,
            'reason' => is_string($raw['reason'] ?? null) ? $raw['reason'] : '',
            'proposed_by' => $proposedBy,
            'proposed_by_label' => $this->resolveActorLabel($proposedBy, $proposedByType),
            'proposed_by_type' => $proposedByType,
            'proposed_by_type_label' => match ($proposedByType) {
                ActorType::Agent->value => 'AI Agent',
                ActorType::Human->value => 'Human',
                ActorType::System->value => 'System',
                default => ucfirst($proposedByType !== '' ? $proposedByType : 'Unknown'),
            },
            'on_behalf_of' => $onBehalfOf,
            'on_behalf_of_label' => $onBehalfOf !== null
                ? $this->resolveActorLabel($onBehalfOf, ActorType::Human->value)
                : null,
            'reviewed_by' => $reviewedBy,
            'reviewed_by_label' => $reviewedBy !== null
                ? $this->resolveActorLabel($reviewedBy, ActorType::Human->value)
                : null,
            'review_note' => $reviewNote,
            'applied_correlation_id' => $appliedCorrelationId,
            'created_at' => is_string($raw['createdAt'] ?? null) ? $raw['createdAt'] : '',
            'updated_at' => is_string($raw['updatedAt'] ?? null) ? $raw['updatedAt'] : '',
            'reviewed_at' => $reviewedAt,
        ];
    }

    /**
     * @param array<array-key, mixed> $rawDiff
     * @param list<array{name: string, value: string}> $confirmFields
     *
     * @return array<string, mixed>
     */
    private function buildProposalDiffView(
        array $rawDiff,
        string $title,
        string $target,
        bool $isDryRun,
        ?string $summary = null,
        ?string $confirmAction = null,
        ?string $confirmLabel = null,
        array $confirmFields = [],
    ): array {
        if (
            array_key_exists('created', $rawDiff)
            || array_key_exists('updated', $rawDiff)
            || array_key_exists('deleted', $rawDiff)
        ) {
            return $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: $title,
                isDryRun: $isDryRun,
                summary: $summary,
                confirmAction: $confirmAction,
                confirmLabel: $confirmLabel,
                confirmFields: $confirmFields,
            );
        }

        if (array_key_exists('before', $rawDiff) || array_key_exists('after', $rawDiff)) {
            $before = is_array($rawDiff['before'] ?? null)
                ? self::normalizeStringKeyedArray($rawDiff['before'])
                : null;
            $after = is_array($rawDiff['after'] ?? null)
                ? self::normalizeStringKeyedArray($rawDiff['after'])
                : null;
            $changed = $before !== $after;

            return $this->diffViewBuilder->buildObjectDiff(
                title: $title,
                target: $target,
                before: $before,
                after: $after,
                changed: $changed,
                confirmAction: $confirmAction,
                confirmLabel: $confirmLabel,
                confirmFields: $confirmFields,
                isDryRun: $isDryRun,
            );
        }

        $normalized = self::normalizeStringKeyedArray($rawDiff);

        return $this->diffViewBuilder->buildObjectDiff(
            title: $title,
            target: $target,
            before: null,
            after: $normalized,
            changed: $normalized !== [],
            confirmAction: $confirmAction,
            confirmLabel: $confirmLabel,
            confirmFields: $confirmFields,
            isDryRun: $isDryRun,
        );
    }

    private function canReview(ActorInterface $actor): bool
    {
        if ($this->policyEnforcer === null) {
            return true;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: 'proposal.approve',
                requiredPermissions: ['proposal.review'],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function renderUnavailable(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responder->error(
            request: $request,
            status: 404,
            title: 'Proposals Unavailable',
            message: 'The Proposals Review Queue requires phramecms/proposal to be installed and registered.',
        );
    }

    private function renderForbidden(ServerRequestInterface $request, string $message): ResponseInterface
    {
        return $this->responder->error(
            request: $request,
            status: 403,
            title: 'Permission Denied',
            message: $message !== '' ? $message : 'You do not have permission to access proposals.',
        );
    }

    private function createExecutionContext(ServerRequestInterface $request, string $defaultCorrelationId): ExecutionContext
    {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        if (!$actorAttr instanceof ActorInterface) {
            throw new AdminException('Authenticated actor is required to manage proposals.');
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

    private function resolveActorLabel(string $actorId, ?string $actorType = null): string
    {
        return $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolve($actorId, $actorType)
            : $actorId;
    }

    private static function isConflictException(Throwable $exception): bool
    {
        if (!$exception instanceof CoreException) {
            return false;
        }

        $className = $exception::class;
        if (str_ends_with($className, 'ProposalConflictException')) {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'beforehash')
            || str_contains($message, 'before_hash')
            || str_contains($message, 'conflicts with current state');
    }

    private static function isNotFoundException(Throwable $exception): bool
    {
        return str_ends_with($exception::class, 'ProposalNotFoundException');
    }

    /**
     * @return array{
     *     expected_before_hash: ?string,
     *     actual_before_hash: ?string,
     *     fresh_diff: ?array<array-key, mixed>,
     * }
     */
    private static function extractConflictDetails(Throwable $exception): array
    {
        $properties = get_object_vars($exception);

        $expectedHash = is_string($properties['expectedBeforeHash'] ?? null) && trim($properties['expectedBeforeHash']) !== ''
            ? $properties['expectedBeforeHash']
            : null;
        $actualHash = is_string($properties['actualBeforeHash'] ?? null) && trim($properties['actualBeforeHash']) !== ''
            ? $properties['actualBeforeHash']
            : null;
        $freshDiff = is_array($properties['freshDiff'] ?? null)
            ? $properties['freshDiff']
            : null;

        return [
            'expected_before_hash' => $expectedHash,
            'actual_before_hash' => $actualHash,
            'fresh_diff' => $freshDiff,
        ];
    }

    private static function routeParam(ServerRequestInterface $request, string $name): string
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        if (!is_array($params)) {
            return '';
        }

        $value = $params[$name] ?? null;

        return is_string($value) ? trim($value) : '';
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

    private static function normalizeStatusTab(mixed $value): string
    {
        if (!is_string($value)) {
            return 'pending';
        }

        $normalized = strtolower(trim($value));

        return in_array($normalized, self::STATUS_TABS, true) ? $normalized : 'pending';
    }

    private static function parsePositiveInt(mixed $value, int $default, int $min, int $max): int
    {
        if (is_int($value)) {
            return min($max, max($min, $value));
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                return min($max, max($min, (int) $trimmed));
            }
        }

        return $default;
    }

    private static function parseNonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                return max(0, (int) $trimmed);
            }
        }

        return $default;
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
     * @param array<array-key, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private static function normalizeStringKeyedArray(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
