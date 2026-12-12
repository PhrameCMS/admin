<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\AuditRecordNormalizer;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\ActorLabelResolver;

final class AuditRecordNormalizerTest extends TestCase
{
    public function testNormalizesSuccessfulAgentRecordWithAndWithoutLabelResolver(): void
    {
        $now = new DateTimeImmutable('2026-12-12T06:00:00Z', new DateTimeZone('UTC'));
        $resolver = new ActorLabelResolver();
        $resolver->preloadAgentTokens([
            new AgentToken(
                id: 'tok_bot',
                name: 'editorial-bot',
                tokenPrefix: 'phm_agent_1234',
                scopes: ['entity.create'],
                onBehalfOf: 'usr_alice',
                expiresAt: null,
                revokedAt: null,
                lastUsedAt: null,
                createdAt: $now,
            ),
        ]);
        $resolver->preloadUsers([
            new User(
                id: 'usr_alice',
                username: 'alice',
                email: 'alice@example.test',
                active: true,
                roleIds: [],
                createdAt: $now,
                updatedAt: $now,
            ),
        ]);

        $raw = [
            'id' => 'aud_1',
            'occurred_at' => '2026-12-12T06:00:00Z',
            'actor_id' => 'tok_bot',
            'actor_type' => ActorType::Agent->value,
            'on_behalf_of' => 'usr_alice',
            'session_id' => 'sess_123',
            'operation' => 'entity.create',
            'target' => 'content.article',
            'dry_run' => true,
            'success' => true,
            'correlation_id' => 'corr-1',
            'metadata' => [
                'stage' => 'execution',
                'replayed' => true,
            ],
        ];

        $normalized = AuditRecordNormalizer::normalize($raw, $resolver);

        self::assertSame('aud_1', $normalized['id']);
        self::assertSame('2026-12-12T06:00:00Z', $normalized['occurred_at']);
        self::assertSame('tok_bot', $normalized['actor_id']);
        self::assertSame('editorial-bot', $normalized['actor_display_name']);
        self::assertSame('agent', $normalized['actor_type']);
        self::assertSame('AI Agent', $normalized['actor_label']);
        self::assertSame('usr_alice', $normalized['on_behalf_of']);
        self::assertSame('alice', $normalized['on_behalf_of_label']);
        self::assertSame('sess_123', $normalized['session_id']);
        self::assertSame('entity.create', $normalized['operation']);
        self::assertSame('content.article', $normalized['target']);
        self::assertTrue($normalized['dry_run']);
        self::assertTrue($normalized['success']);
        self::assertSame('corr-1', $normalized['correlation_id']);
        self::assertSame('execution', $normalized['stage']);
        self::assertNull($normalized['error']);
        self::assertFalse($normalized['is_rbac_denial']);
        self::assertSame([], $normalized['missing_permissions']);
        self::assertSame([], $normalized['required_permissions']);
        self::assertTrue($normalized['replayed']);

        $withoutResolver = AuditRecordNormalizer::normalize($raw);
        self::assertSame('tok_bot', $withoutResolver['actor_display_name']);
        self::assertSame('usr_alice', $withoutResolver['on_behalf_of_label']);
    }

    public function testDetectsRbacDenialsExtractsPermissionsAndHandlesMissingFields(): void
    {
        $byStage = AuditRecordNormalizer::normalize([
            'success' => false,
            'metadata' => [
                'stage' => 'authorization',
                'error' => 'Denied. Missing required permissions: config.write, config.write, schema.modify. Required permissions: config.write, schema.modify.',
            ],
        ]);
        self::assertTrue($byStage['is_rbac_denial']);
        self::assertSame(['config.write', 'schema.modify'], $byStage['missing_permissions']);
        self::assertSame(['config.write', 'schema.modify'], $byStage['required_permissions']);
        self::assertSame('Unknown', $byStage['actor_label']);
        self::assertNull($byStage['on_behalf_of']);
        self::assertNull($byStage['on_behalf_of_label']);
        self::assertNull($byStage['session_id']);
        self::assertNull($byStage['target']);

        $byException = AuditRecordNormalizer::normalize([
            'success' => false,
            'metadata' => [
                'stage' => 'execution',
                'exception' => AuthorizationException::class,
                'error' => 'Missing required permissions: .',
            ],
        ]);
        self::assertTrue($byException['is_rbac_denial']);
        self::assertSame([], $byException['missing_permissions']);
        self::assertSame([], $byException['required_permissions']);

        $nonRbacFailure = AuditRecordNormalizer::normalize([
            'success' => false,
            'metadata' => [
                'stage' => 'validation',
                'exception' => 'RuntimeException',
                'error' => 'Bad input.',
            ],
        ]);
        self::assertFalse($nonRbacFailure['is_rbac_denial']);

        // Successful record with authorization stage is NOT an RBAC denial
        $successAuthStage = AuditRecordNormalizer::normalize([
            'success' => true,
            'metadata' => [
                'stage' => 'authorization',
            ],
        ]);
        self::assertFalse($successAuthStage['is_rbac_denial']);
    }
}
