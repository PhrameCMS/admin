<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Routing;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AccessAdminController;
use PhrameCms\Admin\Http\AppearanceAdminController;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\AuditAdminController;
use PhrameCms\Admin\Http\AuthController;
use PhrameCms\Admin\Http\ConfigAdminController;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DashboardController;
use PhrameCms\Admin\Http\ProposalAdminController;
use PhrameCms\Admin\Http\SchemaAdminController;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\User\Http\SessionAuthMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AdminRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private ContainerInterface $container,
        private string $sessionAuthMiddlewareId = SessionAuthMiddleware::class,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'admin.assets',
            methods: ['GET'],
            path: '/admin/assets/{file}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AssetController::class)->serve($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.form',
            methods: ['GET'],
            path: '/admin/login',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->loginForm($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.submit',
            methods: ['POST'],
            path: '/admin/login',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->loginSubmit($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.one_time.form',
            methods: ['GET'],
            path: '/admin/login/one-time/{token}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->oneTimeLoginForm($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.one_time.submit',
            methods: ['POST'],
            path: '/admin/login/one-time',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->oneTimeLoginSubmit($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.logout',
            methods: ['POST'],
            path: '/admin/logout',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->logout($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.dashboard',
            methods: ['GET'],
            path: '/admin',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(DashboardController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.index',
            methods: ['GET'],
            path: '/admin/content',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.list',
            methods: ['GET'],
            path: '/admin/content/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->list($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.bulk',
            methods: ['POST'],
            path: '/admin/content/{entity_type}/{bundle}/bulk',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->bulk($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.create.form',
            methods: ['GET'],
            path: '/admin/content/{entity_type}/{bundle}/create',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->createForm($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.create.submit',
            methods: ['POST'],
            path: '/admin/content/{entity_type}/{bundle}/create',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->createSubmit($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.edit.form',
            methods: ['GET'],
            path: '/admin/content/{entity_type}/{bundle}/{id}/edit',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->editForm($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.edit.submit',
            methods: ['POST'],
            path: '/admin/content/{entity_type}/{bundle}/{id}/edit',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->editSubmit($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.transition',
            methods: ['POST'],
            path: '/admin/content/{entity_type}/{bundle}/{id}/transition',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->transition($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.delete',
            methods: ['POST'],
            path: '/admin/content/{entity_type}/{bundle}/{id}/delete',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->delete($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.content.revisions',
            methods: ['GET'],
            path: '/admin/content/{entity_type}/{bundle}/{id}/revisions',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->revisions($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.schema.index',
            methods: ['GET'],
            path: '/admin/schema',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.schema.entity_type.create',
            methods: ['POST'],
            path: '/admin/schema/entity-types',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->createEntityType($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.schema.bundle.create',
            methods: ['POST'],
            path: '/admin/schema/bundles',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->createBundle($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.schema.field_storage.create',
            methods: ['POST'],
            path: '/admin/schema/field-storages',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->createFieldStorage($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.schema.field_instance.attach',
            methods: ['POST'],
            path: '/admin/schema/field-instances',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->attachFieldInstance($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.config.index',
            methods: ['GET'],
            path: '/admin/config',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.config.view',
            methods: ['GET'],
            path: '/admin/config/view/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->view($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.config.export',
            methods: ['POST'],
            path: '/admin/config/export',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->export($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.config.import',
            methods: ['POST'],
            path: '/admin/config/import',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->import($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.config.rollback',
            methods: ['POST'],
            path: '/admin/config/rollback',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->rollback($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.users.index',
            methods: ['GET'],
            path: '/admin/users',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->users($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.users.create',
            methods: ['POST'],
            path: '/admin/users/create',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->createUser($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.users.assign_role',
            methods: ['POST'],
            path: '/admin/users/assign-role',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->assignRole($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.roles.index',
            methods: ['GET'],
            path: '/admin/roles',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->roles($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.roles.create',
            methods: ['POST'],
            path: '/admin/roles/create',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->createRole($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.agent_tokens.index',
            methods: ['GET'],
            path: '/admin/agent-tokens',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->agentTokens($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.agent_tokens.create',
            methods: ['POST'],
            path: '/admin/agent-tokens/create',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->createAgentToken($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.agent_tokens.revoke',
            methods: ['POST'],
            path: '/admin/agent-tokens/revoke',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AccessAdminController::class)->revokeAgentToken($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.audit.index',
            methods: ['GET'],
            path: '/admin/audit',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuditAdminController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.appearance.index',
            methods: ['GET'],
            path: '/admin/appearance',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AppearanceAdminController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.appearance.update',
            methods: ['POST'],
            path: '/admin/appearance',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AppearanceAdminController::class)->update($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.proposals.index',
            methods: ['GET'],
            path: '/admin/proposals',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->index($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.proposals.view',
            methods: ['GET'],
            path: '/admin/proposals/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->view($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.proposals.approve',
            methods: ['POST'],
            path: '/admin/proposals/{id}/approve',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->approve($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));

        $routes->add(new Route(
            name: 'admin.proposals.reject',
            methods: ['POST'],
            path: '/admin/proposals/{id}/reject',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->reject($request),
            middlewares: [$this->sessionAuthMiddlewareId],
            meta: ['auth' => 'session'],
        ));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function resolve(string $type): object
    {
        $service = $this->container->get($type);

        if (!$service instanceof $type) {
            throw new AdminException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
