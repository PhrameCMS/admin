<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Routing;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\AuthController;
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
