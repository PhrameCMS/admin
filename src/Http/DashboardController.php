<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class DashboardController
{
    private const int QUEUE_LIMIT_PER_BUNDLE = 5;
    private const int QUEUE_MAX_ITEMS = 10;
    private const int AUDIT_FETCH_LIMIT = 25;
    private const int AUDIT_DISPLAY_LIMIT = 10;

    /** @var list<AdminDashboardWidgetInterface> */
    private array $dashboardWidgets;

    /**
     * @param iterable<AdminDashboardWidgetInterface> $dashboardWidgets
     */
    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?OperationRegistry $operationRegistry = null,
        iterable $dashboardWidgets = [],
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {
        $resolvedWidgets = [];
        foreach ($dashboardWidgets as $widget) {
            $resolvedWidgets[] = $widget;
        }

        usort(
            $resolvedWidgets,
            static fn(AdminDashboardWidgetInterface $a, AdminDashboardWidgetInterface $b): int => ($a->weight() <=> $b->weight())
                ?: strcmp($a->title(), $b->title())
                ?: strcmp($a->id(), $b->id()),
        );

        $this->dashboardWidgets = $resolvedWidgets;
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $requestContext = AdminRequestContext::fromRequest($request, 'admin-dashboard');
        $context = $requestContext->toExecutionContext();

        $schemaSummary = $this->loadSchemaSummary($context);
        $queueSummary = $this->loadQueueSummary($context, $schemaSummary);
        $auditSummary = $this->loadAuditSummary($context);
        $proposalsSummary = $this->loadProposalsSummary($context);
        $customContributions = $this->loadDashboardWidgets($requestContext->actor, $context);

        return $this->responder->renderPage(
            request: $request,
            template: 'dashboard.html.twig',
            pageTitle: 'Dashboard',
            context: [
                'schema' => $schemaSummary,
                'queue' => $queueSummary,
                'audit' => $auditSummary,
                'proposals' => $proposalsSummary,
                'custom_kpis' => $customContributions['kpis'],
                'custom_widgets' => $customContributions['widgets'],
            ],
        );
    }

    /**
     * @return array{
     *     permitted: bool,
     *     entity_type_count: int,
     *     bundle_count: int,
     *     bundles: list<array{
     *         entity_type: string,
     *         bundle: string,
     *         title: string,
     *         field_count: int,
     *     }>,
     * }
     */
    private function loadSchemaSummary(ExecutionContext $context): array
    {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException) {
            return [
                'permitted' => false,
                'entity_type_count' => 0,
                'bundle_count' => 0,
                'bundles' => [],
            ];
        }

        $rawSchemas = $result->data['schemas'] ?? [];
        if (!is_array($rawSchemas)) {
            $rawSchemas = [];
        }

        $bundles = [];
        $entityTypes = [];

        foreach ($rawSchemas as $entityType => $bundleMap) {
            if (!is_string($entityType) || !is_array($bundleMap)) {
                continue;
            }

            $entityTypes[$entityType] = true;

            foreach ($bundleMap as $bundleId => $compiledSchema) {
                if (!is_string($bundleId) || !is_array($compiledSchema)) {
                    continue;
                }

                $title = is_string($compiledSchema['title'] ?? null) && $compiledSchema['title'] !== ''
                    ? $compiledSchema['title']
                    : $bundleId;

                $properties = is_array($compiledSchema['properties'] ?? null)
                    ? $compiledSchema['properties']
                    : [];

                $bundles[] = [
                    'entity_type' => $entityType,
                    'bundle' => $bundleId,
                    'title' => $title,
                    'field_count' => count($properties),
                ];
            }
        }

        return [
            'permitted' => true,
            'entity_type_count' => count($entityTypes),
            'bundle_count' => count($bundles),
            'bundles' => $bundles,
        ];
    }

    /**
     * @param array{
     *     permitted: bool,
     *     entity_type_count: int,
     *     bundle_count: int,
     *     bundles: list<array{
     *         entity_type: string,
     *         bundle: string,
     *         title: string,
     *         field_count: int,
     *     }>,
     * } $schemaSummary
     *
     * @return array{
     *     permitted: bool,
     *     draft_count: int,
     *     in_review_count: int,
     *     skipped_bundles: int,
     *     items: list<array{
     *         id: string,
     *         entity_type: string,
     *         bundle: string,
     *         state: string,
     *         title: string,
     *         updated_at: string,
     *         updated_by: string,
     *         updated_by_label: string,
     *     }>,
     * }
     */
    private function loadQueueSummary(ExecutionContext $context, array $schemaSummary): array
    {
        if (!$schemaSummary['permitted']) {
            return [
                'permitted' => false,
                'draft_count' => 0,
                'in_review_count' => 0,
                'skipped_bundles' => 0,
                'items' => [],
            ];
        }

        $draftCount = 0;
        $inReviewCount = 0;
        $readableBundles = 0;
        $skippedBundles = 0;
        $items = [];

        foreach ($schemaSummary['bundles'] as $bundleInfo) {
            $entityType = $bundleInfo['entity_type'];
            $bundle = $bundleInfo['bundle'];

            $draftResult = $this->queryEntitiesByState($context, $entityType, $bundle, WorkflowState::Draft);
            if ($draftResult === null) {
                ++$skippedBundles;
                continue;
            }

            $inReviewResult = $this->queryEntitiesByState($context, $entityType, $bundle, WorkflowState::InReview);
            if ($inReviewResult === null) {
                ++$skippedBundles;
                continue;
            }

            ++$readableBundles;
            $draftCount += $draftResult['total'];
            $inReviewCount += $inReviewResult['total'];

            foreach ([...$draftResult['items'], ...$inReviewResult['items']] as $item) {
                $items[] = $item;
            }
        }

        usort(
            $items,
            static fn(array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at'])
                ?: strcmp($a['id'], $b['id']),
        );

        $permitted = $schemaSummary['bundles'] === [] || $readableBundles > 0;

        return [
            'permitted' => $permitted,
            'draft_count' => $draftCount,
            'in_review_count' => $inReviewCount,
            'skipped_bundles' => $skippedBundles,
            'items' => array_slice($items, 0, self::QUEUE_MAX_ITEMS),
        ];
    }

    /**
     * @return array{
     *     total: int,
     *     items: list<array{
     *         id: string,
     *         entity_type: string,
     *         bundle: string,
     *         state: string,
     *         title: string,
     *         updated_at: string,
     *         updated_by: string,
     *         updated_by_label: string,
     *     }>,
     * }|null
     */
    private function queryEntitiesByState(
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        WorkflowState $state,
    ): ?array {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.list',
                input: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'state' => $state->value,
                    'sort' => [
                        ['field' => 'updated_at', 'direction' => 'desc'],
                    ],
                    'limit' => self::QUEUE_LIMIT_PER_BUNDLE,
                ],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException) {
            return null;
        }

        $total = is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;
        $rawItems = is_array($result->data['items'] ?? null) ? $result->data['items'] : [];

        $normalized = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $id = is_string($rawItem['id'] ?? null) ? $rawItem['id'] : '';
            $fields = is_array($rawItem['fields'] ?? null) ? $rawItem['fields'] : [];
            $updatedBy = is_string($rawItem['updatedBy'] ?? null) ? $rawItem['updatedBy'] : '';

            $normalized[] = [
                'id' => $id,
                'entity_type' => is_string($rawItem['entityType'] ?? null) ? $rawItem['entityType'] : $entityType,
                'bundle' => is_string($rawItem['bundle'] ?? null) ? $rawItem['bundle'] : $bundle,
                'state' => is_string($rawItem['state'] ?? null) ? $rawItem['state'] : $state->value,
                'title' => self::resolveEntityDisplayLabel($rawItem, $fields, $id),
                'updated_at' => is_string($rawItem['updatedAt'] ?? null) ? $rawItem['updatedAt'] : '',
                'updated_by' => $updatedBy,
                'updated_by_label' => $this->resolveActorLabel($updatedBy),
            ];
        }

        return [
            'total' => $total,
            'items' => $normalized,
        ];
    }

    /**
     * @return array{
     *     permitted: bool,
     *     agent_count: int,
     *     denied_count: int,
     *     agent_activity: list<array{
     *         id: string,
     *         occurred_at: string,
     *         actor_id: string,
     *         actor_display_name: string,
     *         actor_type: string,
     *         on_behalf_of: ?string,
     *         on_behalf_of_label: ?string,
     *         operation: string,
     *         target: ?string,
     *         success: bool,
     *         dry_run: bool,
     *         error: ?string,
     *     }>,
     *     denied_attempts: list<array{
     *         id: string,
     *         occurred_at: string,
     *         actor_id: string,
     *         actor_display_name: string,
     *         actor_type: string,
     *         on_behalf_of: ?string,
     *         on_behalf_of_label: ?string,
     *         operation: string,
     *         target: ?string,
     *         success: bool,
     *         dry_run: bool,
     *         error: ?string,
     *     }>,
     * }
     */
    private function loadAuditSummary(ExecutionContext $context): array
    {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'audit.list',
                input: [
                    'limit' => self::AUDIT_FETCH_LIMIT,
                ],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException) {
            return [
                'permitted' => false,
                'agent_count' => 0,
                'denied_count' => 0,
                'agent_activity' => [],
                'denied_attempts' => [],
            ];
        }

        $rawRecords = is_array($result->data['records'] ?? null) ? $result->data['records'] : [];

        $agentActivity = [];
        $deniedAttempts = [];

        foreach ($rawRecords as $rawRecord) {
            if (!is_array($rawRecord)) {
                continue;
            }

            $metadata = is_array($rawRecord['metadata'] ?? null) ? $rawRecord['metadata'] : [];
            $error = is_string($metadata['error'] ?? null) ? $metadata['error'] : null;
            $stage = is_string($metadata['stage'] ?? null) ? $metadata['stage'] : null;
            $exception = is_string($metadata['exception'] ?? null) ? $metadata['exception'] : null;

            $actorId = is_string($rawRecord['actor_id'] ?? null) ? $rawRecord['actor_id'] : '';
            $actorType = is_string($rawRecord['actor_type'] ?? null) ? $rawRecord['actor_type'] : '';
            $onBehalfOf = is_string($rawRecord['on_behalf_of'] ?? null) && $rawRecord['on_behalf_of'] !== ''
                ? $rawRecord['on_behalf_of']
                : null;

            $entry = [
                'id' => is_string($rawRecord['id'] ?? null) ? $rawRecord['id'] : '',
                'occurred_at' => is_string($rawRecord['occurred_at'] ?? null) ? $rawRecord['occurred_at'] : '',
                'actor_id' => $actorId,
                'actor_display_name' => $this->resolveActorLabel($actorId, $actorType),
                'actor_type' => $actorType,
                'on_behalf_of' => $onBehalfOf,
                'on_behalf_of_label' => $onBehalfOf !== null
                    ? $this->resolveActorLabel($onBehalfOf, ActorType::Human->value)
                    : null,
                'operation' => is_string($rawRecord['operation'] ?? null) ? $rawRecord['operation'] : '',
                'target' => is_string($rawRecord['target'] ?? null) ? $rawRecord['target'] : null,
                'success' => (bool) ($rawRecord['success'] ?? false),
                'dry_run' => (bool) ($rawRecord['dry_run'] ?? false),
                'error' => $error,
            ];

            if ($entry['actor_type'] === ActorType::Agent->value) {
                $agentActivity[] = $entry;
            }

            $isAuthorizationDenial = $stage === 'authorization'
                || ($exception !== null && is_a($exception, AuthorizationException::class, true));

            if (!$entry['success'] && $isAuthorizationDenial) {
                $deniedAttempts[] = $entry;
            }
        }

        return [
            'permitted' => true,
            'agent_count' => count($agentActivity),
            'denied_count' => count($deniedAttempts),
            'agent_activity' => array_slice($agentActivity, 0, self::AUDIT_DISPLAY_LIMIT),
            'denied_attempts' => array_slice($deniedAttempts, 0, self::AUDIT_DISPLAY_LIMIT),
        ];
    }

    /**
     * @param array<array-key, mixed> $rawItem
     * @param array<array-key, mixed> $fields
     */
    private static function resolveEntityDisplayLabel(array $rawItem, array $fields, string $fallback): string
    {
        $displayLabel = $rawItem['displayLabel'] ?? null;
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

    /**
     * @return array{
     *     available: bool,
     *     permitted: bool,
     *     pending_count: int,
     *     approved_count: int,
     *     rejected_count: int,
     * }
     */
    private function loadProposalsSummary(ExecutionContext $context): array
    {
        if ($this->operationRegistry !== null && !$this->operationRegistry->has('proposal.list')) {
            return [
                'available' => false,
                'permitted' => false,
                'pending_count' => 0,
                'approved_count' => 0,
                'rejected_count' => 0,
            ];
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'proposal.list',
                input: [
                    'status' => 'pending',
                    'limit' => 1,
                ],
                context: $context,
            ));
        } catch (OperationNotFoundException) {
            return [
                'available' => false,
                'permitted' => false,
                'pending_count' => 0,
                'approved_count' => 0,
                'rejected_count' => 0,
            ];
        } catch (AuthorizationException) {
            return [
                'available' => true,
                'permitted' => false,
                'pending_count' => 0,
                'approved_count' => 0,
                'rejected_count' => 0,
            ];
        }

        $counts = is_array($result->data['counts'] ?? null) ? $result->data['counts'] : [];
        $fallbackTotal = is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;

        return [
            'available' => true,
            'permitted' => true,
            'pending_count' => is_int($counts['pending'] ?? null) ? $counts['pending'] : $fallbackTotal,
            'approved_count' => is_int($counts['approved'] ?? null) ? $counts['approved'] : 0,
            'rejected_count' => is_int($counts['rejected'] ?? null) ? $counts['rejected'] : 0,
        ];
    }

    private function resolveActorLabel(string $actorId, ?string $actorType = null): string
    {
        return $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolve($actorId, $actorType)
            : $actorId;
    }

    /**
     * @return array{
     *     kpis: list<array{
     *         label: string,
     *         value: string|int|float,
     *         href: ?string,
     *         link_label: ?string,
     *     }>,
     *     widgets: list<array{
     *         id: string,
     *         title: string,
     *         template: string,
     *         context: array<string, mixed>,
     *     }>,
     * }
     */
    private function loadDashboardWidgets(ActorInterface $actor, ExecutionContext $context): array
    {
        $kpis = [];
        $widgets = [];

        foreach ($this->dashboardWidgets as $widget) {
            if (!$this->isWidgetPermitted($actor, $widget)) {
                continue;
            }

            foreach ($widget->kpiItems($actor, $context) as $kpiItem) {
                $label = trim($kpiItem['label']);
                if ($label === '') {
                    continue;
                }

                $safeHref = SafeUrlValidator::sanitizeUrl($kpiItem['href'] ?? null);
                $rawLinkLabel = $kpiItem['link_label'] ?? null;
                $linkLabel = is_string($rawLinkLabel) && trim($rawLinkLabel) !== ''
                    ? trim($rawLinkLabel)
                    : null;

                $kpis[] = [
                    'label' => $label,
                    'value' => $kpiItem['value'],
                    'href' => $linkLabel !== null ? $safeHref : null,
                    'link_label' => $safeHref !== null ? $linkLabel : null,
                ];
            }

            $template = $widget->template();
            if ($template !== null && trim($template) !== '') {
                $widgets[] = [
                    'id' => $widget->id(),
                    'title' => $widget->title(),
                    'template' => trim($template),
                    'context' => $widget->templateContext($actor, $context),
                ];
            }
        }

        return [
            'kpis' => $kpis,
            'widgets' => $widgets,
        ];
    }

    private function isWidgetPermitted(ActorInterface $actor, AdminDashboardWidgetInterface $widget): bool
    {
        $requiredPermission = $widget->requiredPermission();
        if ($requiredPermission === null || trim($requiredPermission) === '') {
            return true;
        }

        if ($this->policyEnforcer === null) {
            return false;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: 'admin.dashboard.widget.' . $widget->id(),
                requiredPermissions: [$requiredPermission],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }
}
