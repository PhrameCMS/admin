<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Internal;

use Throwable;
use WeakMap;

/**
 * Request-scoped tracker that prevents double-logging a template rendering exception
 * on the `admin` channel when both {@see \PhrameCms\Admin\Http\AdminResponder}
 * and {@see \PhrameCms\Admin\Http\AdminLoggingMiddleware} are active in the same request.
 *
 * @internal
 */
final class AdminLoggedExceptionScope
{
    private static int $depth = 0;

    /** @var WeakMap<Throwable, bool>|null */
    private static ?WeakMap $logged = null;

    private function __construct() {}

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        self::$depth++;
        if (self::$logged === null) {
            /** @var WeakMap<Throwable, bool> $map */
            $map = new WeakMap();
            self::$logged = $map;
        }

        try {
            return $callback();
        } finally {
            self::$depth--;
            if (self::$depth === 0) {
                self::$logged = null;
            }
        }
    }

    public static function markLogged(Throwable $exception): void
    {
        if (self::$logged !== null) {
            self::$logged[$exception] = true;
        }
    }

    public static function wasLogged(Throwable $exception): bool
    {
        return self::$logged !== null && isset(self::$logged[$exception]);
    }
}
