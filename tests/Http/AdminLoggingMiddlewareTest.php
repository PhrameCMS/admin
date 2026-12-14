<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminLoggingMiddleware;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Internal\AdminLoggedExceptionScope;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Admin\Tests\Support\RecordingLoggerChannelFactory;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Exception\TemplateException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class AdminLoggingMiddlewareTest extends TestCase
{
    public function testLogsCsrfRejectionAtWarningWithoutLeakingTokensOrSessionCookies(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);
        $psr17 = new Psr17Factory();
        $csrfMiddleware = new CsrfMiddleware($psr17, $psr17, cookiePath: '/admin');

        $secretCookieToken = str_repeat('a', 64);
        $secretSubmittedToken = 'submitted-secret-csrf-token-9999';
        $secretSessionCookie = 'phm_sess_super_secret_cookie_value';

        $route = new Route('admin.login.submit', ['POST'], '/admin/login', static fn(): ResponseInterface => new Response(200));
        $request = (new ServerRequest('post', 'http://localhost/admin/login'))
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $route)
            ->withCookieParams([
                CsrfMiddleware::DEFAULT_COOKIE_NAME => $secretCookieToken,
                'phrame_session' => $secretSessionCookie,
            ])
            ->withParsedBody([
                '_csrf' => $secretSubmittedToken,
                'username' => 'admin',
            ]);

        $response = $middleware->process(
            $request,
            new class ($csrfMiddleware) implements RequestHandlerInterface {
                public function __construct(private readonly CsrfMiddleware $csrfMiddleware) {}

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->csrfMiddleware->process(
                        $request,
                        new class implements RequestHandlerInterface {
                            public function handle(ServerRequestInterface $request): ResponseInterface
                            {
                                return new Response(200);
                            }
                        },
                    );
                }
            },
        );

        self::assertSame(403, $response->getStatusCode());
        // Stream must remain readable (rewound) after middleware inspection
        $bodyContents = $response->getBody()->getContents();
        self::assertStringContainsString('Invalid or missing CSRF token.', $bodyContents);

        $records = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $records);
        self::assertSame('warning', $records[0]['level']);
        self::assertSame('Admin CSRF validation rejected.', $records[0]['message']);
        self::assertSame(
            [
                'http_method' => 'POST',
                'http_path' => '/admin/login',
                'route' => 'admin.login.submit',
            ],
            $records[0]['context'],
        );

        $serialized = json_encode($records[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secretCookieToken, $serialized);
        self::assertStringNotContainsString($secretSubmittedToken, $serialized);
        self::assertStringNotContainsString($secretSessionCookie, $serialized);
    }

    public function testLogsCsrfRejectionEvenWhenResponseBodyCursorIsAtEndAndContentTypeHasCharset(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);

        $response = new Response(
            403,
            ['Content-Type' => '  Application/Problem+Json; charset=utf-8 '],
            json_encode([
                'type' => 'https://phramecms.dev/problems/forbidden',
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'Invalid or missing CSRF token.',
            ], JSON_THROW_ON_ERROR),
        );
        // Simulate stream already read to EOF by an inner layer
        $response->getBody()->getContents();
        self::assertTrue($response->getBody()->eof());

        $returned = $middleware->process(
            new ServerRequest('POST', '/admin/roles/create'),
            $this->stubResponseHandler($response),
        );

        self::assertSame(403, $returned->getStatusCode());
        self::assertSame(0, $returned->getBody()->tell());
        self::assertStringContainsString('Invalid or missing CSRF token.', $returned->getBody()->getContents());

        $records = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $records);
        self::assertSame('warning', $records[0]['level']);
        self::assertSame(
            [
                'http_method' => 'POST',
                'http_path' => '/admin/roles/create',
            ],
            $records[0]['context'],
        );
    }

    public function testDoesNotLogNonCsrf403OrNon403Responses(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);

        $cases = [
            new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<h1>OK</h1>'),
            new Response(302, ['Location' => '/admin/login']),
            new Response(403, ['Content-Type' => 'text/html; charset=utf-8'], '<h1>403 Permission Denied</h1>'),
            new Response(
                403,
                ['Content-Type' => ProblemDetailsResponder::CONTENT_TYPE],
                json_encode(['status' => 403, 'detail' => 'Insufficient permissions.'], JSON_THROW_ON_ERROR),
            ),
            new Response(
                403,
                ['Content-Type' => ProblemDetailsResponder::CONTENT_TYPE],
                'not-valid-json',
            ),
            new Response(
                403,
                ['Content-Type' => ProblemDetailsResponder::CONTENT_TYPE],
                '"Invalid or missing CSRF token."',
            ),
            new Response(
                403,
                ['Content-Type' => 'application/json'],
                json_encode(['detail' => 'Invalid or missing CSRF token.'], JSON_THROW_ON_ERROR),
            ),
        ];

        foreach ($cases as $index => $candidateResponse) {
            $result = $middleware->process(
                new ServerRequest('POST', '/admin/content'),
                $this->stubResponseHandler($candidateResponse),
            );
            self::assertSame($candidateResponse->getStatusCode(), $result->getStatusCode(), "Case #{$index}");
        }

        self::assertSame([], $loggerFactory->records);
    }

    public function testLogsUnhandledAdminControllerExceptionWithRouteAndStringHandlerIdentifier(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);
        $boom = new RuntimeException('Unexpected storage failure.');

        $stringRoute = new Route('acme.admin.report', ['GET'], '/admin/reports', 'Acme\\Admin\\ReportController');
        $request = (new ServerRequest('get', 'http://localhost/admin/reports'))
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $stringRoute);

        try {
            $middleware->process($request, $this->stubThrowingHandler($boom));
            self::fail('Expected RuntimeException to be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($boom, $caught);
        }

        $records = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $records);
        self::assertSame('error', $records[0]['level']);
        self::assertSame('Unhandled exception in admin controller.', $records[0]['message']);
        self::assertSame($boom, $records[0]['context']['exception'] ?? null);
        self::assertSame('GET', $records[0]['context']['http_method'] ?? null);
        self::assertSame('/admin/reports', $records[0]['context']['http_path'] ?? null);
        self::assertSame('acme.admin.report', $records[0]['context']['route'] ?? null);
        self::assertSame('Acme\\Admin\\ReportController', $records[0]['context']['controller'] ?? null);
    }

    public function testLogsUnhandledAdminControllerExceptionWithClosureRouteAndWithoutRouteAttribute(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);
        $boom = new RuntimeException('Closure route failure.');

        $closureRoute = new Route('admin.dashboard', ['GET'], '/admin', static fn(): ResponseInterface => new Response(200));
        $request = (new ServerRequest('GET', 'http://localhost/admin'))
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $closureRoute);

        try {
            $middleware->process($request, $this->stubThrowingHandler($boom));
            self::fail('Expected RuntimeException to be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($boom, $caught);
        }

        $records = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $records);
        self::assertSame('admin.dashboard', $records[0]['context']['route'] ?? null);
        self::assertSame('admin.dashboard', $records[0]['context']['controller'] ?? null);

        // Request without Route attribute still logs exception, http_method, and http_path without route/controller keys
        $loggerFactory->clear();
        $secondBoom = new RuntimeException('No route attribute failure.');
        try {
            $middleware->process(new ServerRequest('POST', '/admin/custom'), $this->stubThrowingHandler($secondBoom));
            self::fail('Expected RuntimeException to be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($secondBoom, $caught);
        }

        $secondRecords = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $secondRecords);
        self::assertSame(
            [
                'exception' => $secondBoom,
                'http_method' => 'POST',
                'http_path' => '/admin/custom',
            ],
            $secondRecords[0]['context'],
        );
    }

    public function testRedactsPathEmbeddedOneTimeLoginTokenInExceptionAndCsrfLogs(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);
        $secretToken = 'phm_otl_super_secret_token_987654321';
        $boom = new RuntimeException('Simulated database error.');

        // 1. With matched admin.login.one_time.form Route attribute
        $route = new Route(
            'admin.login.one_time.form',
            ['GET'],
            '/admin/login/one-time/{token}',
            static fn(): ResponseInterface => new Response(200),
        );
        $request = (new ServerRequest('GET', 'http://localhost/admin/login/one-time/' . $secretToken))
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $route);

        try {
            $middleware->process($request, $this->stubThrowingHandler($boom));
            self::fail('Expected RuntimeException to be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($boom, $caught);
        }

        $records = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $records);
        self::assertSame('/admin/login/one-time/{token}', $records[0]['context']['http_path'] ?? null);
        self::assertSame('admin.login.one_time.form', $records[0]['context']['route'] ?? null);
        self::assertStringNotContainsString(
            $secretToken,
            json_encode([
                'message' => $records[0]['message'],
                'http_path' => $records[0]['context']['http_path'] ?? null,
                'route' => $records[0]['context']['route'] ?? null,
                'controller' => $records[0]['context']['controller'] ?? null,
            ], JSON_THROW_ON_ERROR),
        );

        // 2. Without Route attribute (fallback path pattern redaction)
        $loggerFactory->clear();
        try {
            $middleware->process(
                new ServerRequest('GET', 'http://localhost/admin/login/one-time/' . $secretToken),
                $this->stubThrowingHandler($boom),
            );
            self::fail('Expected RuntimeException to be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($boom, $caught);
        }

        $fallbackRecords = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $fallbackRecords);
        self::assertSame('/admin/login/one-time/{token}', $fallbackRecords[0]['context']['http_path'] ?? null);
        self::assertStringNotContainsString($secretToken, (string) ($fallbackRecords[0]['context']['http_path'] ?? ''));

        // 3. CSRF rejection on a path containing /login/one-time/<secret> also redacts http_path
        $loggerFactory->clear();
        $csrf403 = new Response(
            403,
            ['Content-Type' => ProblemDetailsResponder::CONTENT_TYPE],
            json_encode(['detail' => 'Invalid or missing CSRF token.'], JSON_THROW_ON_ERROR),
        );
        $middleware->process(
            new ServerRequest('POST', 'http://localhost/admin/login/one-time/' . $secretToken),
            $this->stubResponseHandler($csrf403),
        );

        $csrfRecords = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $csrfRecords);
        self::assertSame('warning', $csrfRecords[0]['level']);
        self::assertSame('/admin/login/one-time/{token}', $csrfRecords[0]['context']['http_path'] ?? null);
        self::assertStringNotContainsString($secretToken, json_encode($csrfRecords[0], JSON_THROW_ON_ERROR));
    }

    public function testDoesNotDoubleLogTemplateExceptionAlreadyLoggedByAdminResponder(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);
        $psr17 = new Psr17Factory();
        $templateError = new TemplateException('Undefined variable "missing" in broken.html.twig.');

        $failingRenderer = new class ($templateError) implements TemplateRendererInterface {
            public function __construct(private readonly TemplateException $exception) {}

            public function render(string $template, array $context = []): string
            {
                throw $this->exception;
            }
        };

        $responder = new AdminResponder(
            renderer: $failingRenderer,
            responseFactory: $psr17,
            streamFactory: $psr17,
            menuBuilder: new AdminMenuBuilder([], $this->allowAllPolicyEnforcer()),
            loggerFactory: $loggerFactory,
        );

        $route = new Route('admin.dashboard', ['GET'], '/admin', static fn(): ResponseInterface => new Response(200));
        $request = (new ServerRequest('GET', 'http://localhost/admin'))
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $route);

        try {
            $middleware->process(
                $request,
                new class ($responder) implements RequestHandlerInterface {
                    public function __construct(private readonly AdminResponder $responder) {}

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        return $this->responder->renderPage($request, 'broken.html.twig', 'Broken');
                    }
                },
            );
            self::fail('Expected TemplateException to be rethrown.');
        } catch (TemplateException $caught) {
            self::assertSame($templateError, $caught);
        }

        // Logged exactly once by AdminResponder with template identifier; not duplicated by middleware
        $records = $loggerFactory->recordsForChannel('admin');
        self::assertCount(1, $records);
        self::assertSame('error', $records[0]['level']);
        self::assertSame('Failed to render admin template.', $records[0]['message']);
        self::assertSame($templateError, $records[0]['context']['exception'] ?? null);
        self::assertSame('broken.html.twig', $records[0]['context']['template'] ?? null);
        self::assertSame('/admin', $records[0]['context']['http_path'] ?? null);
        self::assertSame('admin.dashboard', $records[0]['context']['route'] ?? null);

        // Scope must be completely cleared after middleware finishes so reusing the same exception later still logs
        self::assertFalse(AdminLoggedExceptionScope::wasLogged($templateError));

        $loggerFactory->clear();
        try {
            $middleware->process($request, $this->stubThrowingHandler($templateError));
            self::fail('Expected TemplateException to be rethrown.');
        } catch (TemplateException $caught) {
            self::assertSame($templateError, $caught);
        }

        self::assertCount(1, $loggerFactory->recordsForChannel('admin'));
        self::assertSame('Unhandled exception in admin controller.', $loggerFactory->recordsForChannel('admin')[0]['message']);
    }

    public function testNestedLoggedExceptionScopePreservesTrackingUntilOutermostExits(): void
    {
        $exception = new RuntimeException('Nested scope failure.');
        $seenInner = false;
        $seenAfterInnerBeforeOuterExit = false;

        AdminLoggedExceptionScope::run(static function () use ($exception, &$seenInner, &$seenAfterInnerBeforeOuterExit): void {
            AdminLoggedExceptionScope::run(static function () use ($exception, &$seenInner): void {
                AdminLoggedExceptionScope::markLogged($exception);
                $seenInner = AdminLoggedExceptionScope::wasLogged($exception);
            });

            $seenAfterInnerBeforeOuterExit = AdminLoggedExceptionScope::wasLogged($exception);
        });

        self::assertTrue($seenInner);
        self::assertTrue($seenAfterInnerBeforeOuterExit);
        self::assertFalse(AdminLoggedExceptionScope::wasLogged($exception));
    }

    public function testIgnoresNonAdminRoutesPrefixCollisionsAndNullLoggerFactory(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $middleware = new AdminLoggingMiddleware($loggerFactory);
        $csrf403 = new Response(
            403,
            ['Content-Type' => ProblemDetailsResponder::CONTENT_TYPE],
            json_encode(['detail' => 'Invalid or missing CSRF token.'], JSON_THROW_ON_ERROR),
        );

        foreach (['', '/', '/api/v1/content', '/administrator', '/admin-public/test'] as $path) {
            $result = $middleware->process(
                new ServerRequest('POST', $path),
                $this->stubResponseHandler($csrf403),
            );
            self::assertSame(403, $result->getStatusCode(), "Path {$path}");

            $boom = new RuntimeException("Boom on {$path}");
            try {
                $middleware->process(new ServerRequest('GET', $path), $this->stubThrowingHandler($boom));
                self::fail("Expected RuntimeException on {$path}");
            } catch (RuntimeException $caught) {
                self::assertSame($boom, $caught);
            }
        }

        self::assertSame([], $loggerFactory->records);

        // Null logger factory passes through without error
        $nullMiddleware = new AdminLoggingMiddleware(null);
        $response = $nullMiddleware->process(
            new ServerRequest('POST', '/admin/roles/create'),
            $this->stubResponseHandler($csrf403),
        );
        self::assertSame(403, $response->getStatusCode());
    }

    public function testSupportsCustomAndRootAdminPrefixesAndRejectsInvalidPrefix(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $csrf403 = new Response(
            403,
            ['Content-Type' => ProblemDetailsResponder::CONTENT_TYPE],
            json_encode(['detail' => 'Invalid or missing CSRF token.'], JSON_THROW_ON_ERROR),
        );

        $custom = new AdminLoggingMiddleware($loggerFactory, '/cms-admin/');
        $custom->process(new ServerRequest('POST', '/cms-admin/'), $this->stubResponseHandler($csrf403));
        $custom->process(new ServerRequest('POST', '/cms-admin/users'), $this->stubResponseHandler($csrf403));
        $custom->process(new ServerRequest('POST', '/cms-administrator'), $this->stubResponseHandler($csrf403));
        self::assertCount(2, $loggerFactory->recordsForChannel('admin'));

        $loggerFactory->clear();
        $root = new AdminLoggingMiddleware($loggerFactory, '/');
        $root->process(new ServerRequest('POST', '/anything'), $this->stubResponseHandler($csrf403));
        self::assertCount(1, $loggerFactory->recordsForChannel('admin'));

        foreach (['', 'admin'] as $invalidPrefix) {
            try {
                new AdminLoggingMiddleware($loggerFactory, $invalidPrefix);
                self::fail("Expected AdminException for prefix '{$invalidPrefix}'.");
            } catch (AdminException $exception) {
                self::assertSame('Admin prefix must start with "/".', $exception->getMessage());
            }
        }
    }

    private function stubResponseHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    private function stubThrowingHandler(RuntimeException|TemplateException $exception): RequestHandlerInterface
    {
        return new class ($exception) implements RequestHandlerInterface {
            public function __construct(private readonly RuntimeException|TemplateException $exception) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };
    }

    private function allowAllPolicyEnforcer(): PolicyEnforcerInterface
    {
        return new class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}
        };
    }
}
