<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\User\Security\ActorLabelResolver;
use PhrameCms\User\Security\AuthenticatedActor;

/**
 * Shared discovery, directory lookup, and permission/scope catalog helper used by
 * `UserAccessAdminController`, `RoleAccessAdminController`, and `AgentTokenAdminController`.
 */
final readonly class AccessControlCatalog
{
    public const int LIST_LIMIT = 200;
    public const string ADMIN_ROLE_ID = 'role_admin';
    public const string ANONYMOUS_ROLE_NAME = 'anonymous';
    public const string ANONYMOUS_ROLE_LABEL = 'Anonymous Visitor';

    /** @var list<string> */
    public const array PROTECTED_SYSTEM_ROLE_IDS = [
        self::ADMIN_ROLE_ID,
        AuthenticatedActor::ANONYMOUS_ROLE_ID,
    ];

    /** @var list<string> */
    private const array ROLE_ENTITY_ACTIONS = [
        'read',
        'read_published',
        'create',
        'update',
        'delete',
        'transition',
    ];

    /** @var list<string> */
    private const array AGENT_ENTITY_ACTIONS = [
        'read',
        'create',
        'update',
        'transition',
    ];

    /** @var array<string, string> */
    private const array ENTITY_ACTION_DESCRIPTIONS = [
        'read' => 'View %s items',
        'read_published' => 'View published %s items',
        'create' => 'Create %s items',
        'update' => 'Edit %s items',
        'delete' => 'Delete %s items',
        'transition' => 'Change %s workflow states',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?OperationRegistry $operationRegistry = null,
    ) {}

    public function hasOperation(string $operationName): bool
    {
        return $this->operationRegistry !== null && $this->operationRegistry->has($operationName);
    }

    public function resolveActorLabel(?string $actorId, ?string $actorType = null): ?string
    {
        if ($actorId === null) {
            return null;
        }

        return $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolveNullable($actorId, $actorType)
            : $actorId;
    }

    public static function isProtectedSystemRole(string $roleId): bool
    {
        return in_array($roleId, self::PROTECTED_SYSTEM_ROLE_IDS, true);
    }

    public static function isAnonymousRole(string $roleId): bool
    {
        return $roleId === AuthenticatedActor::ANONYMOUS_ROLE_ID;
    }

    public static function isSafeAnonymousPermission(string $permission): bool
    {
        return str_ends_with($permission, '.read_published')
            && $permission !== '.read_published'
            && !str_contains($permission, '*');
    }

    /**
     * Filters role permission groups to safe `*.read_published` permissions suitable for
     * the built-in anonymous visitor role (`role_anonymous`), dropping empty groups.
     *
     * @param list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }> $groups
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }>
     */
    public static function filterAnonymousRolePermissionGroups(array $groups): array
    {
        $filtered = [];
        foreach ($groups as $group) {
            $safeItems = array_values(array_filter(
                $group['items'],
                static fn(array $item): bool => self::isSafeAnonymousPermission($item['value']),
            ));
            if ($safeItems === []) {
                continue;
            }

            $filtered[] = [
                'id' => $group['id'],
                'label' => $group['label'],
                'description' => $group['id'] === 'content_entities'
                    ? 'Read-only access to published entities for unauthenticated public visitors.'
                    : $group['description'],
                'items' => $safeItems,
            ];
        }

        return $filtered;
    }

    /**
     * Discovers defined entity types and their bundles via `entity.schema` when the actor is permitted,
     * falling back to `['content' => []]` if the schema is empty or inaccessible.
     *
     * @return array<string, list<string>>
     */
    public function discoverEntityBundles(ExecutionContext $context): array
    {
        /** @var array<string, list<string>> $discovered */
        $discovered = [];

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: $context,
            ));
            $schemas = $result->data['schemas'] ?? null;
            if (is_array($schemas)) {
                foreach ($schemas as $entityType => $bundleMap) {
                    if (!is_string($entityType) || trim($entityType) === '') {
                        continue;
                    }

                    $typeId = trim($entityType);
                    $bundles = $discovered[$typeId] ?? [];
                    if (is_array($bundleMap)) {
                        foreach (array_keys($bundleMap) as $bundleId) {
                            if (is_string($bundleId) && trim($bundleId) !== '') {
                                $bundles[] = trim($bundleId);
                            }
                        }
                    }

                    $bundles = array_values(array_unique($bundles));
                    sort($bundles, SORT_STRING);
                    $discovered[$typeId] = $bundles;
                }
            }
        } catch (AuthorizationException|OperationNotFoundException) {
            return ['content' => []];
        }

        if ($discovered === []) {
            return ['content' => []];
        }

        uksort(
            $discovered,
            static function (string $a, string $b): int {
                if ($a === 'content' && $b !== 'content') {
                    return -1;
                }
                if ($b === 'content' && $a !== 'content') {
                    return 1;
                }

                return strcmp($a, $b);
            },
        );

        return $discovered;
    }

    /**
     * Discovers defined entity types via `entity.schema` when the actor is permitted,
     * falling back to `['content']` if the schema is empty or inaccessible.
     *
     * @return list<string>
     */
    public function discoverEntityTypes(ExecutionContext $context): array
    {
        return array_keys($this->discoverEntityBundles($context));
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     label: string,
     *     permissions: list<string>,
     * }>
     *
     * @throws AuthorizationException
     */
    public function loadRoles(ExecutionContext $context, bool $throwOnForbidden): array
    {
        $roles = [];

        try {
            $rolesResult = $this->operationBus->execute(new OperationRequest(
                operation: 'role.list',
                input: ['limit' => self::LIST_LIMIT],
                context: $context,
            ));
            $rawRoles = is_array($rolesResult->data['roles'] ?? null) ? $rolesResult->data['roles'] : [];
            foreach ($rawRoles as $rawRole) {
                if (!is_array($rawRole)) {
                    continue;
                }

                $roles[] = [
                    'id' => is_string($rawRole['id'] ?? null) ? $rawRole['id'] : '',
                    'name' => is_string($rawRole['name'] ?? null) ? $rawRole['name'] : '',
                    'label' => is_string($rawRole['label'] ?? null) ? $rawRole['label'] : '',
                    'permissions' => self::extractStringArray($rawRole['permissions'] ?? null),
                ];
            }
        } catch (AuthorizationException $exception) {
            if ($throwOnForbidden) {
                throw $exception;
            }
        } catch (OperationNotFoundException) {
            return [];
        }

        return $roles;
    }

    /**
     * @return list<array{
     *     id: string,
     *     username: string,
     *     email: string,
     *     label: string,
     * }>
     */
    public function loadUserOptions(ExecutionContext $context): array
    {
        $options = [];
        $preloadLabels = [];

        try {
            $usersResult = $this->operationBus->execute(new OperationRequest(
                operation: 'user.list',
                input: ['limit' => self::LIST_LIMIT],
                context: $context,
            ));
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
                $email = is_string($rawUser['email'] ?? null) ? trim($rawUser['email']) : '';
                $displayName = $username !== '' ? $username : $id;

                $preloadLabels[$id] = $displayName;
                $options[] = [
                    'id' => $id,
                    'username' => $displayName,
                    'email' => $email,
                    'label' => $email !== '' ? sprintf('%s (%s)', $displayName, $email) : $displayName,
                ];
            }
        } catch (AuthorizationException|OperationNotFoundException) {
            return [];
        }

        if ($preloadLabels !== []) {
            $this->actorLabelResolver?->preload($preloadLabels, ActorType::Human->value);
        }

        return $options;
    }

    /**
     * @param list<string> $entityTypes
     * @param array<string, list<string>> $bundlesByEntityType
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }>
     */
    public static function buildRolePermissionGroups(array $entityTypes, array $bundlesByEntityType = []): array
    {
        $entityItems = [];
        foreach ($entityTypes as $entityType) {
            $typeLabel = self::humanizeEntityType($entityType);
            foreach (self::ROLE_ENTITY_ACTIONS as $action) {
                $entityItems[] = [
                    'value' => sprintf('entity.%s.%s', $entityType, $action),
                    'description' => sprintf(self::ENTITY_ACTION_DESCRIPTIONS[$action], $typeLabel),
                ];
            }

            foreach (self::extractStringArray($bundlesByEntityType[$entityType] ?? null) as $bundle) {
                $bundleLabel = self::humanizeEntityType($bundle);
                $entityItems[] = [
                    'value' => sprintf('entity.%s.%s.read_published', $entityType, $bundle),
                    'description' => sprintf('View published %s (%s) items', $bundleLabel, $typeLabel),
                ];
            }
        }

        return [
            [
                'id' => 'content_entities',
                'label' => 'Content & Entities',
                'description' => 'Read, create, edit, delete, and transition entities across defined entity types.',
                'items' => $entityItems,
            ],
            [
                'id' => 'schema_modeling',
                'label' => 'Schema & Modeling',
                'description' => 'Inspect compiled JSON Schemas and manage entity types, bundles, and fields.',
                'items' => [
                    ['value' => 'schema.read', 'description' => 'Inspect entity types, bundles, and JSON Schemas'],
                    ['value' => 'schema.modify', 'description' => 'Create and modify entity types, bundles, and fields'],
                ],
            ],
            [
                'id' => 'config_sync',
                'label' => 'Configuration Sync',
                'description' => 'Read, update, export, import, and roll back system configuration.',
                'items' => [
                    ['value' => 'config.read', 'description' => 'Read active configuration, diffs, and snapshots'],
                    ['value' => 'config.write', 'description' => 'Update configuration objects such as Appearance settings'],
                    ['value' => 'config.export', 'description' => 'Export active configuration to sync storage'],
                    ['value' => 'config.import', 'description' => 'Import configuration from sync storage and roll back snapshots'],
                ],
            ],
            [
                'id' => 'users_roles',
                'label' => 'Users & Roles',
                'description' => 'View and manage human accounts, credentials, and RBAC roles.',
                'items' => [
                    ['value' => 'user.read', 'description' => 'View user accounts'],
                    ['value' => 'user.write', 'description' => 'Create user accounts and set passwords'],
                    ['value' => 'user.admin', 'description' => 'Assign RBAC roles to users'],
                    ['value' => 'role.read', 'description' => 'View RBAC roles and permissions'],
                    ['value' => 'role.admin', 'description' => 'Create RBAC roles'],
                ],
            ],
            [
                'id' => 'ai_audit',
                'label' => 'AI Governance & Audit',
                'description' => 'Manage scoped AI Agent Tokens and inspect the immutable audit trail.',
                'items' => [
                    ['value' => 'agent_token.read', 'description' => 'View issued AI Agent Tokens'],
                    ['value' => 'agent_token.write', 'description' => 'Mint and revoke AI Agent Tokens'],
                    ['value' => 'audit.read', 'description' => 'View the immutable audit log'],
                ],
            ],
            [
                'id' => 'logging_diagnostics',
                'label' => 'Logging & Diagnostics',
                'description' => 'Inspect operational system logs, prune log storage, and configure logging settings.',
                'items' => [
                    ['value' => 'log.read', 'description' => 'View operational system logs'],
                    ['value' => 'log.admin', 'description' => 'Prune system logs and configure logging settings'],
                ],
            ],
            [
                'id' => 'proposals',
                'label' => 'Proposals',
                'description' => 'Submit, inspect, and review human-in-the-loop change proposals.',
                'items' => [
                    ['value' => 'proposal.read', 'description' => 'View proposals and proposed diffs'],
                    ['value' => 'proposal.create', 'description' => 'Submit new change proposals'],
                    ['value' => 'proposal.review', 'description' => 'Approve, force-approve, or reject proposals'],
                ],
            ],
        ];
    }

    /**
     * @param list<string> $entityTypes
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }>
     */
    public static function buildAgentScopeGroups(array $entityTypes): array
    {
        $entityItems = [];
        $proposalItems = [
            ['value' => 'proposal.read', 'description' => 'View proposals and proposed diffs'],
            ['value' => 'proposal.create', 'description' => 'Submit new change proposals'],
            ['value' => 'propose.schema.modify', 'description' => 'Propose schema changes for human review'],
            ['value' => 'propose.config.write', 'description' => 'Propose configuration updates for human review'],
        ];

        foreach ($entityTypes as $entityType) {
            $typeLabel = self::humanizeEntityType($entityType);
            foreach (self::AGENT_ENTITY_ACTIONS as $action) {
                $entityItems[] = [
                    'value' => sprintf('entity.%s.%s', $entityType, $action),
                    'description' => sprintf(self::ENTITY_ACTION_DESCRIPTIONS[$action], $typeLabel),
                ];
            }

            $proposalItems[] = [
                'value' => sprintf('propose.entity.%s.create', $entityType),
                'description' => sprintf('Propose creating %s items', $typeLabel),
            ];
            $proposalItems[] = [
                'value' => sprintf('propose.entity.%s.update', $entityType),
                'description' => sprintf('Propose updating %s items', $typeLabel),
            ];
        }

        return [
            [
                'id' => 'content_entities',
                'label' => 'Content & Entities',
                'description' => 'Direct read and editorial operations across defined entity types.',
                'items' => $entityItems,
            ],
            [
                'id' => 'schema_modeling',
                'label' => 'Schema & Modeling',
                'description' => 'Inspect compiled JSON Schemas for entity discovery.',
                'items' => [
                    ['value' => 'schema.read', 'description' => 'Inspect entity types, bundles, and JSON Schemas'],
                ],
            ],
            [
                'id' => 'config_sync',
                'label' => 'Configuration Sync',
                'description' => 'Read active configuration and inspect sync diffs.',
                'items' => [
                    ['value' => 'config.read', 'description' => 'Read active configuration, diffs, and snapshots'],
                ],
            ],
            [
                'id' => 'users_roles',
                'label' => 'Users & Roles',
                'description' => 'Read-only access to human user and role directories.',
                'items' => [
                    ['value' => 'user.read', 'description' => 'View user accounts'],
                    ['value' => 'role.read', 'description' => 'View RBAC roles and permissions'],
                ],
            ],
            [
                'id' => 'ai_audit',
                'label' => 'AI Governance & Audit',
                'description' => 'Inspect agent tokens and the immutable audit trail.',
                'items' => [
                    ['value' => 'agent_token.read', 'description' => 'View issued AI Agent Tokens'],
                    ['value' => 'audit.read', 'description' => 'View the immutable audit log'],
                ],
            ],
            [
                'id' => 'logging_diagnostics',
                'label' => 'Logging & Diagnostics',
                'description' => 'Inspect operational system logs and manage log retention.',
                'items' => [
                    ['value' => 'log.read', 'description' => 'View operational system logs'],
                    ['value' => 'log.admin', 'description' => 'Prune system logs and configure logging settings'],
                ],
            ],
            [
                'id' => 'proposals',
                'label' => 'Proposals',
                'description' => 'Submit dry-run validated change proposals without direct write access.',
                'items' => $proposalItems,
            ],
        ];
    }

    /**
     * @param list<string> $entityTypes
     *
     * @return list<array{id: string, label: string, description: string, scopes: list<string>}>
     */
    public static function buildAgentScopePresets(array $entityTypes): array
    {
        $editorialScopes = ['schema.read'];
        $proposalScopes = [
            'schema.read',
            'proposal.read',
            'proposal.create',
            'propose.schema.modify',
            'propose.config.write',
        ];
        $auditorScopes = [
            'schema.read',
            'config.read',
            'user.read',
            'role.read',
            'agent_token.read',
            'audit.read',
            'proposal.read',
        ];

        foreach ($entityTypes as $entityType) {
            $editorialScopes[] = sprintf('entity.%s.read', $entityType);
            $editorialScopes[] = sprintf('entity.%s.create', $entityType);
            $editorialScopes[] = sprintf('entity.%s.update', $entityType);

            $proposalScopes[] = sprintf('entity.%s.read', $entityType);
            $proposalScopes[] = sprintf('propose.entity.%s.create', $entityType);
            $proposalScopes[] = sprintf('propose.entity.%s.update', $entityType);

            $auditorScopes[] = sprintf('entity.%s.read', $entityType);
        }

        return [
            [
                'id' => 'editorial_drafter',
                'label' => 'Editorial Drafter',
                'description' => 'Read schemas and draft/edit content without publishing or deleting.',
                'scopes' => array_values(array_unique($editorialScopes)),
            ],
            [
                'id' => 'proposal_only',
                'label' => 'Proposal-Only Agent',
                'description' => 'Submit dry-run validated change proposals for human approval without direct writes.',
                'scopes' => array_values(array_unique($proposalScopes)),
            ],
            [
                'id' => 'read_only_auditor',
                'label' => 'Read-Only Auditor',
                'description' => 'Inspect content, schemas, config, access directory, and audit logs with zero writes.',
                'scopes' => array_values(array_unique($auditorScopes)),
            ],
        ];
    }

    /**
     * @param list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }> $groups
     *
     * @return list<string>
     */
    public static function flattenPermissionGroups(array $groups): array
    {
        $values = [];
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $values[] = $item['value'];
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    public static function extractStringArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return list<string>
     */
    public static function extractTokenList(mixed $selected, string $delimitedText = ''): array
    {
        $values = self::extractStringArray($selected);

        if (is_string($selected) && trim($selected) !== '') {
            $delimitedText = $delimitedText !== '' ? $selected . "\n" . $delimitedText : $selected;
        }

        if ($delimitedText !== '') {
            $parts = preg_split('/[\r\n,]+/', $delimitedText);
            if (is_array($parts)) {
                foreach ($parts as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '') {
                        $values[] = $trimmed;
                    }
                }
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<string, string> $notices
     */
    public static function resolveStatusNotice(array $query, array $notices): ?string
    {
        $status = $query['status'] ?? null;
        if (!is_string($status)) {
            return null;
        }

        return $notices[$status] ?? null;
    }

    private static function humanizeEntityType(string $entityType): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $entityType));
    }
}
