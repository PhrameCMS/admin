<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Navigation;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Admin\Navigation\CoreAdminMenuProvider;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\User\Security\AuthenticatedActor;

final class AdminMenuBuilderTest extends TestCase
{
    public function testCoreAdminMenuProviderDefinesExpectedItems(): void
    {
        $provider = new CoreAdminMenuProvider();
        $items = $provider->items();

        $summary = array_map(
            static fn(AdminMenuItem $item): array => $item->toArray(),
            $items,
        );

        self::assertSame([
            [
                'id' => 'dashboard',
                'label' => 'Dashboard',
                'path' => '/admin',
                'group' => 'overview',
                'weight' => 0,
                'requiredPermission' => null,
            ],
            [
                'id' => 'content',
                'label' => 'Content',
                'path' => '/admin/content',
                'group' => 'content',
                'weight' => 10,
                'requiredPermission' => 'schema.read',
            ],
            [
                'id' => 'proposals',
                'label' => 'Proposals',
                'path' => '/admin/proposals',
                'group' => 'content',
                'weight' => 15,
                'requiredPermission' => 'proposal.read',
            ],
            [
                'id' => 'schema',
                'label' => 'Schema Builder',
                'path' => '/admin/schema',
                'group' => 'structure',
                'weight' => 20,
                'requiredPermission' => 'schema.read',
            ],
            [
                'id' => 'config',
                'label' => 'Config Sync',
                'path' => '/admin/config',
                'group' => 'structure',
                'weight' => 30,
                'requiredPermission' => 'config.read',
            ],
            [
                'id' => 'users',
                'label' => 'Users',
                'path' => '/admin/users',
                'group' => 'system',
                'weight' => 40,
                'requiredPermission' => 'user.read',
            ],
            [
                'id' => 'roles',
                'label' => 'Roles',
                'path' => '/admin/roles',
                'group' => 'system',
                'weight' => 50,
                'requiredPermission' => 'role.read',
            ],
            [
                'id' => 'agent_tokens',
                'label' => 'AI Agent Tokens',
                'path' => '/admin/agent-tokens',
                'group' => 'system',
                'weight' => 60,
                'requiredPermission' => 'agent_token.read',
            ],
            [
                'id' => 'audit',
                'label' => 'Audit Log',
                'path' => '/admin/audit',
                'group' => 'system',
                'weight' => 70,
                'requiredPermission' => 'audit.read',
            ],
            [
                'id' => 'appearance',
                'label' => 'Appearance',
                'path' => '/admin/appearance',
                'group' => 'system',
                'weight' => 80,
                'requiredPermission' => 'config.read',
            ],
        ], $summary);
    }

    public function testBuildForActorFiltersByPolicyAndMarksActiveItem(): void
    {
        $actor = new AuthenticatedActor(
            id: 'user_editor',
            type: ActorType::Human,
            scopes: ['schema.read'],
        );

        $enforcer = $this->createScopeEnforcer();
        $builder = new AdminMenuBuilder([new CoreAdminMenuProvider()], $enforcer);

        $groups = $builder->buildForActor($actor, '/admin/content/content/article');

        self::assertCount(3, $groups);
        self::assertSame('overview', $groups[0]['group']);
        self::assertSame('Overview', $groups[0]['label']);
        self::assertFalse($groups[0]['items'][0]['active']);

        self::assertSame('content', $groups[1]['group']);
        self::assertSame('Content', $groups[1]['label']);
        self::assertCount(1, $groups[1]['items']);
        self::assertSame('content', $groups[1]['items'][0]['id']);
        self::assertTrue($groups[1]['items'][0]['active']);

        self::assertSame('structure', $groups[2]['group']);
        self::assertCount(1, $groups[2]['items']);
        self::assertSame('schema', $groups[2]['items'][0]['id']);
        self::assertFalse($groups[2]['items'][0]['active']);
    }

    public function testDashboardActiveOnlyOnExactAdminPathAndCustomGroupsSortedDeterministically(): void
    {
        $actor = new AuthenticatedActor(
            id: 'user_admin',
            type: ActorType::Human,
            scopes: ['*'],
        );

        $customProvider = new class implements AdminMenuProviderInterface {
            public function items(): array
            {
                return [
                    new AdminMenuItem(id: 'zeta', label: 'Zeta Tool', path: '/admin/zeta', group: 'media_tools', weight: 10),
                    new AdminMenuItem(id: 'alpha', label: 'Alpha Tool', path: '/admin/alpha', group: 'media_tools', weight: 10),
                    new AdminMenuItem(id: 'first', label: 'First Tool', path: '/admin/first', group: 'media_tools', weight: -5),
                    new AdminMenuItem(id: 'custom_a', label: 'Custom A', path: '/admin/a', group: 'analytics', weight: 0),
                ];
            }
        };

        $builder = new AdminMenuBuilder([new CoreAdminMenuProvider(), $customProvider], $this->createScopeEnforcer());
        $groups = $builder->buildForActor($actor, '/admin/');

        $groupNames = array_map(static fn(array $group): string => $group['group'], $groups);
        self::assertSame(['overview', 'content', 'structure', 'system', 'analytics', 'media_tools'], $groupNames);

        // Dashboard is active on /admin/
        self::assertTrue($groups[0]['items'][0]['active']);

        // Custom group labels & sorting
        self::assertSame('Analytics', $groups[4]['label']);
        self::assertSame('Media Tools', $groups[5]['label']);

        $mediaItemIds = array_map(static fn(array $item): string => $item['id'], $groups[5]['items']);
        self::assertSame(['first', 'alpha', 'zeta'], $mediaItemIds);
    }

    public function testActorWithNoPermissionsSeesOnlyDashboard(): void
    {
        $actor = new AuthenticatedActor(
            id: 'user_minimal',
            type: ActorType::Human,
            scopes: [],
        );

        $builder = new AdminMenuBuilder([new CoreAdminMenuProvider()], $this->createScopeEnforcer());
        $groups = $builder->buildForActor($actor, '/admin');

        self::assertCount(1, $groups);
        self::assertSame('overview', $groups[0]['group']);
        self::assertCount(1, $groups[0]['items']);
        self::assertSame('dashboard', $groups[0]['items'][0]['id']);
        self::assertTrue($groups[0]['items'][0]['active']);
    }

    public function testCoreAdminMenuProviderOmitsProposalsWhenOperationIsNotRegistered(): void
    {
        $emptyRegistry = new OperationRegistry();
        $providerWithoutProposals = new CoreAdminMenuProvider($emptyRegistry);
        $idsWithout = array_map(static fn(AdminMenuItem $item): string => $item->id, $providerWithoutProposals->items());
        self::assertNotContains('proposals', $idsWithout);

        $registryWithProposals = new OperationRegistry([
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'proposal.list',
                        description: 'Stub proposal list',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: ['proposal.read'],
                        mutatesState: false,
                        supportsDryRun: false,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult(data: [], dryRun: false);
                }
            },
        ]);

        $providerWithProposals = new CoreAdminMenuProvider($registryWithProposals);
        $idsWith = array_map(static fn(AdminMenuItem $item): string => $item->id, $providerWithProposals->items());
        self::assertContains('proposals', $idsWith);
    }

    private function createScopeEnforcer(): PolicyEnforcerInterface
    {
        return new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $scopes = $actor->scopes();
                if (in_array('*', $scopes, true)) {
                    return;
                }

                foreach ($requiredPermissions as $permission) {
                    if (!in_array($permission, $scopes, true)) {
                        throw AuthorizationException::denied(
                            actorId: $actor->id(),
                            operation: $operation,
                            requiredPermissions: $requiredPermissions,
                        );
                    }
                }
            }
        };
    }
}
