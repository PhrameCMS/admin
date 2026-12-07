<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminRequestContext;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionAuthMiddleware;
use PhrameCms\User\Model\UserSession;
use PhrameCms\User\Security\AuthenticatedActor;

final class AdminRequestContextTest extends TestCase
{
    public function testFromRequestExtractsActorSessionAndCorrelationId(): void
    {
        $psr17 = new Psr17Factory();
        $actor = new AuthenticatedActor(id: 'usr_1', type: ActorType::Human, scopes: ['*']);
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z', new DateTimeZone('UTC'));
        $session = new UserSession(
            id: 'ses_1',
            userId: 'usr_1',
            csrfToken: 'csrf-token-123',
            expiresAt: $now->modify('+1 hour'),
            revokedAt: null,
            lastSeenAt: null,
            createdAt: $now,
        );

        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/tools')
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor)
            ->withAttribute(SessionAuthMiddleware::SESSION_ATTRIBUTE, $session)
            ->withAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE, '  req-corr-42  ');

        $ctx = AdminRequestContext::fromRequest($request, 'fallback-corr');

        self::assertSame($actor, $ctx->actor);
        self::assertSame($session, $ctx->session);
        self::assertSame('req-corr-42', $ctx->correlationId);
        self::assertSame('csrf-token-123', $ctx->csrfToken());

        $execCtx = $ctx->toExecutionContext();
        self::assertSame($actor, $execCtx->actor);
        self::assertSame('req-corr-42', $execCtx->correlationId);
        self::assertFalse($execCtx->dryRun);
        self::assertNull($execCtx->idempotencyKey);

        $dryRunCtx = $ctx->toExecutionContext(dryRun: true, idempotencyKey: 'idem-99');
        self::assertSame($actor, $dryRunCtx->actor);
        self::assertSame('req-corr-42', $dryRunCtx->correlationId);
        self::assertTrue($dryRunCtx->dryRun);
        self::assertSame('idem-99', $dryRunCtx->idempotencyKey);
    }

    public function testFromRequestFallsBackToDefaultCorrelationIdAndHandlesMissingSession(): void
    {
        $psr17 = new Psr17Factory();
        $actor = new AuthenticatedActor(id: 'usr_2', type: ActorType::Human, scopes: ['entity.read']);

        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/tools')
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor)
            ->withAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE, '   ');

        $ctx = AdminRequestContext::fromRequest($request, '  custom-default-corr  ');

        self::assertSame($actor, $ctx->actor);
        self::assertNull($ctx->session);
        self::assertSame('custom-default-corr', $ctx->correlationId);
        self::assertSame('', $ctx->csrfToken());
    }

    public function testFromRequestFallsBackToClassDefaultWhenBothCorrelationIdsAreBlank(): void
    {
        $psr17 = new Psr17Factory();
        $actor = new AuthenticatedActor(id: 'usr_3', type: ActorType::Human, scopes: []);

        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/tools')
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $actor);

        $ctx = AdminRequestContext::fromRequest($request, '   ');

        self::assertSame(AdminRequestContext::DEFAULT_CORRELATION_ID, $ctx->correlationId);
    }

    public function testFromRequestThrowsWhenActorIsMissing(): void
    {
        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('GET', 'http://localhost/admin/tools');

        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Authenticated actor is required');

        AdminRequestContext::fromRequest($request, 'test-corr');
    }

    public function testConstructorRejectsBlankCorrelationId(): void
    {
        $actor = new AuthenticatedActor(id: 'usr_4', type: ActorType::Human, scopes: []);

        $this->expectException(AdminException::class);
        $this->expectExceptionMessage('Admin request correlation ID must not be empty.');

        new AdminRequestContext(actor: $actor, session: null, correlationId: '   ');
    }
}
