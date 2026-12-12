<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Routing;

use InvalidArgumentException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Admin\Routing\AdminRouteProvider;
use PhrameCms\Routing\RouteCollection;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class AdminRouteTest extends TestCase
{
    public function testGetAlwaysEnforcesSessionAuthMiddlewareAndMeta(): void
    {
        $handler = static fn(ServerRequestInterface $request): ResponseInterface => new Response(200);

        $route = AdminRoute::get(
            name: 'acme.tools.index',
            path: '/admin/acme/tools',
            handler: $handler,
            middlewares: ['acme.extra_middleware'],
            meta: ['feature' => 'tools', 'public' => true, 'optional_auth' => true, 'auth' => 'bearer'],
            requirements: ['id' => '[a-z0-9]+'],
        );

        self::assertSame('acme.tools.index', $route->name);
        self::assertSame(['GET'], $route->methods);
        self::assertSame('/admin/acme/tools', $route->path);
        self::assertSame(
            [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE, 'acme.extra_middleware'],
            $route->middlewares,
        );
        self::assertSame(['feature' => 'tools', 'auth' => 'session'], $route->meta);
        self::assertSame(['id' => '[a-z0-9]+'], $route->requirements);
        self::assertArrayNotHasKey('public', $route->meta);
        self::assertArrayNotHasKey('optional_auth', $route->meta);
    }

    public function testPostAlwaysEnforcesSessionAuthMiddlewareAndMeta(): void
    {
        $route = AdminRoute::post(
            name: 'acme.tools.rebuild',
            path: '/admin/acme/tools/rebuild',
            handler: 'acme.tools.controller',
        );

        self::assertSame('acme.tools.rebuild', $route->name);
        self::assertSame(['POST'], $route->methods);
        self::assertSame('/admin/acme/tools/rebuild', $route->path);
        self::assertSame('acme.tools.controller', $route->handler);
        self::assertSame([AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE], $route->middlewares);
        self::assertSame(['auth' => 'session'], $route->meta);
    }

    public function testSessionDeduplicatesSessionAuthMiddlewareAndPlacesItFirst(): void
    {
        $route = AdminRoute::session(
            name: 'acme.tools.multi',
            methods: ['get', 'post'],
            path: '/admin/acme/tools/multi',
            handler: 'acme.tools.controller',
            middlewares: ['first.mw', AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE, 'second.mw'],
            meta: ['scope' => 'ops'],
            sessionAuthMiddlewareId: '  ' . AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE . '  ',
        );

        self::assertSame(['GET', 'POST'], $route->methods);
        self::assertSame(
            [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE, 'first.mw', 'second.mw'],
            $route->middlewares,
        );
        self::assertSame(['scope' => 'ops', 'auth' => 'session'], $route->meta);
    }

    public function testSessionSupportsCustomSessionAuthMiddlewareId(): void
    {
        $route = AdminRoute::get(
            name: 'acme.custom',
            path: '/admin/acme/custom',
            handler: 'acme.controller',
            middlewares: ['custom.session.mw', 'after.mw'],
            sessionAuthMiddlewareId: 'custom.session.mw',
        );

        self::assertSame(['custom.session.mw', 'after.mw'], $route->middlewares);
        self::assertSame(['auth' => 'session'], $route->meta);
    }

    public function testGetPostAndSessionRejectEmptySessionAuthMiddlewareId(): void
    {
        try {
            AdminRoute::get(
                name: 'acme.invalid.get',
                path: '/admin/acme/invalid',
                handler: 'acme.controller',
                sessionAuthMiddlewareId: '   ',
            );
            self::fail('Expected AdminException for blank middleware ID in AdminRoute::get().');
        } catch (AdminException $exception) {
            self::assertSame('Session auth middleware service ID must not be empty.', $exception->getMessage());
            self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
        }

        try {
            AdminRoute::post(
                name: 'acme.invalid.post',
                path: '/admin/acme/invalid',
                handler: 'acme.controller',
                sessionAuthMiddlewareId: '   ',
            );
            self::fail('Expected AdminException for blank middleware ID in AdminRoute::post().');
        } catch (AdminException $exception) {
            self::assertSame('Session auth middleware service ID must not be empty.', $exception->getMessage());
            self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
        }

        try {
            AdminRoute::session(
                name: 'acme.invalid.session',
                methods: ['GET', 'POST'],
                path: '/admin/acme/invalid',
                handler: 'acme.controller',
                sessionAuthMiddlewareId: '',
            );
            self::fail('Expected AdminException for empty middleware ID in AdminRoute::session().');
        } catch (AdminException $exception) {
            self::assertSame('Session auth middleware service ID must not be empty.', $exception->getMessage());
            self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
        }
    }

    public function testAdminRouteProviderDefaultsToAdminSessionAuthMiddlewareService(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new RuntimeException('Not expected to resolve during route registration: ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        $provider = new AdminRouteProvider($container);
        $routes = new RouteCollection();
        $provider->registerRoutes($routes);

        $dashboardRoute = null;
        foreach ($routes->all() as $route) {
            if ($route->name === 'admin.dashboard') {
                $dashboardRoute = $route;
                break;
            }
        }

        self::assertNotNull($dashboardRoute);
        self::assertSame([AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE], $dashboardRoute->middlewares);
        self::assertSame(['auth' => 'session'], $dashboardRoute->meta);
    }
}
