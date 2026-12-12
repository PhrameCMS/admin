<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\User\Security\ActorLabelResolver;

/**
 * Shared normalizer for raw `audit.list` records consumed by both `AuditAdminController`
 * and `DashboardController`.
 */
final readonly class AuditRecordNormalizer
{
    private function __construct() {}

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
    public static function normalize(array $rawRecord, ?ActorLabelResolver $actorLabelResolver = null): array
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
            'actor_display_name' => $actorLabelResolver !== null
                ? $actorLabelResolver->resolve($actorId, $actorType !== '' ? $actorType : null)
                : $actorId,
            'actor_type' => $actorType,
            'actor_label' => AdminPresenter::actorTypeLabel($actorType),
            'on_behalf_of' => $onBehalfOf,
            'on_behalf_of_label' => $onBehalfOf !== null
                ? ($actorLabelResolver !== null ? $actorLabelResolver->resolve($onBehalfOf, ActorType::Human->value) : $onBehalfOf)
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
}
