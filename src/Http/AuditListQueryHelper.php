<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Core\Operation\OperationRegistry;

final readonly class AuditListQueryHelper
{
    /**
     * Known non-mutating PhrameCMS operations used as a fallback when an operation
     * is not registered in the active OperationRegistry (e.g. historical audit rows
     * or registry-less controller construction).
     *
     * @var list<string>
     */
    public const array FALLBACK_READ_OPERATIONS = [
        'agent_token.list',
        'audit.list',
        'auth.whoami',
        'config.diff',
        'config.get',
        'config.list',
        'config.snapshots',
        'entity.get',
        'entity.list',
        'entity.references',
        'entity.revisions',
        'entity.schema',
        'proposal.get',
        'proposal.list',
        'role.list',
        'user.list',
    ];

    public static function inspectCapabilities(?OperationRegistry $operationRegistry): AuditListCapabilities
    {
        if ($operationRegistry === null || !$operationRegistry->has('audit.list')) {
            return new AuditListCapabilities();
        }

        $inputSchema = $operationRegistry->get('audit.list')->metadata()->inputSchema;
        $properties = is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [];

        return new AuditListCapabilities(
            actorType: array_key_exists('actor_type', $properties),
            success: array_key_exists('success', $properties),
            correlationId: array_key_exists('correlation_id', $properties),
            excludeOperations: array_key_exists('exclude_operations', $properties),
            offset: array_key_exists('offset', $properties),
        );
    }

    /**
     * Returns all known non-mutating operation names by combining the fallback list
     * with operations registered in OperationRegistry where mutatesState === false.
     * Any operation explicitly registered with mutatesState === true is never excluded.
     *
     * @return list<string>
     */
    public static function readOnlyOperations(?OperationRegistry $operationRegistry): array
    {
        /** @var array<string, true> $excluded */
        $excluded = [];
        foreach (self::FALLBACK_READ_OPERATIONS as $operationName) {
            $excluded[$operationName] = true;
        }

        if ($operationRegistry !== null) {
            foreach ($operationRegistry->all() as $name => $operation) {
                if ($operation->metadata()->mutatesState) {
                    unset($excluded[$name]);
                    continue;
                }

                $excluded[$name] = true;
            }
        }

        $operations = array_keys($excluded);
        sort($operations, SORT_STRING);

        return $operations;
    }

    public static function isMutatingOperation(string $operationName, ?OperationRegistry $operationRegistry): bool
    {
        if ($operationRegistry !== null && $operationRegistry->has($operationName)) {
            return $operationRegistry->get($operationName)->metadata()->mutatesState;
        }

        return !in_array($operationName, self::FALLBACK_READ_OPERATIONS, true);
    }
}
