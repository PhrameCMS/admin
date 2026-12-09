<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Http\HttpRequestContext;
use PhrameCms\User\Security\ActorLabelResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AuditAdminController
{
    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 200;

    /** @var list<string> */
    private const array ALLOWED_ACTOR_TYPES = [
        ActorType::Agent->value,
        ActorType::Human->value,
        ActorType::System->value,
    ];

    /** @var list<string> */
    private const array ALLOWED_OUTCOMES = [
        'success',
        'denied',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?OperationRegistry $operationRegistry = null,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-audit-index')->toExecutionContext();
        $query = $request->getQueryParams();

        $actorType = self::normalizeEnumQuery($query['actor_type'] ?? null, self::ALLOWED_ACTOR_TYPES);
        $actorFilter = RequestHelper::stringParam($query, 'actor_id');
        $operation = RequestHelper::stringParam($query, 'operation');
        $outcome = self::normalizeEnumQuery($query['outcome'] ?? null, self::ALLOWED_OUTCOMES);
        $correlationId = RequestHelper::stringParam($query, 'correlation_id');
        $limit = self::normalizeLimit($query['limit'] ?? null);
        $offset = self::normalizeOffset($query['offset'] ?? null);
        $mutationsOnly = $this->resolveMutationsOnly($query, $operation, $correlationId);

        $capabilities = AuditListQueryHelper::inspectCapabilities($this->operationRegistry);
        $knownActors = $this->loadKnownActors($context);
        $operationOptions = $this->loadOperationOptions();

        $queryActorId = null;
        /** @var list<string>|null $filterActorIds */
        $filterActorIds = null;
        $fallbackDisplayLabel = null;

        if ($actorFilter !== '') {
            if (isset($knownActors['known_ids'][$actorFilter])) {
                $queryActorId = $actorFilter;
            } else {
                $matchedIds = $knownActors['label_to_ids'][strtolower($actorFilter)] ?? [];
                if (count($matchedIds) === 1) {
                    $queryActorId = $matchedIds[0];
                } elseif (count($matchedIds) > 1) {
                    $filterActorIds = $matchedIds;
                } else {
                    $queryActorId = $actorFilter;
                    if (!$knownActors['has_directory'] && strlen($actorFilter) <= 191) {
                        $fallbackDisplayLabel = strtolower($actorFilter);
                    }
                }
            }
        }

        $pushActorType = $actorType !== '' && $capabilities->actorType;
        $pushSuccess = $outcome !== '' && $capabilities->success;
        $pushCorrelationId = $correlationId !== '' && $capabilities->correlationId;
        $pushExcludeOperations = $mutationsOnly && $operation === '' && $capabilities->excludeOperations;

        $needsMutationsClientFilter = $mutationsOnly
            && ($operation !== '' ? !$this->isMutatingOperation($operation) : !$pushExcludeOperations);
        $needsClientFilter = $needsMutationsClientFilter
            || ($correlationId !== '' && !$pushCorrelationId)
            || ($actorType !== '' && !$pushActorType)
            || ($outcome !== '' && !$pushSuccess)
            || $filterActorIds !== null;

        /** @var array<string, mixed> $serverFilters */
        $serverFilters = [];
        if ($operation !== '') {
            $serverFilters['operation'] = $operation;
        }
        if ($pushActorType) {
            $serverFilters['actor_type'] = $actorType;
        }
        if ($pushSuccess) {
            $serverFilters['success'] = $outcome === 'success';
        }
        if ($pushCorrelationId) {
            $serverFilters['correlation_id'] = $correlationId;
        }
        if ($pushExcludeOperations) {
            $serverFilters['exclude_operations'] = AuditListQueryHelper::readOnlyOperations($this->operationRegistry);
        }

        $usedServerOffset = !$needsClientFilter && $capabilities->offset;
        $input = [
            'limit' => $needsClientFilter ? self::MAX_LIMIT : $limit,
            ...$serverFilters,
        ];
        if ($queryActorId !== null) {
            $input['actor_id'] = $queryActorId;
        }
        if ($usedServerOffset && $offset > 0) {
            $input['offset'] = $offset;
        }

        $formErrors = [];
        $status = 200;
        $records = [];
        $totalCount = null;
        $effectiveOffset = $usedServerOffset ? $offset : 0;

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'audit.list',
                input: $input,
                context: $context,
            ));

            $rawRecords = is_array($result->data['records'] ?? null) ? $result->data['records'] : [];
            $serverTotal = is_int($result->data['total'] ?? null) ? $result->data['total'] : null;
            $usedDisplayLabelFallback = false;

            if ($rawRecords === [] && $fallbackDisplayLabel !== null && ($serverTotal === null || $serverTotal === 0)) {
                $fallbackInput = [
                    'limit' => self::MAX_LIMIT,
                    ...$serverFilters,
                ];
                $fallbackResult = $this->operationBus->execute(new OperationRequest(
                    operation: 'audit.list',
                    input: $fallbackInput,
                    context: $context,
                ));
                $rawRecords = is_array($fallbackResult->data['records'] ?? null) ? $fallbackResult->data['records'] : [];
                $serverTotal = null;
                $usedDisplayLabelFallback = true;
                $usedServerOffset = false;
                $effectiveOffset = 0;
            } else {
                $fallbackDisplayLabel = null;
            }

            foreach ($rawRecords as $rawRecord) {
                if (!is_array($rawRecord)) {
                    continue;
                }

                $entry = $this->normalizeAuditRecord($rawRecord);

                if ($mutationsOnly && !$this->isMutatingOperation($entry['operation'])) {
                    continue;
                }

                if ($correlationId !== '' && $entry['correlation_id'] !== $correlationId) {
                    continue;
                }

                if ($filterActorIds !== null && !in_array($entry['actor_id'], $filterActorIds, true)) {
                    continue;
                }

                if ($fallbackDisplayLabel !== null && strtolower($entry['actor_display_name']) !== $fallbackDisplayLabel) {
                    continue;
                }

                if ($actorType !== '' && $entry['actor_type'] !== $actorType) {
                    continue;
                }

                if ($outcome === 'success' && !$entry['success']) {
                    continue;
                }

                if ($outcome === 'denied' && $entry['success']) {
                    continue;
                }

                $records[] = $entry;
                if (count($records) >= $limit) {
                    break;
                }
            }

            if (!$needsClientFilter && !$usedDisplayLabelFallback) {
                $totalCount = $serverTotal;
            }
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden(
                request: $request,
                message: $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'You do not have permission to view the audit log.',
            );
        } catch (ValidationException $exception) {
            $formErrors = RequestHelper::extractValidationMessages($exception);
            $status = 422;
            $usedServerOffset = false;
            $effectiveOffset = 0;
        }

        $agentCount = 0;
        $deniedCount = 0;
        $dryRunCount = 0;
        foreach ($records as $record) {
            if ($record['actor_type'] === ActorType::Agent->value) {
                ++$agentCount;
            }
            if (!$record['success']) {
                ++$deniedCount;
            }
            if ($record['dry_run']) {
                ++$dryRunCount;
            }
        }

        $hasActiveFilters = $actorType !== ''
            || $actorFilter !== ''
            || $operation !== ''
            || $outcome !== ''
            || $correlationId !== ''
            || !$mutationsOnly
            || $limit !== self::DEFAULT_LIMIT;

        $baseFilterParams = [
            'actor_type' => $actorType,
            'actor_id' => $actorFilter,
            'operation' => $operation,
            'outcome' => $outcome,
            'correlation_id' => $correlationId,
            'limit' => $limit !== self::DEFAULT_LIMIT ? (string) $limit : '',
        ];

        $toggleMutationsUrl = self::buildAuditUrl([
            ...$baseFilterParams,
            'mutations_only' => $mutationsOnly ? '0' : '1',
        ]);

        $canPaginate = $usedServerOffset && $totalCount !== null;
        $hasPrev = $canPaginate && $effectiveOffset > 0;
        $prevOffset = max(0, $effectiveOffset - $limit);
        $hasNext = $canPaginate && ($effectiveOffset + count($records)) < $totalCount;
        $nextOffset = $effectiveOffset + $limit;
        $totalPages = $totalCount !== null ? max(1, (int) ceil($totalCount / $limit)) : 1;
        $currentPage = min($totalPages, intdiv($effectiveOffset, $limit) + 1);
        $showingFrom = $records !== [] ? $effectiveOffset + 1 : 0;
        $showingTo = $records !== []
            ? ($totalCount !== null ? min($totalCount, $effectiveOffset + count($records)) : $effectiveOffset + count($records))
            : 0;
        $paginationParams = [
            ...$baseFilterParams,
            'mutations_only' => $mutationsOnly ? '1' : '0',
        ];

        return $this->responder->renderPage(
            request: $request,
            template: 'audit/index.html.twig',
            pageTitle: 'Audit Log',
            context: [
                'form_errors' => $formErrors,
                'filters' => [
                    'actor_type' => $actorType,
                    'actor_id' => $actorFilter,
                    'operation' => $operation,
                    'outcome' => $outcome,
                    'correlation_id' => $correlationId,
                    'mutations_only' => $mutationsOnly,
                    'limit' => $limit,
                    'offset' => $effectiveOffset,
                ],
                'actor_options' => $knownActors['options'],
                'operation_options' => $operationOptions,
                'toggle_mutations_url' => $toggleMutationsUrl,
                'has_active_filters' => $hasActiveFilters,
                'records' => $records,
                'record_count' => count($records),
                'total_count' => $totalCount,
                'agent_count' => $agentCount,
                'denied_count' => $deniedCount,
                'dry_run_count' => $dryRunCount,
                'pagination' => [
                    'has_prev' => $hasPrev,
                    'prev_offset' => $prevOffset,
                    'prev_url' => $hasPrev
                        ? self::buildAuditUrl([
                            ...$paginationParams,
                            'offset' => $prevOffset > 0 ? (string) $prevOffset : '',
                        ])
                        : null,
                    'has_next' => $hasNext,
                    'next_offset' => $nextOffset,
                    'next_url' => $hasNext
                        ? self::buildAuditUrl([
                            ...$paginationParams,
                            'offset' => (string) $nextOffset,
                        ])
                        : null,
                    'showing_from' => $showingFrom,
                    'showing_to' => $showingTo,
                    'current_page' => $currentPage,
                    'total_pages' => $totalPages,
                ],
            ],
            status: $status,
        );
    }

    /**
     * @param array<array-key, mixed> $rawRecord
     *
     * @return array{
     *     id: string,
     *     occurred_at: string,
     *     actor_id: string,
     *     actor_display_name: string,
     *     actor_type: string,
     *     actor_label: string,
     *     on_behalf_of: ?string,
     *     on_behalf_of_label: ?string,
     *     session_id: ?string,
     *     operation: string,
     *     target: ?string,
     *     dry_run: bool,
     *     success: bool,
     *     correlation_id: string,
     *     stage: ?string,
     *     error: ?string,
     *     is_rbac_denial: bool,
     *     missing_permissions: list<string>,
     *     required_permissions: list<string>,
     *     replayed: bool,
     * }
     */
    private function normalizeAuditRecord(array $rawRecord): array
    {
        $metadata = is_array($rawRecord['metadata'] ?? null) ? $rawRecord['metadata'] : [];
        $stage = is_string($metadata['stage'] ?? null) && $metadata['stage'] !== '' ? $metadata['stage'] : null;
        $exception = is_string($metadata['exception'] ?? null) && $metadata['exception'] !== '' ? $metadata['exception'] : null;
        $error = is_string($metadata['error'] ?? null) && $metadata['error'] !== '' ? $metadata['error'] : null;
        $replayed = (bool) ($metadata['replayed'] ?? false);

        $actorId = is_string($rawRecord['actor_id'] ?? null) ? $rawRecord['actor_id'] : '';
        $actorType = is_string($rawRecord['actor_type'] ?? null) ? $rawRecord['actor_type'] : '';
        $onBehalfOf = is_string($rawRecord['on_behalf_of'] ?? null) && $rawRecord['on_behalf_of'] !== ''
            ? $rawRecord['on_behalf_of']
            : null;
        $success = (bool) ($rawRecord['success'] ?? false);

        $isRbacDenial = !$success && (
            $stage === 'authorization'
            || ($exception !== null && is_a($exception, AuthorizationException::class, true))
        );

        return [
            'id' => is_string($rawRecord['id'] ?? null) ? $rawRecord['id'] : '',
            'occurred_at' => is_string($rawRecord['occurred_at'] ?? null) ? $rawRecord['occurred_at'] : '',
            'actor_id' => $actorId,
            'actor_display_name' => $this->resolveActorLabel($actorId, $actorType),
            'actor_type' => $actorType,
            'actor_label' => match ($actorType) {
                ActorType::Agent->value => 'AI Agent',
                ActorType::Human->value => 'Human',
                ActorType::System->value => 'System',
                default => ucfirst($actorType !== '' ? $actorType : 'Unknown'),
            },
            'on_behalf_of' => $onBehalfOf,
            'on_behalf_of_label' => $onBehalfOf !== null
                ? $this->resolveActorLabel($onBehalfOf, ActorType::Human->value)
                : null,
            'session_id' => is_string($rawRecord['session_id'] ?? null) && $rawRecord['session_id'] !== ''
                ? $rawRecord['session_id']
                : null,
            'operation' => is_string($rawRecord['operation'] ?? null) ? $rawRecord['operation'] : '',
            'target' => is_string($rawRecord['target'] ?? null) && $rawRecord['target'] !== ''
                ? $rawRecord['target']
                : null,
            'dry_run' => (bool) ($rawRecord['dry_run'] ?? false),
            'success' => $success,
            'correlation_id' => is_string($rawRecord['correlation_id'] ?? null) ? $rawRecord['correlation_id'] : '',
            'stage' => $stage,
            'error' => $error,
            'is_rbac_denial' => $isRbacDenial,
            'missing_permissions' => $error !== null ? self::extractPermissionList($error, 'Missing required permissions:') : [],
            'required_permissions' => $error !== null ? self::extractPermissionList($error, 'Required permissions:') : [],
            'replayed' => $replayed,
        ];
    }

    /**
     * Loads known users and AI agent tokens via OperationBus (strictly respecting RBAC)
     * to populate the native HTML `<datalist>` filter and warm the per-request label cache.
     *
     * @return array{
     *     options: list<array{value: string, label: string}>,
     *     known_ids: array<string, true>,
     *     label_to_ids: array<string, list<string>>,
     *     has_directory: bool,
     * }
     */
    private function loadKnownActors(ExecutionContext $context): array
    {
        /** @var list<array{id: string, display: string, kind: string}> $entries */
        $entries = [];
        $preloadLabels = [];
        $hasUsersDirectory = false;
        $hasTokensDirectory = false;

        try {
            $usersResult = $this->operationBus->execute(new OperationRequest(
                operation: 'user.list',
                input: ['limit' => self::MAX_LIMIT],
                context: $context,
            ));
            $hasUsersDirectory = true;
            $rawUsers = is_array($usersResult->data['users'] ?? null) ? $usersResult->data['users'] : [];
            foreach ($rawUsers as $rawUser) {
                if (!is_array($rawUser)) {
                    continue;
                }

                $id = is_string($rawUser['id'] ?? null) ? trim($rawUser['id']) : '';
                if ($id === '') {
                    continue;
                }

                $username = is_string($rawUser['username'] ?? null) ? trim($rawUser['username']) : '';
                $display = $username !== '' ? $username : $id;
                $preloadLabels[$id] = $display;
                $entries[] = ['id' => $id, 'display' => $display, 'kind' => 'Human'];
            }
        } catch (AuthorizationException|OperationNotFoundException) {
            // Gracefully skip user directory if actor lacks user.read.
        }

        try {
            $tokensResult = $this->operationBus->execute(new OperationRequest(
                operation: 'agent_token.list',
                input: ['limit' => self::MAX_LIMIT],
                context: $context,
            ));
            $hasTokensDirectory = true;
            $rawTokens = is_array($tokensResult->data['tokens'] ?? null) ? $tokensResult->data['tokens'] : [];
            foreach ($rawTokens as $rawToken) {
                if (!is_array($rawToken)) {
                    continue;
                }

                $id = is_string($rawToken['id'] ?? null) ? trim($rawToken['id']) : '';
                if ($id === '') {
                    continue;
                }

                $name = is_string($rawToken['name'] ?? null) ? trim($rawToken['name']) : '';
                $display = $name !== '' ? $name : $id;
                $preloadLabels[$id] = $display;
                $entries[] = ['id' => $id, 'display' => $display, 'kind' => 'AI Agent'];
            }
        } catch (AuthorizationException|OperationNotFoundException) {
            // Gracefully skip agent token directory if actor lacks agent_token.read.
        }

        if ($preloadLabels !== []) {
            $this->actorLabelResolver?->preload($preloadLabels);
        }

        $knownIds = ['system' => true];
        /** @var array<string, list<string>> $labelToIds */
        $labelToIds = [];
        foreach ($entries as $entry) {
            $knownIds[$entry['id']] = true;
            $lowerLabel = strtolower($entry['display']);
            $labelToIds[$lowerLabel] ??= [];
            if (!in_array($entry['id'], $labelToIds[$lowerLabel], true)) {
                $labelToIds[$lowerLabel][] = $entry['id'];
            }
        }

        $options = [];
        foreach ($entries as $entry) {
            $lowerLabel = strtolower($entry['display']);
            $isUniqueLabel = count($labelToIds[$lowerLabel] ?? []) === 1;
            $options[] = [
                'value' => $isUniqueLabel ? $entry['display'] : $entry['id'],
                'label' => sprintf('%s (%s — %s)', $entry['display'], $entry['kind'], $entry['id']),
            ];
        }
        $options[] = [
            'value' => ActorType::System->value,
            'label' => 'system (System)',
        ];

        return [
            'options' => $options,
            'known_ids' => $knownIds,
            'label_to_ids' => $labelToIds,
            'has_directory' => $hasUsersDirectory && $hasTokensDirectory,
        ];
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
    private static function extractPermissionList(string $errorMessage, string $marker): array
    {
        $pos = strpos($errorMessage, $marker);
        if ($pos === false) {
            return [];
        }

        $tail = trim(substr($errorMessage, $pos + strlen($marker)));
        $sentenceEnd = strpos($tail, '. ');
        if ($sentenceEnd !== false) {
            $tail = substr($tail, 0, $sentenceEnd);
        }
        $tail = rtrim($tail, '. ');

        if ($tail === '') {
            return [];
        }

        $permissions = [];
        foreach (explode(',', $tail) as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $permissions[] = $trimmed;
            }
        }

        return array_values(array_unique($permissions));
    }

    /**
     * @param list<string> $allowed
     */
    private static function normalizeEnumQuery(mixed $value, array $allowed): string
    {
        if (!is_string($value)) {
            return '';
        }

        $normalized = strtolower(trim($value));

        return in_array($normalized, $allowed, true) ? $normalized : '';
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function resolveMutationsOnly(array $query, string $operation, string $correlationId): bool
    {
        if (array_key_exists('mutations_only', $query)) {
            $raw = $query['mutations_only'];

            return is_string($raw) && in_array(strtolower(trim($raw)), ['1', 'true', 'on', 'yes'], true);
        }

        if ($correlationId !== '') {
            return false;
        }

        if ($operation !== '' && !$this->isMutatingOperation($operation)) {
            return false;
        }

        return true;
    }

    private function isMutatingOperation(string $operationName): bool
    {
        return AuditListQueryHelper::isMutatingOperation($operationName, $this->operationRegistry);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function loadOperationOptions(): array
    {
        if ($this->operationRegistry === null) {
            return [];
        }

        $operations = $this->operationRegistry->all();
        ksort($operations, SORT_STRING);

        $options = [];
        foreach ($operations as $name => $operation) {
            $meta = $operation->metadata();
            $options[] = [
                'value' => $name,
                'label' => sprintf('%s (%s)', $name, $meta->mutatesState ? 'mutation' : 'read'),
            ];
        }

        return $options;
    }

    /**
     * @param array<string, string> $params
     */
    private static function buildAuditUrl(array $params): string
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            if ($value !== '') {
                $filtered[$key] = $value;
            }
        }

        return '/admin/audit' . ($filtered !== [] ? '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986) : '');
    }

    private static function normalizeLimit(mixed $value): int
    {
        if (is_int($value)) {
            return min(self::MAX_LIMIT, max(1, $value));
        }

        if (is_string($value) && trim($value) !== '' && ctype_digit(trim($value))) {
            return min(self::MAX_LIMIT, max(1, (int) trim($value)));
        }

        return self::DEFAULT_LIMIT;
    }

    private static function normalizeOffset(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && trim($value) !== '' && ctype_digit(trim($value))) {
            return max(0, (int) trim($value));
        }

        return 0;
    }
}
