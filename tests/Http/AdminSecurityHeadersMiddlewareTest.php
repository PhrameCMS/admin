<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Theme\Http\StaticAssetResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AdminSecurityHeadersMiddlewareTest extends TestCase
{
    public function testAttachesStrictSecurityHeadersAndNoStoreOnAdminHtmlResponses(): void
    {
        $middleware = new AdminSecurityHeadersMiddleware();

        foreach (['/admin', '/admin/', '/admin/content/node/article'] as $path) {
            $request = new ServerRequest('GET', $path);
            $handler = $this->stubHandler(new Response(200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'public, max-age=60',
            ], '<h1>Admin</h1>'));

            $response = $middleware->process($request, $handler);

            self::assertSame(
                "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'",
                $response->getHeaderLine('Content-Security-Policy'),
            );
            self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
            self::assertSame('same-origin', $response->getHeaderLine('Referrer-Policy'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        }
    }

    public function testAllowsStaticAssetCachingOnAdminAssetsPrefix(): void
    {
        $middleware = new AdminSecurityHeadersMiddleware();

        // When handler omits Cache-Control, middleware supplies public, max-age=3600.
        $cssResponse = $middleware->process(
            new ServerRequest('GET', '/admin/assets/admin.css'),
            $this->stubHandler(new Response(200, ['Content-Type' => 'text/css; charset=utf-8'], 'body{}')),
        );

        self::assertSame(AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY, $cssResponse->getHeaderLine('Content-Security-Policy'));
        self::assertSame('DENY', $cssResponse->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $cssResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $cssResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('public, max-age=3600', $cssResponse->getHeaderLine('Cache-Control'));

        // When handler explicitly sets Cache-Control on 200/304 asset response, it is preserved.
        $jsResponse = $middleware->process(
            new ServerRequest('GET', '/admin/assets/admin.js'),
            $this->stubHandler(new Response(304, ['Cache-Control' => 'public, max-age=7200'])),
        );

        self::assertSame('public, max-age=7200', $jsResponse->getHeaderLine('Cache-Control'));
    }

    public function testEnforcesNoStoreOnErrorAssetResponses(): void
    {
        $middleware = new AdminSecurityHeadersMiddleware();

        $badRequest = $middleware->process(
            new ServerRequest('GET', '/admin/assets/bad.css'),
            $this->stubHandler(new Response(400, ['Content-Type' => 'text/plain'], 'Bad Request')),
        );
        self::assertSame('no-store', $badRequest->getHeaderLine('Cache-Control'));

        $notFound = $middleware->process(
            new ServerRequest('GET', '/admin/assets/missing.css'),
            $this->stubHandler(new Response(404, ['Content-Type' => 'text/plain'], 'Not Found')),
        );

        self::assertSame('no-store', $notFound->getHeaderLine('Cache-Control'));
        self::assertSame('DENY', $notFound->getHeaderLine('X-Frame-Options'));
    }

    public function testPreservesStricterNoReferrerPolicyWhenSetByHandler(): void
    {
        $middleware = new AdminSecurityHeadersMiddleware();

        $strictResponse = $middleware->process(
            new ServerRequest('GET', '/admin/login/one-time/secret-token'),
            $this->stubHandler(new Response(200, ['Referrer-Policy' => 'no-referrer'], '<h1>Confirm</h1>')),
        );
        self::assertSame('no-referrer', $strictResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('no-store', $strictResponse->getHeaderLine('Cache-Control'));

        // Weaker policies are still normalized back to same-origin.
        $weakerResponse = $middleware->process(
            new ServerRequest('GET', '/admin/login'),
            $this->stubHandler(new Response(200, ['Referrer-Policy' => 'unsafe-url'], '<h1>Login</h1>')),
        );
        self::assertSame('same-origin', $weakerResponse->getHeaderLine('Referrer-Policy'));
    }

    public function testPreservesDownstreamContentSecurityPolicyWhenSetByHandler(): void
    {
        $middleware = new AdminSecurityHeadersMiddleware();

        $svgResponse = $middleware->process(
            new ServerRequest('GET', '/admin/assets/logo.svg'),
            $this->stubHandler(new Response(200, [
                'Content-Type' => 'image/svg+xml',
                'Content-Security-Policy' => StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY,
                'Cache-Control' => StaticAssetResponder::ASSET_CACHE_CONTROL,
            ], '<svg/>')),
        );

        self::assertSame(
            StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY,
            $svgResponse->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame('DENY', $svgResponse->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $svgResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $svgResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame(StaticAssetResponder::ASSET_CACHE_CONTROL, $svgResponse->getHeaderLine('Cache-Control'));
    }

    public function testDoesNotModifyNonAdminRoutesOrPrefixCollisions(): void
    {
        $middleware = new AdminSecurityHeadersMiddleware();

        foreach (['/api/v1/content', '/mcp', '/administrator', '/admin-public/test'] as $path) {
            $response = $middleware->process(
                new ServerRequest('GET', $path),
                $this->stubHandler(new Response(200, ['Content-Type' => 'application/json'], '{}')),
            );

            self::assertFalse($response->hasHeader('Content-Security-Policy'), "Unexpected CSP on {$path}");
            self::assertFalse($response->hasHeader('X-Frame-Options'), "Unexpected X-Frame-Options on {$path}");
            self::assertFalse($response->hasHeader('X-Content-Type-Options'), "Unexpected X-Content-Type-Options on {$path}");
            self::assertFalse($response->hasHeader('Referrer-Policy'), "Unexpected Referrer-Policy on {$path}");
            self::assertFalse($response->hasHeader('Cache-Control'), "Unexpected Cache-Control on {$path}");
        }
    }

    public function testSupportsCustomPrefixesAndRootPrefix(): void
    {
        $custom = new AdminSecurityHeadersMiddleware('/cms-admin/', '/cms-admin/static');

        $htmlResponse = $custom->process(
            new ServerRequest('GET', '/cms-admin/dashboard'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame('no-store', $htmlResponse->getHeaderLine('Cache-Control'));

        $assetResponse = $custom->process(
            new ServerRequest('GET', '/cms-admin/static/app.css'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame('public, max-age=3600', $assetResponse->getHeaderLine('Cache-Control'));

        $root = new AdminSecurityHeadersMiddleware('/', '/assets/');
        $rootResponse = $root->process(
            new ServerRequest('GET', '/dashboard'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame('DENY', $rootResponse->getHeaderLine('X-Frame-Options'));
    }

    public function testRejectsInvalidPrefixes(): void
    {
        foreach (['', 'admin'] as $invalidAdminPrefix) {
            try {
                new AdminSecurityHeadersMiddleware($invalidAdminPrefix);
                self::fail("Expected AdminException for adminPrefix '{$invalidAdminPrefix}'.");
            } catch (AdminException $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
                self::assertStringContainsString('must start with "/"', $exception->getMessage());
            }
        }

        foreach (['', 'admin/assets'] as $invalidAssetsPrefix) {
            try {
                new AdminSecurityHeadersMiddleware('/admin', $invalidAssetsPrefix);
                self::fail("Expected AdminException for assetsPrefix '{$invalidAssetsPrefix}'.");
            } catch (AdminException $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
                self::assertStringContainsString('must start with "/"', $exception->getMessage());
            }
        }
    }

    private function stubHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }
}
