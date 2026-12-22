<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\AccessControlCatalog;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\ActorLabelResolver;
use PhrameCms\User\Security\AuthenticatedActor;

final class AccessControlCatalogTest extends TestCase
{
    public function testExtractsStringsTokenListsStatusNoticesAndPermissionGroups(): void
    {
        self::assertSame([], AccessControlCatalog::extractStringArray('not-array'));
        self::assertSame(
            ['a', 'b'],
            AccessControlCatalog::extractStringArray([' a ', '', '   ', 123, 'a', 'b']),
        );

        self::assertSame(
            ['role_1', 'role_2', 'role_3'],
            AccessControlCatalog::extractTokenList([' role_1 '], "role_2, role_1\nrole_3"),
        );
        self::assertSame(
            ['inline_a', 'inline_b', 'extra_c'],
            AccessControlCatalog::extractTokenList(' inline_a, inline_b ', 'extra_c'),
        );
        self::assertSame(
            ['only_extra'],
            AccessControlCatalog::extractTokenList('   ', 'only_extra'),
        );
        self::assertSame(
            ['only_selected'],
            AccessControlCatalog::extractTokenList(' only_selected ', ''),
        );

        self::assertSame(
            'Created.',
            AccessControlCatalog::resolveStatusNotice(['status' => 'created'], ['created' => 'Created.']),
        );
        self::assertNull(AccessControlCatalog::resolveStatusNotice(['status' => 'unknown'], ['created' => 'Created.']));
        self::assertNull(AccessControlCatalog::resolveStatusNotice(['status' => 42], ['created' => 'Created.']));

        $roleGroups = AccessControlCatalog::buildRolePermissionGroups(['content', 'media_asset']);
        self::assertCount(7, $roleGroups);
        $flatRolePerms = AccessControlCatalog::flattenPermissionGroups($roleGroups);
        self::assertContains('entity.content.read_published', $flatRolePerms);
        self::assertContains('entity.media_asset.read', $flatRolePerms);
        self::assertContains('entity.media_asset.read_published', $flatRolePerms);
        self::assertContains('entity.media_asset.delete', $flatRolePerms);
        self::assertContains('log.read', $flatRolePerms);
        self::assertContains('log.admin', $flatRolePerms);
        self::assertContains('proposal.review', $flatRolePerms);
        self::assertSame('entity.media_asset.read', $roleGroups[0]['items'][6]['value']);
        self::assertStringContainsString('Media Asset', $roleGroups[0]['items'][6]['description']);
        self::assertSame('entity.media_asset.read_published', $roleGroups[0]['items'][7]['value']);
        self::assertSame('View published Media Asset items', $roleGroups[0]['items'][7]['description']);

        $agentGroups = AccessControlCatalog::buildAgentScopeGroups(['media_asset']);
        self::assertCount(7, $agentGroups);
        $flatAgentScopes = AccessControlCatalog::flattenPermissionGroups($agentGroups);
        self::assertContains('entity.media_asset.update', $flatAgentScopes);
        self::assertContains('log.read', $flatAgentScopes);
        self::assertContains('log.admin', $flatAgentScopes);
        self::assertContains('propose.entity.media_asset.create', $flatAgentScopes);
        self::assertContains('propose.entity.media_asset.update', $flatAgentScopes);
        self::assertNotContains('entity.media_asset.delete', $flatAgentScopes);

        $presets = AccessControlCatalog::buildAgentScopePresets(['content', 'media_asset']);
        self::assertCount(3, $presets);
        self::assertSame('editorial_drafter', $presets[0]['id']);
        self::assertContains('entity.media_asset.create', $presets[0]['scopes']);
        self::assertSame('proposal_only', $presets[1]['id']);
        self::assertContains('propose.entity.media_asset.update', $presets[1]['scopes']);
        self::assertSame('read_only_auditor', $presets[2]['id']);
        self::assertContains('entity.media_asset.read', $presets[2]['scopes']);
        self::assertContains('audit.read', $presets[2]['scopes']);
        self::assertNotContains('log.read', $presets[2]['scopes']);
        self::assertNotContains('log.admin', $presets[2]['scopes']);
    }

    public function testLoggingPermissionsAreRegisteredDistinctlyFromAuditReadAndAssignable(): void
    {
        $roleGroups = AccessControlCatalog::buildRolePermissionGroups(['content']);
        $roleGroupsById = [];
        foreach ($roleGroups as $group) {
            $roleGroupsById[$group['id']] = $group;
        }

        self::assertArrayHasKey('ai_audit', $roleGroupsById);
        self::assertArrayHasKey('logging_diagnostics', $roleGroupsById);

        $auditRoleValues = array_column($roleGroupsById['ai_audit']['items'], 'value');
        self::assertContains('audit.read', $auditRoleValues);
        self::assertNotContains('log.read', $auditRoleValues);
        self::assertNotContains('log.admin', $auditRoleValues);

        self::assertSame('Logging & Diagnostics', $roleGroupsById['logging_diagnostics']['label']);
        self::assertSame(
            'Inspect operational system logs, prune log storage, and configure logging settings.',
            $roleGroupsById['logging_diagnostics']['description'],
        );
        self::assertSame(
            [
                ['value' => 'log.read', 'description' => 'View operational system logs'],
                ['value' => 'log.admin', 'description' => 'Prune system logs and configure logging settings'],
            ],
            $roleGroupsById['logging_diagnostics']['items'],
        );

        $agentGroups = AccessControlCatalog::buildAgentScopeGroups(['content']);
        $agentGroupsById = [];
        foreach ($agentGroups as $group) {
            $agentGroupsById[$group['id']] = $group;
        }

        self::assertArrayHasKey('ai_audit', $agentGroupsById);
        self::assertArrayHasKey('logging_diagnostics', $agentGroupsById);

        $auditAgentValues = array_column($agentGroupsById['ai_audit']['items'], 'value');
        self::assertContains('audit.read', $auditAgentValues);
        self::assertNotContains('log.read', $auditAgentValues);
        self::assertNotContains('log.admin', $auditAgentValues);

        self::assertSame('Logging & Diagnostics', $agentGroupsById['logging_diagnostics']['label']);
        self::assertSame(
            'Inspect operational system logs and manage log retention.',
            $agentGroupsById['logging_diagnostics']['description'],
        );
        self::assertSame(
            [
                ['value' => 'log.read', 'description' => 'View operational system logs'],
                ['value' => 'log.admin', 'description' => 'Prune system logs and configure logging settings'],
            ],
            $agentGroupsById['logging_diagnostics']['items'],
        );

        // Both permissions are assignable via standard token extraction
        self::assertSame(
            ['log.read', 'log.admin'],
            AccessControlCatalog::extractTokenList(['log.read', 'log.admin']),
        );
        self::assertSame(
            ['log.read', 'log.admin'],
            AccessControlCatalog::extractTokenList(['log.read'], 'log.admin'),
        );
    }

    public function testResolveActorLabelAndHasOperation(): void
    {
        $registry = new OperationRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        $now = new DateTimeImmutable('2026-12-12T06:00:00Z', new DateTimeZone('UTC'));
        $resolver = new ActorLabelResolver();
        $resolver->preloadUsers([
            new User(
                id: 'usr_1',
                username: 'alice',
                email: 'alice@example.test',
                active: true,
                roleIds: [],
                createdAt: $now,
                updatedAt: $now,
            ),
        ]);
        $resolver->preload(['usr_2' => 'bob']);

        $catalogWithResolver = new AccessControlCatalog($bus, $resolver, $registry);
        self::assertNull($catalogWithResolver->resolveActorLabel(null));
        self::assertSame('alice', $catalogWithResolver->resolveActorLabel('usr_1', 'human'));
        self::assertSame('bob', $catalogWithResolver->resolveActorLabel('usr_2'));
        self::assertFalse($catalogWithResolver->hasOperation('nonexistent.op'));

        $catalogWithoutResolver = new AccessControlCatalog($bus);
        self::assertSame('usr_1', $catalogWithoutResolver->resolveActorLabel('usr_1'));
        self::assertFalse($catalogWithoutResolver->hasOperation('nonexistent.op'));
    }

    public function testLoadUserOptionsPreloadsTypedHumanLabelsWithoutRepositoryLookups(): void
    {
        $now = new DateTimeImmutable('2026-12-13T10:00:00Z', new DateTimeZone('UTC'));
        /** @var array<string, int> $userCalls */
        $userCalls = [];
        /** @var array<string, int> $tokenCalls */
        $tokenCalls = [];

        $resolver = new ActorLabelResolver(
            $this->createSpyUserRepository([
                new User('usr_1', 'repo.alice', 'alice@example.test', true, [], $now, $now),
                new User('shared_id', 'repo.shared.human', 'shared@example.test', true, [], $now, $now),
            ], $userCalls),
            $this->createSpyAgentTokenRepository([
                new AgentToken('shared_id', 'repo.shared.agent', 'phm_agent_sh', ['user.read'], null, null, null, null, $now),
            ], $tokenCalls),
        );

        $registry = new OperationRegistry([
            self::stubListOperation('user.list', [
                'users' => [
                    ['id' => 'usr_1', 'username' => 'alice.from.list', 'email' => 'alice@example.test'],
                    ['id' => 'shared_id', 'username' => 'human.from.list', 'email' => 'shared@example.test'],
                ],
            ]),
        ]);
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        $catalog = new AccessControlCatalog($bus, $resolver, $registry);
        $context = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'usr_admin', type: ActorType::Human),
            correlationId: 'test-load-user-options',
        );

        $options = $catalog->loadUserOptions($context);
        self::assertCount(2, $options);
        self::assertSame('usr_1', $options[0]['id']);
        self::assertSame('alice.from.list', $options[0]['username']);

        // Typed human lookups hit the preloaded cache with zero user repository queries
        self::assertSame('alice.from.list', $catalog->resolveActorLabel('usr_1', ActorType::Human->value));
        self::assertSame('human.from.list', $catalog->resolveActorLabel('shared_id', ActorType::Human->value));
        self::assertSame([], $userCalls);
        self::assertSame([], $tokenCalls);

        // Agent lookup for colliding ID must not be polluted by human preload and hits the token repository
        self::assertSame('repo.shared.agent', $catalog->resolveActorLabel('shared_id', ActorType::Agent->value));
        self::assertSame([], $userCalls);
        self::assertSame(['shared_id' => 1], $tokenCalls);

        // Empty user list returns empty options cleanly without throwing or querying repos
        $emptyRegistry = new OperationRegistry([
            self::stubListOperation('user.list', ['users' => []]),
        ]);
        $emptyBus = new OperationBus(
            registry: $emptyRegistry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $emptyCatalog = new AccessControlCatalog($emptyBus, new ActorLabelResolver(), $emptyRegistry);
        self::assertSame([], $emptyCatalog->loadUserOptions($context));
    }

    public function testProtectedSystemRolesAndBundleScopedReadPublishedDiscovery(): void
    {
        self::assertTrue(AccessControlCatalog::isProtectedSystemRole(AccessControlCatalog::ADMIN_ROLE_ID));
        self::assertTrue(AccessControlCatalog::isProtectedSystemRole(AuthenticatedActor::ANONYMOUS_ROLE_ID));
        self::assertFalse(AccessControlCatalog::isProtectedSystemRole('role_editor'));
        self::assertFalse(AccessControlCatalog::isProtectedSystemRole(''));

        // Discover entity types and bundles deterministically (content first, then alphabetical; bundles sorted & deduped)
        $registry = new OperationRegistry([
            self::stubListOperation('entity.schema', [
                'schemas' => [
                    'taxonomy' => ['tag' => [], 'category' => []],
                    '  ' => ['ignored' => []],
                    'content' => ['page' => [], 'article' => [], '' => []],
                    'custom_block' => 'not-an-array',
                ],
            ]),
        ]);
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $catalog = new AccessControlCatalog($bus, null, $registry);
        $context = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'usr_admin', type: ActorType::Human),
            correlationId: 'test-discover-bundles',
        );

        $discovered = $catalog->discoverEntityBundles($context);
        self::assertSame(
            [
                'content' => ['article', 'page'],
                'custom_block' => [],
                'taxonomy' => ['category', 'tag'],
            ],
            $discovered,
        );
        self::assertSame(['content', 'custom_block', 'taxonomy'], $catalog->discoverEntityTypes($context));

        // Empty schema falls back to ['content' => []]
        $emptySchemaRegistry = new OperationRegistry([
            self::stubListOperation('entity.schema', ['schemas' => []]),
        ]);
        $emptySchemaBus = new OperationBus(
            registry: $emptySchemaRegistry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $emptySchemaCatalog = new AccessControlCatalog($emptySchemaBus, null, $emptySchemaRegistry);
        self::assertSame(['content' => []], $emptySchemaCatalog->discoverEntityBundles($context));
        self::assertSame(['content'], $emptySchemaCatalog->discoverEntityTypes($context));

        // Missing entity.schema operation falls back to ['content' => []]
        $noOpRegistry = new OperationRegistry();
        $noOpBus = new OperationBus(
            registry: $noOpRegistry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $noOpCatalog = new AccessControlCatalog($noOpBus, null, $noOpRegistry);
        self::assertSame(['content' => []], $noOpCatalog->discoverEntityBundles($context));

        // buildRolePermissionGroups emits both entity-type and bundle-scoped read_published items
        $groups = AccessControlCatalog::buildRolePermissionGroups(
            ['content', 'taxonomy'],
            [
                'content' => ['article', ' landing_page ', 'article', ''],
                'taxonomy' => ['tag'],
            ],
        );
        $contentItemsByValue = [];
        foreach ($groups[0]['items'] as $item) {
            $contentItemsByValue[$item['value']] = $item['description'];
        }

        self::assertSame('View published Content items', $contentItemsByValue['entity.content.read_published'] ?? null);
        self::assertSame('View published Article (Content) items', $contentItemsByValue['entity.content.article.read_published'] ?? null);
        self::assertSame('View published Landing Page (Content) items', $contentItemsByValue['entity.content.landing_page.read_published'] ?? null);
        self::assertSame('View published Taxonomy items', $contentItemsByValue['entity.taxonomy.read_published'] ?? null);
        self::assertSame('View published Tag (Taxonomy) items', $contentItemsByValue['entity.taxonomy.tag.read_published'] ?? null);

        // No duplicate entries for duplicate bundle names
        $allValues = array_column($groups[0]['items'], 'value');
        self::assertSame(array_values(array_unique($allValues)), $allValues);
    }

    public function testAnonymousRoleHelpersAndSafePermissionFiltering(): void
    {
        self::assertTrue(AccessControlCatalog::isAnonymousRole(AuthenticatedActor::ANONYMOUS_ROLE_ID));
        self::assertFalse(AccessControlCatalog::isAnonymousRole(AccessControlCatalog::ADMIN_ROLE_ID));
        self::assertFalse(AccessControlCatalog::isAnonymousRole('role_editor'));
        self::assertFalse(AccessControlCatalog::isAnonymousRole(''));

        self::assertTrue(AccessControlCatalog::isSafeAnonymousPermission('entity.content.read_published'));
        self::assertTrue(AccessControlCatalog::isSafeAnonymousPermission('entity.content.article.read_published'));
        self::assertTrue(AccessControlCatalog::isSafeAnonymousPermission('entity.taxonomy.tag.read_published'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('entity.content.read'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('entity.content.create'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('entity.content.delete'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('role.admin'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('*'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('entity.*.read_published'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('*.read_published'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('.read_published'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission('read_published'));
        self::assertFalse(AccessControlCatalog::isSafeAnonymousPermission(''));

        $groups = AccessControlCatalog::buildRolePermissionGroups(
            ['content', 'taxonomy'],
            [
                'content' => ['article', 'page'],
                'taxonomy' => ['tag'],
            ],
        );
        $groups[] = [
            'id' => 'custom_public',
            'label' => 'Custom Public',
            'description' => 'Custom published feeds.',
            'items' => [
                ['value' => 'feed.public.read_published', 'description' => 'Read public feed'],
                ['value' => 'feed.public.write', 'description' => 'Write public feed'],
            ],
        ];

        $filtered = AccessControlCatalog::filterAnonymousRolePermissionGroups($groups);
        self::assertCount(2, $filtered);
        self::assertSame('content_entities', $filtered[0]['id']);
        self::assertSame(
            'Read-only access to published entities for unauthenticated public visitors.',
            $filtered[0]['description'],
        );
        self::assertSame(
            [
                'entity.content.read_published',
                'entity.content.article.read_published',
                'entity.content.page.read_published',
                'entity.taxonomy.read_published',
                'entity.taxonomy.tag.read_published',
            ],
            array_column($filtered[0]['items'], 'value'),
        );

        self::assertSame('custom_public', $filtered[1]['id']);
        self::assertSame('Custom published feeds.', $filtered[1]['description']);
        self::assertSame(['feed.public.read_published'], array_column($filtered[1]['items'], 'value'));
    }

    /**
     * @param array<string, mixed> $responseData
     */
    private static function stubListOperation(string $name, array $responseData): OperationInterface
    {
        return new class ($name, $responseData) implements OperationInterface {
            /**
             * @param array<string, mixed> $responseData
             */
            public function __construct(
                private readonly string $name,
                private readonly array $responseData,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: $this->name,
                    description: 'Test stub operation',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: false,
                );
            }

            /**
             * @param array<string, mixed> $input
             */
            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: $this->responseData);
            }
        };
    }

    /**
     * @param list<User> $users
     * @param array<string, int> $calls
     */
    private function createSpyUserRepository(array $users, array &$calls): UserRepositoryInterface
    {
        return new class ($users, $calls) implements UserRepositoryInterface {
            /** @var array<string, User> */
            private array $byId = [];

            /** @var array<string, int> */
            private array $calls;

            /**
             * @param list<User> $users
             * @param array<string, int> $calls
             */
            public function __construct(array $users, array &$calls)
            {
                $this->calls = &$calls;
                foreach ($users as $user) {
                    $this->byId[$user->id] = $user;
                }
            }

            public function findById(string $id): ?User
            {
                $this->calls[$id] = ($this->calls[$id] ?? 0) + 1;

                return $this->byId[$id] ?? null;
            }

            public function findByUsername(string $username): ?User
            {
                return null;
            }

            public function findByEmail(string $email): ?User
            {
                return null;
            }

            public function save(User $user): void {}

            public function list(int $limit = 50, int $offset = 0): array
            {
                return array_slice(array_values($this->byId), $offset, $limit);
            }

            public function assignRole(string $userId, string $roleId): void {}

            public function revokeRole(string $userId, string $roleId): void {}
        };
    }

    /**
     * @param list<AgentToken> $tokens
     * @param array<string, int> $calls
     */
    private function createSpyAgentTokenRepository(array $tokens, array &$calls): AgentTokenRepositoryInterface
    {
        return new class ($tokens, $calls) implements AgentTokenRepositoryInterface {
            /** @var array<string, AgentToken> */
            private array $byId = [];

            /** @var array<string, int> */
            private array $calls;

            /**
             * @param list<AgentToken> $tokens
             * @param array<string, int> $calls
             */
            public function __construct(array $tokens, array &$calls)
            {
                $this->calls = &$calls;
                foreach ($tokens as $token) {
                    $this->byId[$token->id] = $token;
                }
            }

            public function findByTokenHash(string $tokenHash): ?AgentToken
            {
                return null;
            }

            public function findById(string $id): ?AgentToken
            {
                $this->calls[$id] = ($this->calls[$id] ?? 0) + 1;

                return $this->byId[$id] ?? null;
            }

            public function save(AgentToken $token): void {}

            public function revoke(string $id, DateTimeImmutable $revokedAt): void {}

            public function touchLastUsed(string $id, DateTimeImmutable $lastUsedAt): void {}

            public function list(int $limit = 50, int $offset = 0): array
            {
                return array_slice(array_values($this->byId), $offset, $limit);
            }
        };
    }
}
