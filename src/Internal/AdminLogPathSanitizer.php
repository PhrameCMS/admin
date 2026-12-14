<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Internal;

use PhrameCms\Routing\Route;

/**
 * Sanitizes HTTP request paths before writing them into `admin` PSR-3 log contexts
 * so path-embedded one-time login tokens are never emitted into logs.
 *
 * @internal
 */
final class AdminLogPathSanitizer
{
    public const string ONE_TIME_LOGIN_ROUTE_NAME = 'admin.login.one_time.form';
    private const string TOKEN_PLACEHOLDER = '{token}';

    private function __construct() {}

    public static function sanitize(string $path, ?Route $route = null): string
    {
        if (
            $route !== null
            && (
                $route->name === self::ONE_TIME_LOGIN_ROUTE_NAME
                || str_contains($route->path, self::TOKEN_PLACEHOLDER)
            )
        ) {
            return $route->path;
        }

        if (preg_match('~^(.*?/login/one-time)/.+~is', $path, $matches) === 1) {
            return $matches[1] . '/' . self::TOKEN_PLACEHOLDER;
        }

        return $path;
    }
}
