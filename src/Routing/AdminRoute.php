<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Routing;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Routing\Route;

/**
 * Safe-by-construction factory for session-authenticated Admin UI routes.
 *
 * Always pairs `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE` (or a caller-supplied
 * session auth middleware ID) with `meta['auth'] = 'session'`, preventing the
 * footgun where `meta['auth'] = 'session'` without the session middleware leaves
 * an admin route unauthenticated.
 */
final readonly class AdminRoute
{
    private function __construct() {}

    /**
     * Creates a session-authenticated GET route.
     *
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     */
    public static function get(
        string $name,
        string $path,
        callable|string $handler,
        array $middlewares = [],
        array $meta = [],
        array $requirements = [],
        string $sessionAuthMiddlewareId = AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE,
    ): Route {
        return self::session(
            name: $name,
            methods: ['GET'],
            path: $path,
            handler: $handler,
            middlewares: $middlewares,
            meta: $meta,
            requirements: $requirements,
            sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
        );
    }

    /**
     * Creates a session-authenticated POST route (with CSRF validation via SessionAuthMiddleware).
     *
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     */
    public static function post(
        string $name,
        string $path,
        callable|string $handler,
        array $middlewares = [],
        array $meta = [],
        array $requirements = [],
        string $sessionAuthMiddlewareId = AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE,
    ): Route {
        return self::session(
            name: $name,
            methods: ['POST'],
            path: $path,
            handler: $handler,
            middlewares: $middlewares,
            meta: $meta,
            requirements: $requirements,
            sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
        );
    }

    /**
     * Creates a session-authenticated route for one or more HTTP methods.
     *
     * The session auth middleware is always placed first in the middleware stack
     * and `meta['auth']` is always locked to `'session'` (stripping any conflicting
     * `public` or `optional_auth` flags).
     *
     * @param list<string> $methods
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     *
     * @throws AdminException
     */
    public static function session(
        string $name,
        array $methods,
        string $path,
        callable|string $handler,
        array $middlewares = [],
        array $meta = [],
        array $requirements = [],
        string $sessionAuthMiddlewareId = AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE,
    ): Route {
        $authMiddlewareId = trim($sessionAuthMiddlewareId);
        if ($authMiddlewareId === '') {
            throw new AdminException('Session auth middleware service ID must not be empty.');
        }

        $resolvedMiddlewares = [$authMiddlewareId];
        foreach ($middlewares as $middleware) {
            if ($middleware === $authMiddlewareId) {
                continue;
            }

            $resolvedMiddlewares[] = $middleware;
        }

        $resolvedMeta = $meta;
        unset($resolvedMeta['public'], $resolvedMeta['optional_auth']);
        $resolvedMeta['auth'] = 'session';

        return new Route(
            name: $name,
            methods: $methods,
            path: $path,
            handler: $handler,
            middlewares: $resolvedMiddlewares,
            requirements: $requirements,
            meta: $resolvedMeta,
        );
    }
}
