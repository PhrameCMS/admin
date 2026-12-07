<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Navigation;

use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;

final readonly class CoreAdminMenuProvider implements AdminMenuProviderInterface
{
    public const int MAX_SIDEBAR_BUNDLES = 8;

    public function __construct(
        private ?OperationRegistry $operationRegistry = null,
        private ?OperationBus $operationBus = null,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    /**
     * @return list<AdminMenuItem>
     */
    public function items(): array
    {
        return $this->buildItems(contentChildren: [], pendingProposalsBadge: null);
    }

    /**
     * Builds core navigation items enriched for the authenticated actor:
     * - Auto-lists accessible content bundles under Content (capped at {@see self::MAX_SIDEBAR_BUNDLES}
     *   items with an "All Content Types" link to `/admin/content`).
     * - Attaches a live pending count badge to Proposals when pending proposals exist.
     *
     * All CMS reads execute strictly through {@see OperationBus} as the authenticated actor.
     *
     * @return list<AdminMenuItem>
     */
    public function itemsForActor(ActorInterface $actor): array
    {
        if ($this->operationBus === null) {
            return $this->items();
        }

        $context = new ExecutionContext(
            actor: $actor,
            correlationId: 'admin-menu',
        );

        $contentChildren = $this->resolveContentBundleChildren($actor, $context);
        $pendingBadge = $this->resolvePendingProposalsBadge($actor, $context);

        return $this->buildItems(
            contentChildren: $contentChildren,
            pendingProposalsBadge: $pendingBadge,
        );
    }

    /**
     * @param list<AdminMenuItem> $contentChildren
     *
     * @return list<AdminMenuItem>
     */
    private function buildItems(array $contentChildren, ?string $pendingProposalsBadge): array
    {
        $items = [
            new AdminMenuItem(
                id: 'dashboard',
                label: 'Dashboard',
                path: '/admin',
                group: 'overview',
                weight: 0,
                requiredPermission: null,
                icon: 'dashboard',
            ),
            new AdminMenuItem(
                id: 'content',
                label: 'Content',
                path: '/admin/content',
                group: 'content',
                weight: 10,
                requiredPermission: 'schema.read',
                icon: 'content',
                children: $contentChildren,
            ),
        ];

        if ($this->operationRegistry === null || $this->operationRegistry->has('proposal.list')) {
            $items[] = new AdminMenuItem(
                id: 'proposals',
                label: 'Proposals',
                path: '/admin/proposals',
                group: 'content',
                weight: 15,
                requiredPermission: 'proposal.read',
                icon: 'proposals',
                badge: $pendingProposalsBadge,
            );
        }

        return [
            ...$items,
            new AdminMenuItem(
                id: 'schema',
                label: 'Schema Builder',
                path: '/admin/schema',
                group: 'structure',
                weight: 20,
                requiredPermission: 'schema.read',
                icon: 'schema',
            ),
            new AdminMenuItem(
                id: 'config',
                label: 'Config Sync',
                path: '/admin/config',
                group: 'structure',
                weight: 30,
                requiredPermission: 'config.read',
                icon: 'config',
            ),
            new AdminMenuItem(
                id: 'users',
                label: 'Users',
                path: '/admin/users',
                group: 'system',
                weight: 40,
                requiredPermission: 'user.read',
                icon: 'users',
            ),
            new AdminMenuItem(
                id: 'roles',
                label: 'Roles',
                path: '/admin/roles',
                group: 'system',
                weight: 50,
                requiredPermission: 'role.read',
                icon: 'roles',
            ),
            new AdminMenuItem(
                id: 'agent_tokens',
                label: 'AI Agent Tokens',
                path: '/admin/agent-tokens',
                group: 'system',
                weight: 60,
                requiredPermission: 'agent_token.read',
                icon: 'agent_tokens',
            ),
            new AdminMenuItem(
                id: 'audit',
                label: 'Audit Log',
                path: '/admin/audit',
                group: 'system',
                weight: 70,
                requiredPermission: 'audit.read',
                icon: 'audit',
            ),
            new AdminMenuItem(
                id: 'appearance',
                label: 'Appearance',
                path: '/admin/appearance',
                group: 'system',
                weight: 80,
                requiredPermission: 'config.read',
                icon: 'appearance',
            ),
        ];
    }

    /**
     * @return list<AdminMenuItem>
     */
    private function resolveContentBundleChildren(ActorInterface $actor, ExecutionContext $context): array
    {
        if ($this->operationBus === null || !$this->isAllowed($actor, 'admin.menu.content', 'schema.read')) {
            return [];
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: $context,
            ));
        } catch (AuthorizationException|OperationNotFoundException) {
            return [];
        }

        $rawSchemas = is_array($result->data['schemas'] ?? null) ? $result->data['schemas'] : [];
        $bundles = [];

        foreach ($rawSchemas as $entityType => $bundleMap) {
            if (!is_string($entityType) || trim($entityType) === '' || !is_array($bundleMap)) {
                continue;
            }

            foreach ($bundleMap as $bundleId => $compiledSchema) {
                if (!is_string($bundleId) || trim($bundleId) === '' || !is_array($compiledSchema)) {
                    continue;
                }

                $matchedPermission = $this->resolveReadableBundlePermission($actor, $entityType, $bundleId);
                if ($matchedPermission === null) {
                    continue;
                }

                $title = is_string($compiledSchema['title'] ?? null) && trim($compiledSchema['title']) !== ''
                    ? trim($compiledSchema['title'])
                    : $bundleId;

                $bundles[] = [
                    'entity_type' => $entityType,
                    'bundle' => $bundleId,
                    'label' => $title,
                    'permission' => $matchedPermission,
                ];
            }
        }

        if ($bundles === []) {
            return [];
        }

        usort(
            $bundles,
            static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label'])
                ?: strcmp($a['entity_type'], $b['entity_type'])
                ?: strcmp($a['bundle'], $b['bundle']),
        );

        $visibleBundles = array_slice($bundles, 0, self::MAX_SIDEBAR_BUNDLES);
        $children = [];

        foreach ($visibleBundles as $index => $bundleInfo) {
            $children[] = new AdminMenuItem(
                id: sprintf('content.%s.%s', $bundleInfo['entity_type'], $bundleInfo['bundle']),
                label: $bundleInfo['label'],
                path: sprintf(
                    '/admin/content/%s/%s',
                    rawurlencode($bundleInfo['entity_type']),
                    rawurlencode($bundleInfo['bundle']),
                ),
                group: 'content',
                weight: $index,
                requiredPermission: $bundleInfo['permission'],
                icon: 'file',
            );
        }

        $children[] = new AdminMenuItem(
            id: 'content.all',
            label: 'All Content Types',
            path: '/admin/content',
            group: 'content',
            weight: 1000,
            requiredPermission: 'schema.read',
            icon: 'folder',
        );

        return $children;
    }

    /**
     * Resolves the bundle-scoped read permission matching {@see \PhrameCms\Entity\Operation\EntityListOperation}
     * (`entity.<entityType>.<bundle>.read` or `entity.<entityType>.<bundle>.read_published`),
     * or returns null when the actor cannot read the bundle.
     */
    private function resolveReadableBundlePermission(
        ActorInterface $actor,
        string $entityType,
        string $bundleId,
    ): ?string {
        $readPermission = sprintf('entity.%s.%s.read', $entityType, $bundleId);
        if ($this->policyEnforcer === null) {
            return $readPermission;
        }

        $operation = sprintf('admin.menu.content.%s.%s', $entityType, $bundleId);
        if ($this->isAllowed($actor, $operation, $readPermission)) {
            return $readPermission;
        }

        $readPublishedPermission = sprintf('entity.%s.%s.read_published', $entityType, $bundleId);
        if ($this->isAllowed($actor, $operation, $readPublishedPermission)) {
            return $readPublishedPermission;
        }

        return null;
    }

    private function isAllowed(ActorInterface $actor, string $operation, string $permission): bool
    {
        if ($this->policyEnforcer === null) {
            return true;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: $operation,
                requiredPermissions: [$permission],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function resolvePendingProposalsBadge(ActorInterface $actor, ExecutionContext $context): ?string
    {
        if ($this->operationBus === null || !$this->isAllowed($actor, 'admin.menu.proposals', 'proposal.read')) {
            return null;
        }

        if ($this->operationRegistry !== null && !$this->operationRegistry->has('proposal.list')) {
            return null;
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
        } catch (AuthorizationException|OperationNotFoundException) {
            return null;
        }

        $counts = is_array($result->data['counts'] ?? null) ? $result->data['counts'] : [];
        $fallbackTotal = is_int($result->data['total'] ?? null) ? $result->data['total'] : 0;
        $pending = is_int($counts['pending'] ?? null) ? $counts['pending'] : $fallbackTotal;

        return $pending > 0 ? (string) $pending : null;
    }
}
