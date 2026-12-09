<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use InvalidArgumentException;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class AdminSecurityHeadersMiddleware implements MiddlewareInterface
{
    public const string DEFAULT_ADMIN_PREFIX = '/admin';
    public const string DEFAULT_ASSETS_PREFIX = '/admin/assets/';

    public const string CONTENT_SECURITY_POLICY = SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY;
    public const string X_FRAME_OPTIONS = SecurityHeadersMiddleware::DEFAULT_X_FRAME_OPTIONS;
    public const string X_CONTENT_TYPE_OPTIONS = SecurityHeadersMiddleware::DEFAULT_X_CONTENT_TYPE_OPTIONS;
    public const string REFERRER_POLICY = SecurityHeadersMiddleware::DEFAULT_REFERRER_POLICY;
    public const string HTML_CACHE_CONTROL = SecurityHeadersMiddleware::DEFAULT_HTML_CACHE_CONTROL;
    public const string ASSET_CACHE_CONTROL = SecurityHeadersMiddleware::DEFAULT_ASSET_CACHE_CONTROL;

    private SecurityHeadersMiddleware $delegate;

    /**
     * @throws AdminException
     */
    public function __construct(
        string $adminPrefix = self::DEFAULT_ADMIN_PREFIX,
        string $assetsPrefix = self::DEFAULT_ASSETS_PREFIX,
    ) {
        try {
            $this->delegate = new SecurityHeadersMiddleware(
                pathPrefix: $adminPrefix,
                assetsPrefix: $assetsPrefix,
                contentSecurityPolicy: self::CONTENT_SECURITY_POLICY,
                xFrameOptions: self::X_FRAME_OPTIONS,
                xContentTypeOptions: self::X_CONTENT_TYPE_OPTIONS,
                referrerPolicy: self::REFERRER_POLICY,
                htmlCacheControl: self::HTML_CACHE_CONTROL,
                assetCacheControl: self::ASSET_CACHE_CONTROL,
            );
        } catch (InvalidArgumentException $exception) {
            throw new AdminException($exception->getMessage(), previous: $exception);
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $this->delegate->process($request, $handler);
    }
}
