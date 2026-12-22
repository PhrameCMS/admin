<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Routing;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AgentTokenAdminController;
use PhrameCms\Admin\Http\AppearanceAdminController;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\AuditAdminController;
use PhrameCms\Admin\Http\AuthController;
use PhrameCms\Admin\Http\ConfigAdminController;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DashboardController;
use PhrameCms\Admin\Http\ProposalAdminController;
use PhrameCms\Admin\Http\RoleAccessAdminController;
use PhrameCms\Admin\Http\SchemaAdminController;
use PhrameCms\Admin\Http\UserAccessAdminController;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AdminRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private ContainerInterface $container,
        private string $sessionAuthMiddlewareId = AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE,
        private string $loginCsrfMiddlewareId = AdminModule::LOGIN_CSRF_MIDDLEWARE_SERVICE,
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
            name: 'admin.assets.ext',
            methods: ['GET'],
            path: '/admin/assets/ext/{namespace}/{file}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AssetController::class)->serveExtension($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.form',
            methods: ['GET'],
            path: '/admin/login',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->loginForm($request),
            middlewares: [$this->loginCsrfMiddlewareId],
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.submit',
            methods: ['POST'],
            path: '/admin/login',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->loginSubmit($request),
            middlewares: [$this->loginCsrfMiddlewareId],
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.one_time.form',
            methods: ['GET'],
            path: '/admin/login/one-time/{token}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->oneTimeLoginForm($request),
            middlewares: [$this->loginCsrfMiddlewareId],
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'admin.login.one_time.submit',
            methods: ['POST'],
            path: '/admin/login/one-time',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->oneTimeLoginSubmit($request),
            middlewares: [$this->loginCsrfMiddlewareId],
            meta: ['public' => true],
        ));

        $routes->add($this->post(
            'admin.logout',
            '/admin/logout',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuthController::class)->logout($request),
        ));

        $routes->add($this->get(
            'admin.dashboard',
            '/admin',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(DashboardController::class)->index($request),
        ));

        $routes->add($this->get(
            'admin.content.index',
            '/admin/content',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->index($request),
        ));

        $routes->add($this->get(
            'admin.content.list',
            '/admin/content/{entity_type}/{bundle}',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->list($request),
        ));

        $routes->add($this->post(
            'admin.content.bulk',
            '/admin/content/{entity_type}/{bundle}/bulk',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->bulk($request),
        ));

        $routes->add($this->get(
            'admin.content.create.form',
            '/admin/content/{entity_type}/{bundle}/create',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->createForm($request),
        ));

        $routes->add($this->post(
            'admin.content.create.submit',
            '/admin/content/{entity_type}/{bundle}/create',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->createSubmit($request),
        ));

        $routes->add($this->get(
            'admin.content.edit.form',
            '/admin/content/{entity_type}/{bundle}/{id}/edit',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->editForm($request),
        ));

        $routes->add($this->post(
            'admin.content.edit.submit',
            '/admin/content/{entity_type}/{bundle}/{id}/edit',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->editSubmit($request),
        ));

        $routes->add($this->post(
            'admin.content.transition',
            '/admin/content/{entity_type}/{bundle}/{id}/transition',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->transition($request),
        ));

        $routes->add($this->post(
            'admin.content.delete',
            '/admin/content/{entity_type}/{bundle}/{id}/delete',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->delete($request),
        ));

        $routes->add($this->get(
            'admin.content.revisions',
            '/admin/content/{entity_type}/{bundle}/{id}/revisions',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->revisions($request),
        ));

        $routes->add($this->post(
            'admin.content.revisions.restore',
            '/admin/content/{entity_type}/{bundle}/{id}/revisions/{revision_id}/restore',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentAdminController::class)->restoreRevision($request),
        ));

        $routes->add($this->get(
            'admin.schema.index',
            '/admin/schema',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->index($request),
        ));

        $routes->add($this->post(
            'admin.schema.entity_type.create',
            '/admin/schema/entity-types',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->createEntityType($request),
        ));

        $routes->add($this->post(
            'admin.schema.bundle.create',
            '/admin/schema/bundles',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->createBundle($request),
        ));

        $routes->add($this->post(
            'admin.schema.field_storage.create',
            '/admin/schema/field-storages',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->createFieldStorage($request),
        ));

        $routes->add($this->post(
            'admin.schema.field_instance.attach',
            '/admin/schema/field-instances',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->attachFieldInstance($request),
        ));

        $routes->add($this->post(
            'admin.schema.field_order',
            '/admin/schema/field-order',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->reorderBundleFields($request),
        ));

        $routes->add($this->post(
            'admin.schema.bundle.add_field',
            '/admin/schema/bundles/add-field',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->addBundleField($request),
        ));

        $routes->add($this->post(
            'admin.schema.field_instance.detach',
            '/admin/schema/field-instances/detach',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->detachFieldInstance($request),
        ));

        $routes->add($this->post(
            'admin.schema.field_storage.delete',
            '/admin/schema/field-storages/delete',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->deleteFieldStorage($request),
        ));

        $routes->add($this->post(
            'admin.schema.bundle.delete',
            '/admin/schema/bundles/delete',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->deleteBundle($request),
        ));

        $routes->add($this->post(
            'admin.schema.entity_type.delete',
            '/admin/schema/entity-types/delete',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaAdminController::class)->deleteEntityType($request),
        ));

        $routes->add($this->get(
            'admin.config.index',
            '/admin/config',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->index($request),
        ));

        $routes->add($this->get(
            'admin.config.view',
            '/admin/config/view/{name}',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->view($request),
        ));

        $routes->add($this->post(
            'admin.config.export',
            '/admin/config/export',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->export($request),
        ));

        $routes->add($this->post(
            'admin.config.import',
            '/admin/config/import',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->import($request),
        ));

        $routes->add($this->post(
            'admin.config.rollback',
            '/admin/config/rollback',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigAdminController::class)->rollback($request),
        ));

        $routes->add($this->get(
            'admin.users.index',
            '/admin/users',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->users($request),
        ));

        $routes->add($this->post(
            'admin.users.create',
            '/admin/users/create',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->createUser($request),
        ));

        $routes->add($this->post(
            'admin.users.assign_role',
            '/admin/users/assign-role',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->assignRole($request),
        ));

        $routes->add($this->post(
            'admin.users.revoke_role',
            '/admin/users/revoke-role',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->revokeRole($request),
        ));

        $routes->add($this->post(
            'admin.users.update',
            '/admin/users/update',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->updateUser($request),
        ));

        $routes->add($this->post(
            'admin.users.set_password',
            '/admin/users/set-password',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->setUserPassword($request),
        ));

        $routes->add($this->get(
            'admin.account.index',
            '/admin/account',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->account($request),
        ));

        $routes->add($this->post(
            'admin.account.password',
            '/admin/account',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(UserAccessAdminController::class)->updateAccountPassword($request),
        ));

        $routes->add($this->get(
            'admin.roles.index',
            '/admin/roles',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(RoleAccessAdminController::class)->roles($request),
        ));

        $routes->add($this->post(
            'admin.roles.create',
            '/admin/roles/create',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(RoleAccessAdminController::class)->createRole($request),
        ));

        $routes->add($this->post(
            'admin.roles.initialize_anonymous',
            '/admin/roles/initialize-anonymous',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(RoleAccessAdminController::class)->initializeAnonymousRole($request),
        ));

        $routes->add($this->post(
            'admin.roles.update',
            '/admin/roles/update',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(RoleAccessAdminController::class)->updateRole($request),
        ));

        $routes->add($this->post(
            'admin.roles.delete',
            '/admin/roles/delete',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(RoleAccessAdminController::class)->deleteRole($request),
        ));

        $routes->add($this->get(
            'admin.agent_tokens.index',
            '/admin/agent-tokens',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AgentTokenAdminController::class)->agentTokens($request),
        ));

        $routes->add($this->post(
            'admin.agent_tokens.create',
            '/admin/agent-tokens/create',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AgentTokenAdminController::class)->createAgentToken($request),
        ));

        $routes->add($this->post(
            'admin.agent_tokens.revoke',
            '/admin/agent-tokens/revoke',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AgentTokenAdminController::class)->revokeAgentToken($request),
        ));

        $routes->add($this->get(
            'admin.audit.index',
            '/admin/audit',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AuditAdminController::class)->index($request),
        ));

        $routes->add($this->get(
            'admin.appearance.index',
            '/admin/appearance',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AppearanceAdminController::class)->index($request),
        ));

        $routes->add($this->post(
            'admin.appearance.update',
            '/admin/appearance',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AppearanceAdminController::class)->update($request),
        ));

        $routes->add($this->post(
            'admin.appearance.site.update',
            '/admin/appearance/site',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(AppearanceAdminController::class)->updateSite($request),
        ));

        $routes->add($this->get(
            'admin.proposals.index',
            '/admin/proposals',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->index($request),
        ));

        $routes->add($this->get(
            'admin.proposals.view',
            '/admin/proposals/{id}',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->view($request),
        ));

        $routes->add($this->post(
            'admin.proposals.approve',
            '/admin/proposals/{id}/approve',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->approve($request),
        ));

        $routes->add($this->post(
            'admin.proposals.reject',
            '/admin/proposals/{id}/reject',
            fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ProposalAdminController::class)->reject($request),
        ));
    }

    /**
     * @param callable|string $handler
     */
    private function get(string $name, string $path, callable|string $handler): Route
    {
        return AdminRoute::get(
            name: $name,
            path: $path,
            handler: $handler,
            sessionAuthMiddlewareId: $this->sessionAuthMiddlewareId,
        );
    }

    /**
     * @param callable|string $handler
     */
    private function post(string $name, string $path, callable|string $handler): Route
    {
        return AdminRoute::post(
            name: $name,
            path: $path,
            handler: $handler,
            sessionAuthMiddlewareId: $this->sessionAuthMiddlewareId,
        );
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
