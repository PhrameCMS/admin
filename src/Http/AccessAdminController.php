<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\User\Security\ActorLabelResolver;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Backward-compatible facade delegating to the dedicated sub-domain controllers:
 * `UserAccessAdminController`, `RoleAccessAdminController`, and `AgentTokenAdminController`.
 */
final readonly class AccessAdminController
{
    private UserAccessAdminController $userController;
    private RoleAccessAdminController $roleController;
    private AgentTokenAdminController $tokenController;

    public function __construct(
        OperationBus $operationBus,
        AdminResponderInterface $responder,
        ClockInterface $clock = new SystemClock(),
        ?ActorLabelResolver $actorLabelResolver = null,
        ?OperationRegistry $operationRegistry = null,
        DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        ?UserAccessAdminController $userController = null,
        ?RoleAccessAdminController $roleController = null,
        ?AgentTokenAdminController $tokenController = null,
        ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {
        if ($userController !== null && $roleController !== null && $tokenController !== null) {
            $this->userController = $userController;
            $this->roleController = $roleController;
            $this->tokenController = $tokenController;

            return;
        }

        $catalog = new AccessControlCatalog(
            operationBus: $operationBus,
            actorLabelResolver: $actorLabelResolver,
            operationRegistry: $operationRegistry,
        );

        $this->userController = $userController ?? new UserAccessAdminController(
            operationBus: $operationBus,
            responder: $responder,
            catalog: $catalog,
            diffViewBuilder: $diffViewBuilder,
        );
        $this->roleController = $roleController ?? new RoleAccessAdminController(
            operationBus: $operationBus,
            responder: $responder,
            catalog: $catalog,
            diffViewBuilder: $diffViewBuilder,
            policyEnforcer: $policyEnforcer,
        );
        $this->tokenController = $tokenController ?? new AgentTokenAdminController(
            operationBus: $operationBus,
            responder: $responder,
            catalog: $catalog,
            clock: $clock,
        );
    }

    public function users(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->users($request);
    }

    public function createUser(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->createUser($request);
    }

    public function assignRole(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->assignRole($request);
    }

    public function setUserPassword(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->setUserPassword($request);
    }

    public function updateUser(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->updateUser($request);
    }

    public function revokeRole(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->revokeRole($request);
    }

    public function account(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->account($request);
    }

    public function updateAccountPassword(ServerRequestInterface $request): ResponseInterface
    {
        return $this->userController->updateAccountPassword($request);
    }

    public function roles(ServerRequestInterface $request): ResponseInterface
    {
        return $this->roleController->roles($request);
    }

    public function createRole(ServerRequestInterface $request): ResponseInterface
    {
        return $this->roleController->createRole($request);
    }

    public function initializeAnonymousRole(ServerRequestInterface $request): ResponseInterface
    {
        return $this->roleController->initializeAnonymousRole($request);
    }

    public function updateRole(ServerRequestInterface $request): ResponseInterface
    {
        return $this->roleController->updateRole($request);
    }

    public function deleteRole(ServerRequestInterface $request): ResponseInterface
    {
        return $this->roleController->deleteRole($request);
    }

    public function agentTokens(ServerRequestInterface $request): ResponseInterface
    {
        return $this->tokenController->agentTokens($request);
    }

    public function createAgentToken(ServerRequestInterface $request): ResponseInterface
    {
        return $this->tokenController->createAgentToken($request);
    }

    public function revokeAgentToken(ServerRequestInterface $request): ResponseInterface
    {
        return $this->tokenController->revokeAgentToken($request);
    }
}
