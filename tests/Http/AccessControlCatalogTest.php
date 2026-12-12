<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\AccessControlCatalog;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\ActorLabelResolver;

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
        self::assertCount(6, $roleGroups);
        $flatRolePerms = AccessControlCatalog::flattenPermissionGroups($roleGroups);
        self::assertContains('entity.media_asset.read', $flatRolePerms);
        self::assertContains('entity.media_asset.delete', $flatRolePerms);
        self::assertContains('proposal.review', $flatRolePerms);
        self::assertStringContainsString('Media Asset', $roleGroups[0]['items'][5]['description']);

        $agentGroups = AccessControlCatalog::buildAgentScopeGroups(['media_asset']);
        self::assertCount(6, $agentGroups);
        $flatAgentScopes = AccessControlCatalog::flattenPermissionGroups($agentGroups);
        self::assertContains('entity.media_asset.update', $flatAgentScopes);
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
}
