<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Exception\AdminException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class AdminSecurityHeadersMiddleware implements MiddlewareInterface
{
    public const string DEFAULT_ADMIN_PREFIX = '/admin';
    public const string DEFAULT_ASSETS_PREFIX = '/admin/assets/';

    public const string CONTENT_SECURITY_POLICY = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'";
    public const string X_FRAME_OPTIONS = 'DENY';
    public const string X_CONTENT_TYPE_OPTIONS = 'nosniff';
    public const string REFERRER_POLICY = 'same-origin';
    public const string HTML_CACHE_CONTROL = 'no-store';
    public const string ASSET_CACHE_CONTROL = 'public, max-age=3600';

    private string $adminPrefix;
    private string $assetsPrefix;

    /**
     * @throws AdminException
     */
    public function __construct(
        string $adminPrefix = self::DEFAULT_ADMIN_PREFIX,
        string $assetsPrefix = self::DEFAULT_ASSETS_PREFIX,
    ) {
        if ($adminPrefix === '' || !str_starts_with($adminPrefix, '/')) {
            throw new AdminException('Admin prefix must start with "/".');
        }

        if ($assetsPrefix === '' || !str_starts_with($assetsPrefix, '/')) {
            throw new AdminException('Admin assets prefix must start with "/".');
        }

        $this->adminPrefix = $adminPrefix === '/' ? '/' : rtrim($adminPrefix, '/');
        $this->assetsPrefix = str_ends_with($assetsPrefix, '/') ? $assetsPrefix : $assetsPrefix . '/';
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $path = $request->getUri()->getPath();

        if (!$this->isAdminPath($path)) {
            return $response;
        }

        $referrerPolicy = strtolower(trim($response->getHeaderLine('Referrer-Policy'))) === 'no-referrer'
            ? 'no-referrer'
            : self::REFERRER_POLICY;

        $response = $response
            ->withHeader('Content-Security-Policy', self::CONTENT_SECURITY_POLICY)
            ->withHeader('X-Frame-Options', self::X_FRAME_OPTIONS)
            ->withHeader('X-Content-Type-Options', self::X_CONTENT_TYPE_OPTIONS)
            ->withHeader('Referrer-Policy', $referrerPolicy);

        if ($this->isAssetPath($path) && $response->getStatusCode() >= 200 && $response->getStatusCode() < 400) {
            if (!$response->hasHeader('Cache-Control')) {
                return $response->withHeader('Cache-Control', self::ASSET_CACHE_CONTROL);
            }

            return $response;
        }

        return $response->withHeader('Cache-Control', self::HTML_CACHE_CONTROL);
    }

    private function isAdminPath(string $path): bool
    {
        if ($this->adminPrefix === '/') {
            return str_starts_with($path, '/');
        }

        return $path === $this->adminPrefix || str_starts_with($path, $this->adminPrefix . '/');
    }

    private function isAssetPath(string $path): bool
    {
        return str_starts_with($path, $this->assetsPrefix);
    }
}
