<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Navigation;

use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Core\Operation\OperationRegistry;

final readonly class CoreAdminMenuProvider implements AdminMenuProviderInterface
{
    public function __construct(
        private ?OperationRegistry $operationRegistry = null,
    ) {}

    /**
     * @return list<AdminMenuItem>
     */
    public function items(): array
    {
        $items = [
            new AdminMenuItem(
                id: 'dashboard',
                label: 'Dashboard',
                path: '/admin',
                group: 'overview',
                weight: 0,
                requiredPermission: null,
            ),
            new AdminMenuItem(
                id: 'content',
                label: 'Content',
                path: '/admin/content',
                group: 'content',
                weight: 10,
                requiredPermission: 'schema.read',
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
            ),
            new AdminMenuItem(
                id: 'config',
                label: 'Config Sync',
                path: '/admin/config',
                group: 'structure',
                weight: 30,
                requiredPermission: 'config.read',
            ),
            new AdminMenuItem(
                id: 'users',
                label: 'Users',
                path: '/admin/users',
                group: 'system',
                weight: 40,
                requiredPermission: 'user.read',
            ),
            new AdminMenuItem(
                id: 'roles',
                label: 'Roles',
                path: '/admin/roles',
                group: 'system',
                weight: 50,
                requiredPermission: 'role.read',
            ),
            new AdminMenuItem(
                id: 'agent_tokens',
                label: 'AI Agent Tokens',
                path: '/admin/agent-tokens',
                group: 'system',
                weight: 60,
                requiredPermission: 'agent_token.read',
            ),
            new AdminMenuItem(
                id: 'audit',
                label: 'Audit Log',
                path: '/admin/audit',
                group: 'system',
                weight: 70,
                requiredPermission: 'audit.read',
            ),
            new AdminMenuItem(
                id: 'appearance',
                label: 'Appearance',
                path: '/admin/appearance',
                group: 'system',
                weight: 80,
                requiredPermission: 'config.read',
            ),
        ];
    }
}
