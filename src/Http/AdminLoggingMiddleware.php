<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use JsonException;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Internal\AdminCsrfRejectionScope;
use PhrameCms\Admin\Internal\AdminLoggedExceptionScope;
use PhrameCms\Admin\Internal\AdminLogPathSanitizer;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Logs CSRF validation rejections (warning) and unhandled Admin controller exceptions (error)
 * on the `admin` PSR-3 channel without exposing raw CSRF tokens, session IDs, or cookies.
 */
final readonly class AdminLoggingMiddleware implements MiddlewareInterface
{
    public const string LOG_CHANNEL = 'admin';
    public const string DEFAULT_ADMIN_PREFIX = AdminSecurityHeadersMiddleware::DEFAULT_ADMIN_PREFIX;

    private const string CSRF_REJECTION_DETAIL = 'Invalid or missing CSRF token.';

    private string $adminPrefix;

    /**
     * @throws AdminException
     */
    public function __construct(
        private ?LoggerChannelFactoryInterface $loggerFactory = null,
        string $adminPrefix = self::DEFAULT_ADMIN_PREFIX,
    ) {
        $this->adminPrefix = self::normalizePrefix($adminPrefix);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $loggerFactory = $this->loggerFactory;
        if (
            $loggerFactory === null
            || !self::matchesPrefix($request->getUri()->getPath(), $this->adminPrefix)
        ) {
            return $handler->handle($request);
        }

        return AdminLoggedExceptionScope::run(fn(): ResponseInterface => AdminCsrfRejectionScope::run(function () use ($request, $handler, $loggerFactory): ResponseInterface {
            try {
                $response = $handler->handle($request);
            } catch (Throwable $exception) {
                if (!AdminLoggedExceptionScope::wasLogged($exception)) {
                    $this->logUnhandledException($loggerFactory, $request, $exception);
                }

                throw $exception;
            }

            if (AdminCsrfRejectionScope::wasRejected() || self::isCsrfRejectionResponse($response)) {
                $this->logCsrfRejection($loggerFactory, $request);
            }

            return $response;
        }));
    }

    private function logCsrfRejection(
        LoggerChannelFactoryInterface $loggerFactory,
        ServerRequestInterface $request,
    ): void {
        $routeAttr = $request->getAttribute(HttpKernel::ROUTE_ATTRIBUTE);
        $route = $routeAttr instanceof Route ? $routeAttr : null;

        $context = [
            'http_method' => strtoupper($request->getMethod()),
            'http_path' => AdminLogPathSanitizer::sanitize($request->getUri()->getPath(), $route),
        ];

        if ($route !== null) {
            $context['route'] = $route->name;
        }

        $loggerFactory->channel(self::LOG_CHANNEL)->warning(
            'Admin CSRF validation rejected.',
            $context,
        );
    }

    private function logUnhandledException(
        LoggerChannelFactoryInterface $loggerFactory,
        ServerRequestInterface $request,
        Throwable $exception,
    ): void {
        $routeAttr = $request->getAttribute(HttpKernel::ROUTE_ATTRIBUTE);
        $route = $routeAttr instanceof Route ? $routeAttr : null;

        $context = [
            'exception' => $exception,
            'http_method' => strtoupper($request->getMethod()),
            'http_path' => AdminLogPathSanitizer::sanitize($request->getUri()->getPath(), $route),
        ];

        if ($route !== null) {
            $context['route'] = $route->name;
            $context['controller'] = is_string($route->handler) ? $route->handler : $route->name;
        }

        $loggerFactory->channel(self::LOG_CHANNEL)->error(
            'Unhandled exception in admin controller.',
            $context,
        );
    }

    private static function isCsrfRejectionResponse(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 403) {
            return false;
        }

        $contentType = strtolower(trim($response->getHeaderLine('Content-Type')));
        if (!str_starts_with($contentType, ProblemDetailsResponder::CONTENT_TYPE)) {
            return false;
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $raw = $body->getContents();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($decoded) && ($decoded['detail'] ?? null) === self::CSRF_REJECTION_DETAIL;
    }

    /**
     * @throws AdminException
     */
    private static function normalizePrefix(string $prefix): string
    {
        if (!str_starts_with($prefix, '/')) {
            throw new AdminException('Admin prefix must start with "/".');
        }

        $trimmed = rtrim($prefix, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }

    private static function matchesPrefix(string $path, string $prefix): bool
    {
        if ($prefix === '/') {
            return true;
        }

        $normalizedPath = rtrim($path, '/');
        if ($normalizedPath === '') {
            $normalizedPath = '/';
        }

        return $normalizedPath === $prefix || str_starts_with($normalizedPath, $prefix . '/');
    }
}
