<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Core\Exception\ValidationException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared form-parsing and validation-error formatting helpers for Admin UI controllers.
 */
final readonly class AdminRequestHelper
{
    private function __construct() {}

    /**
     * Extracts parsed form data from a PSR-7 request, falling back to URL-encoded body parsing.
     *
     * @return array<array-key, mixed>
     */
    public static function extractFormData(ServerRequestInterface $request): array
    {
        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && $parsedBody !== []) {
            return $parsedBody;
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            $rawBody = (string) $request->getBody();
            if ($rawBody !== '') {
                $decoded = [];
                parse_str($rawBody, $decoded);

                return $decoded;
            }
        }

        return is_array($parsedBody) ? $parsedBody : [];
    }

    /**
     * Extracts a trimmed string parameter from a form or query array.
     *
     * @param array<array-key, mixed> $params
     */
    public static function stringParam(array $params, string $key): string
    {
        $value = $params[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Interprets common HTML checkbox / hidden flag values as a boolean.
     */
    public static function isTruthyFlag(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    /**
     * Formats a ValidationException into a flat list of human-readable messages.
     *
     * @return list<string>
     */
    public static function extractValidationMessages(ValidationException $exception): array
    {
        $messages = [];
        foreach ($exception->errors() as $error) {
            $messages[] = $error->path !== ''
                ? sprintf('%s: %s', $error->path, $error->message)
                : $error->message;
        }

        if ($messages === []) {
            $messages[] = $exception->getMessage();
        }

        return $messages;
    }
}
