<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Routing;

use InvalidArgumentException;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\SessionRoute;

/**
 * Safe-by-construction factory for session-authenticated Admin UI routes.
 *
 * Thin Admin-default wrapper over `PhrameCms\Routing\SessionRoute` that always
 * pairs `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE` (or a caller-supplied
 * session auth middleware ID) with `meta['auth'] = 'session'`.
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
     *
     * @throws AdminException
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
        try {
            return SessionRoute::get(
                name: $name,
                path: $path,
                handler: $handler,
                sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
                middlewares: $middlewares,
                meta: $meta,
                requirements: $requirements,
            );
        } catch (InvalidArgumentException $exception) {
            throw new AdminException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Creates a session-authenticated POST route (with CSRF validation via SessionAuthMiddleware).
     *
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     *
     * @throws AdminException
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
        try {
            return SessionRoute::post(
                name: $name,
                path: $path,
                handler: $handler,
                sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
                middlewares: $middlewares,
                meta: $meta,
                requirements: $requirements,
            );
        } catch (InvalidArgumentException $exception) {
            throw new AdminException($exception->getMessage(), previous: $exception);
        }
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
        try {
            return SessionRoute::session(
                name: $name,
                methods: $methods,
                path: $path,
                handler: $handler,
                sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
                middlewares: $middlewares,
                meta: $meta,
                requirements: $requirements,
            );
        } catch (InvalidArgumentException $exception) {
            throw new AdminException($exception->getMessage(), previous: $exception);
        }
    }
}
