<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionAuthMiddleware;
use PhrameCms\User\Model\UserSession;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Immutable request-scoped context extracted from an authenticated Admin UI PSR-7 request.
 */
final readonly class AdminRequestContext
{
    public const string DEFAULT_CORRELATION_ID = 'admin-request';

    /**
     * @throws AdminException
     */
    public function __construct(
        public ActorInterface $actor,
        public ?UserSession $session,
        public string $correlationId,
    ) {
        if (trim($correlationId) === '') {
            throw new AdminException('Admin request correlation ID must not be empty.');
        }
    }

    /**
     * Extracts the authenticated actor, optional user session, and correlation ID
     * from a PSR-7 request processed by `SessionAuthMiddleware`.
     *
     * @throws AdminException If no authenticated ActorInterface is present on the request.
     */
    public static function fromRequest(
        ServerRequestInterface $request,
        string $defaultCorrelationId = self::DEFAULT_CORRELATION_ID,
    ): self {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        if (!$actorAttr instanceof ActorInterface) {
            throw new AdminException('Authenticated actor is required to handle this admin request.');
        }

        $sessionAttr = $request->getAttribute(SessionAuthMiddleware::SESSION_ATTRIBUTE);
        $session = $sessionAttr instanceof UserSession ? $sessionAttr : null;

        $correlationAttr = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
        if (is_string($correlationAttr) && trim($correlationAttr) !== '') {
            $correlationId = trim($correlationAttr);
        } elseif (trim($defaultCorrelationId) !== '') {
            $correlationId = trim($defaultCorrelationId);
        } else {
            $correlationId = self::DEFAULT_CORRELATION_ID;
        }

        return new self(
            actor: $actorAttr,
            session: $session,
            correlationId: $correlationId,
        );
    }

    /**
     * Builds an OperationBus ExecutionContext for the authenticated admin actor.
     */
    public function toExecutionContext(bool $dryRun = false, ?string $idempotencyKey = null): ExecutionContext
    {
        return new ExecutionContext(
            actor: $this->actor,
            correlationId: $this->correlationId,
            dryRun: $dryRun,
            idempotencyKey: $idempotencyKey,
        );
    }

    /**
     * Returns the current session CSRF token, or an empty string when no session is attached.
     */
    public function csrfToken(): string
    {
        return $this->session !== null ? $this->session->csrfToken : '';
    }
}
