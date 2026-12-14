<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Internal;

/**
 * Request-scoped tracker that lets {@see \PhrameCms\Admin\Http\AdminLoggingMiddleware}
 * recognize CSRF rejections rendered as HTML error pages without leaking custom HTTP headers.
 *
 * @internal
 */
final class AdminCsrfRejectionScope
{
    /** @var list<bool> */
    private static array $stack = [];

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
        self::$stack[] = false;

        try {
            return $callback();
        } finally {
            array_pop(self::$stack);
        }
    }

    public static function markRejected(): void
    {
        if (self::$stack !== []) {
            array_pop(self::$stack);
            self::$stack[] = true;
        }
    }

    public static function wasRejected(): bool
    {
        $depth = count(self::$stack);

        return $depth > 0 && self::$stack[$depth - 1];
    }
}
