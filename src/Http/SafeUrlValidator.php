<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

/**
 * Validates navigation, dashboard, and entity preview URLs against unsafe schemes
 * (`javascript:`, `data:`, `vbscript:`), protocol-relative open redirects (`//`, `/\`),
 * and ASCII control characters.
 */
final readonly class SafeUrlValidator
{
    private const string RELATIVE_PATH_REGEX = '/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/';
    private const string HTTP_URL_REGEX = '/\Ahttps?:\/\/[^\s\x00-\x1F\x7F]+\z/i';

    private function __construct() {}

    /**
     * Returns true only for safe same-origin relative paths starting with `/`
     * (excluding `//`, `/\`, and control characters).
     */
    public static function isSafeRelativePath(string $url): bool
    {
        return preg_match(self::RELATIVE_PATH_REGEX, $url) === 1;
    }

    /**
     * Returns true only for safe relative `/` paths or `http://` / `https://` URLs
     * with a valid non-empty host and no whitespace/control characters.
     */
    public static function isSafeUrl(string $url): bool
    {
        if (self::isSafeRelativePath($url)) {
            return true;
        }

        if (preg_match(self::HTTP_URL_REGEX, $url) !== 1) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    /**
     * Trims surrounding spaces and returns the URL if valid, or null otherwise.
     * Any ASCII control characters (including `\r`, `\n`, `\t`, `\0`) are rejected before trimming.
     */
    public static function sanitizeUrl(?string $url): ?string
    {
        if ($url === null || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        $trimmed = trim($url, ' ');
        if ($trimmed === '') {
            return null;
        }

        return self::isSafeUrl($trimmed) ? $trimmed : null;
    }
}
