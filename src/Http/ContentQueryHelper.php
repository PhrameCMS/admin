<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Form\FormFieldDescriptor;

/**
 * Internal collaborator for `ContentAdminController` encapsulating bundle counts, sorting,
 * incoming references, revision metadata/restore payload building, and permission probes.
 */
final readonly class ContentQueryHelper
{
    public const string DEFAULT_SORT = 'updated';
    public const string DEFAULT_SORT_DIR = 'desc';

    public function __construct(
        private OperationBus $operationBus,
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function countBundleItems(string $entityType, string $bundle, ExecutionContext $context): ?int
    {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.list',
                input: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'limit' => 1,
                    'offset' => 0,
                ],
                context: $context,
            ));
        } catch (AuthorizationException|EntityNotFoundException|ValidationException|EntityException) {
            return null;
        }

        return is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;
    }

    /**
     * Resolves workflow state tab counts strictly via OperationBus while respecting
     * active keyword and field filters.
     *
     * @param array<string, mixed> $entityListFilters
     *
     * @return array<string, int>
     */
    public function resolveStateTabCounts(
        string $entityType,
        string $bundle,
        array $entityListFilters,
        ?WorkflowState $activeStateFilter,
        int $activeTotal,
        ExecutionContext $context,
    ): array {
        $counts = [];
        foreach (WorkflowState::values() as $wfState) {
            $counts[$wfState] = 0;
        }

        if ($activeStateFilter === null) {
            $counts['all'] = $activeTotal;
            if ($activeTotal === 0) {
                return $counts;
            }

            foreach (WorkflowState::values() as $wfState) {
                $counts[$wfState] = $this->countBundleItemsInState($entityType, $bundle, $wfState, $entityListFilters, $context);
            }

            return $counts;
        }

        $counts[$activeStateFilter->value] = $activeTotal;
        $sum = $activeTotal;

        foreach (WorkflowState::values() as $wfState) {
            if ($wfState === $activeStateFilter->value) {
                continue;
            }

            $stateTotal = $this->countBundleItemsInState($entityType, $bundle, $wfState, $entityListFilters, $context);
            $counts[$wfState] = $stateTotal;
            $sum += $stateTotal;
        }

        $counts['all'] = $sum;

        return $counts;
    }

    /**
     * @param array<string, mixed> $entityListFilters
     */
    public function countBundleItemsInState(
        string $entityType,
        string $bundle,
        string $state,
        array $entityListFilters,
        ExecutionContext $context,
    ): int {
        $input = [
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'state' => $state,
            'limit' => 1,
            'offset' => 0,
        ];
        if ($entityListFilters !== []) {
            $input['filters'] = $entityListFilters;
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.list',
                input: $input,
                context: $context,
            ));
        } catch (AuthorizationException|EntityNotFoundException|ValidationException|EntityException) {
            return 0;
        }

        return is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;
    }

    public function canUpdateBundle(ActorInterface $actor, string $entityType, string $bundle): bool
    {
        if ($this->policyEnforcer === null) {
            return true;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: 'entity.update',
                requiredPermissions: [sprintf('entity.%s.%s.update', $entityType, $bundle)],
                context: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                ],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $bundleSchema
     */
    public function resolveBundleDefaultState(string $entityType, string $bundle, array $bundleSchema): WorkflowState
    {
        if ($this->schemaRegistry !== null) {
            $bundleDefinition = $this->schemaRegistry->getBundle($entityType, $bundle);
            if ($bundleDefinition !== null) {
                return $bundleDefinition->defaultState;
            }
        }

        $rawDefault = $bundleSchema['x-phrame-default-state'] ?? null;
        if (is_string($rawDefault)) {
            $parsed = WorkflowState::tryFrom(trim($rawDefault));
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return WorkflowState::Draft;
    }

    /**
     * Loads incoming entity references strictly via OperationBus, gracefully degrading
     * if the actor lacks read permission or the operation is unavailable.
     *
     * @return array{
     *     permitted: bool,
     *     count: int,
     *     items: list<array{
     *         source_id: string,
     *         source_entity_type: string,
     *         source_bundle: string,
     *         source_label: string,
     *         source_state: string,
     *         source_state_label: string,
     *         field_name: string,
     *         edit_url: string,
     *     }>,
     * }
     */
    public function loadIncomingReferences(string $entityId, ExecutionContext $context): array
    {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.references',
                input: [
                    'id' => $entityId,
                    'limit' => 20,
                ],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException|EntityNotFoundException|ValidationException|EntityException) {
            return [
                'permitted' => false,
                'count' => 0,
                'items' => [],
            ];
        }

        $count = is_int($result->data['count'] ?? null) ? max(0, $result->data['count']) : 0;
        $rawRefs = is_array($result->data['references'] ?? null) ? $result->data['references'] : [];

        $items = [];
        foreach ($rawRefs as $rawRef) {
            if (!is_array($rawRef)) {
                continue;
            }

            $sourceId = is_string($rawRef['source_id'] ?? null) ? $rawRef['source_id'] : '';
            $sourceEntityType = is_string($rawRef['source_entity_type'] ?? null) ? $rawRef['source_entity_type'] : '';
            $sourceBundle = is_string($rawRef['source_bundle'] ?? null) ? $rawRef['source_bundle'] : '';
            if ($sourceId === '' || $sourceEntityType === '' || $sourceBundle === '') {
                continue;
            }

            $sourceDisplayLabel = is_string($rawRef['source_display_label'] ?? null) && trim($rawRef['source_display_label']) !== ''
                ? $rawRef['source_display_label']
                : $sourceId;
            $sourceState = is_string($rawRef['source_state'] ?? null) ? $rawRef['source_state'] : WorkflowState::Draft->value;
            $fieldName = is_string($rawRef['field_name'] ?? null) ? $rawRef['field_name'] : '';

            $items[] = [
                'source_id' => $sourceId,
                'source_entity_type' => $sourceEntityType,
                'source_bundle' => $sourceBundle,
                'source_label' => $sourceDisplayLabel,
                'source_state' => $sourceState,
                'source_state_label' => AdminPresenter::workflowStateLabel($sourceState),
                'field_name' => $fieldName,
                'edit_url' => sprintf(
                    '/admin/content/%s/%s/%s/edit',
                    rawurlencode($sourceEntityType),
                    rawurlencode($sourceBundle),
                    rawurlencode($sourceId),
                ),
            ];
        }

        return [
            'permitted' => true,
            'count' => max($count, count($items)),
            'items' => $items,
        ];
    }

    public function resolveCurrentRevisionNumber(string $entityId, string $currentRevisionId, ExecutionContext $context): ?int
    {
        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.revisions',
                input: ['id' => $entityId],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException|EntityNotFoundException|ValidationException|EntityException) {
            return null;
        }

        $rawRevisions = is_array($result->data['revisions'] ?? null) ? $result->data['revisions'] : [];
        $totalCount = is_int($result->data['count'] ?? null) ? $result->data['count'] : count($rawRevisions);
        if ($totalCount < 1) {
            return null;
        }

        foreach ($rawRevisions as $index => $rawRevision) {
            if (!is_array($rawRevision)) {
                continue;
            }

            $revId = is_string($rawRevision['revision_id'] ?? null) ? $rawRevision['revision_id'] : '';
            if ($revId !== '' && $revId === $currentRevisionId) {
                return max(1, $totalCount - (int) $index);
            }
        }

        return $totalCount;
    }

    public static function parsePositiveInt(mixed $value, int $default, int $min, int $max): int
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

    public static function parseNonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && preg_match('/\A\d+\z/', trim($value)) === 1) {
            return max(0, (int) trim($value));
        }

        return $default;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array{key: 'title'|'state'|'updated', dir: 'asc'|'desc'}
     */
    public static function parseSortParams(array $query): array
    {
        $rawSort = is_string($query['sort'] ?? null) ? strtolower(trim($query['sort'])) : '';
        $sortKey = match ($rawSort) {
            'title', 'state', 'updated' => $rawSort,
            default => self::DEFAULT_SORT,
        };

        $rawDir = is_string($query['dir'] ?? null) ? strtolower(trim($query['dir'])) : '';
        $sortDir = match ($rawDir) {
            'asc', 'desc' => $rawDir,
            default => $sortKey === self::DEFAULT_SORT ? self::DEFAULT_SORT_DIR : 'asc',
        };

        return [
            'key' => $sortKey,
            'dir' => $sortDir,
        ];
    }

    /**
     * @param 'title'|'state'|'updated' $sortKey
     * @param 'asc'|'desc' $sortDir
     *
     * @return list<array{field: string, direction: 'asc'|'desc'}>
     */
    public static function buildEntitySortClauses(string $sortKey, string $sortDir, ?string $primaryLabelField): array
    {
        return match ($sortKey) {
            'title' => [
                ['field' => $primaryLabelField ?? 'id', 'direction' => $sortDir],
                ['field' => 'updated_at', 'direction' => 'desc'],
            ],
            'state' => [
                ['field' => 'state', 'direction' => $sortDir],
                ['field' => 'updated_at', 'direction' => 'desc'],
            ],
            'updated' => [
                ['field' => 'updated_at', 'direction' => $sortDir],
            ],
        };
    }

    /**
     * Builds the `entity.update` fields payload to faithfully restore a historical revision,
     * filtering detached fields out and clearing optional fields that only exist in the current revision.
     *
     * @param array<array-key, mixed> $targetFields
     * @param array<string, mixed> $currentFields
     * @param list<FormFieldDescriptor> $descriptors
     *
     * @return array<string, mixed>
     */
    public static function buildRestoreFieldsPayload(
        array $targetFields,
        array $currentFields,
        array $descriptors,
    ): array {
        /** @var array<string, bool> $attachedFields */
        $attachedFields = [];
        /** @var array<string, bool> $optionalFields */
        $optionalFields = [];
        foreach ($descriptors as $descriptor) {
            $attachedFields[$descriptor->name] = true;
            if (!$descriptor->required) {
                $optionalFields[$descriptor->name] = true;
            }
        }

        $payload = [];
        foreach ($targetFields as $fieldName => $value) {
            $name = (string) $fieldName;
            if (!isset($attachedFields[$name])) {
                continue;
            }
            $payload[$name] = $value;
        }

        foreach (array_keys($currentFields) as $existingField) {
            if (!array_key_exists($existingField, $payload) && isset($optionalFields[$existingField])) {
                $payload[$existingField] = null;
            }
        }

        return $payload;
    }
}
