<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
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
        private AdminResponder $responder,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-audit-index');
        $query = $request->getQueryParams();

        $actorType = self::normalizeEnumQuery($query['actor_type'] ?? null, self::ALLOWED_ACTOR_TYPES);
        $actorId = self::stringQuery($query, 'actor_id');
        $operation = self::stringQuery($query, 'operation');
        $outcome = self::normalizeEnumQuery($query['outcome'] ?? null, self::ALLOWED_OUTCOMES);
        $limit = self::normalizeLimit($query['limit'] ?? null);

        $needsClientFilter = $actorType !== '' || $outcome !== '';
        $input = [
            'limit' => $needsClientFilter ? self::MAX_LIMIT : $limit,
        ];
        if ($actorId !== '') {
            $input['actor_id'] = $actorId;
        }
        if ($operation !== '') {
            $input['operation'] = $operation;
        }

        $formErrors = [];
        $status = 200;
        $records = [];

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'audit.list',
                input: $input,
                context: $context,
            ));

            $rawRecords = is_array($result->data['records'] ?? null) ? $result->data['records'] : [];
            foreach ($rawRecords as $rawRecord) {
                if (!is_array($rawRecord)) {
                    continue;
                }

                $entry = self::normalizeAuditRecord($rawRecord);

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
        } catch (AuthorizationException $exception) {
            return $this->responder->error(
                request: $request,
                status: 403,
                title: 'Permission Denied',
                message: $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : 'You do not have permission to view the audit log.',
            );
        } catch (ValidationException $exception) {
            $formErrors = self::extractValidationMessages($exception);
            $status = 422;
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

        $hasActiveFilters = $actorType !== '' || $actorId !== '' || $operation !== '' || $outcome !== '' || $limit !== self::DEFAULT_LIMIT;

        return $this->responder->renderPage(
            request: $request,
            template: 'audit/index.html.twig',
            pageTitle: 'Audit Log',
            context: [
                'form_errors' => $formErrors,
                'filters' => [
                    'actor_type' => $actorType,
                    'actor_id' => $actorId,
                    'operation' => $operation,
                    'outcome' => $outcome,
                    'limit' => $limit,
                ],
                'has_active_filters' => $hasActiveFilters,
                'records' => $records,
                'record_count' => count($records),
                'agent_count' => $agentCount,
                'denied_count' => $deniedCount,
                'dry_run_count' => $dryRunCount,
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
     *     actor_type: string,
     *     actor_label: string,
     *     on_behalf_of: ?string,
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
    private static function normalizeAuditRecord(array $rawRecord): array
    {
        $metadata = is_array($rawRecord['metadata'] ?? null) ? $rawRecord['metadata'] : [];
        $stage = is_string($metadata['stage'] ?? null) && $metadata['stage'] !== '' ? $metadata['stage'] : null;
        $exception = is_string($metadata['exception'] ?? null) && $metadata['exception'] !== '' ? $metadata['exception'] : null;
        $error = is_string($metadata['error'] ?? null) && $metadata['error'] !== '' ? $metadata['error'] : null;
        $replayed = (bool) ($metadata['replayed'] ?? false);

        $actorType = is_string($rawRecord['actor_type'] ?? null) ? $rawRecord['actor_type'] : '';
        $success = (bool) ($rawRecord['success'] ?? false);

        $isRbacDenial = !$success && (
            $stage === 'authorization'
            || ($exception !== null && is_a($exception, AuthorizationException::class, true))
        );

        return [
            'id' => is_string($rawRecord['id'] ?? null) ? $rawRecord['id'] : '',
            'occurred_at' => is_string($rawRecord['occurred_at'] ?? null) ? $rawRecord['occurred_at'] : '',
            'actor_id' => is_string($rawRecord['actor_id'] ?? null) ? $rawRecord['actor_id'] : '',
            'actor_type' => $actorType,
            'actor_label' => match ($actorType) {
                ActorType::Agent->value => 'AI Agent',
                ActorType::Human->value => 'Human',
                ActorType::System->value => 'System',
                default => ucfirst($actorType !== '' ? $actorType : 'Unknown'),
            },
            'on_behalf_of' => is_string($rawRecord['on_behalf_of'] ?? null) && $rawRecord['on_behalf_of'] !== ''
                ? $rawRecord['on_behalf_of']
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

    private function createExecutionContext(ServerRequestInterface $request, string $defaultCorrelationId): ExecutionContext
    {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        if (!$actorAttr instanceof ActorInterface) {
            throw new AdminException('Authenticated actor is required to view the audit log.');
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
     * @param array<array-key, mixed> $query
     */
    private static function stringQuery(array $query, string $key): string
    {
        $value = $query[$key] ?? null;

        return is_string($value) ? trim($value) : '';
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
}
