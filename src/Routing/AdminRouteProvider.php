<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Routing;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\AuthController;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DashboardController;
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
