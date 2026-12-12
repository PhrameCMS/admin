<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Support;

/**
 * Fast, memoized bcrypt (cost 4) password hasher strictly for in-process integration tests.
 *
 * Avoids repetitive production-cost Argon2id/bcrypt hashing in test fixtures so integration
 * runs and Infection mutation testing stay fast without altering production hashing.
 */
final class TestPasswordHasher
{
    /** @var array<string, string> */
    private static array $cache = [];

    public static function hash(string $password): string
    {
        return self::$cache[$password] ??= password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }
}
