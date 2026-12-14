<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\LoginCsrfFailureResponder;
use PhrameCms\Admin\Internal\AdminCsrfRejectionScope;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use RuntimeException;

final class LoginCsrfFailureResponderTest extends TestCase
{
    private Psr17Factory $psr17;
    private LoginCsrfFailureResponder $failureResponder;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();

        $renderer = new TwigTemplateRenderer(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
        );

        $adminResponder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            menuBuilder: new AdminMenuBuilder([], $this->allowAllPolicyEnforcer()),
        );

        $this->failureResponder = new LoginCsrfFailureResponder(
            responder: $adminResponder,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
        );
    }

    public function testRendersHtml403ErrorPageWhenAcceptPrefersHtml(): void
    {
        $htmlAcceptHeaders = [
            'exact text/html' => 'text/html',
            'chrome browser form post' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'higher q for html over json' => 'text/html;q=0.9, application/json;q=0.5',
            'duplicate html ranges take max q' => 'text/html;q=0.5, text/html;q=0.9, application/json;q=0.8',
            'equal q tie favors html' => 'text/html;q=0.8, application/json;q=0.8',
            'uppercase media type and q param' => 'TEXT/HTML; Q=1.0',
            'html with extra parameters' => 'text/html; charset=utf-8; q=0.9, application/problem+json; q=0.5',
        ];

        foreach ($htmlAcceptHeaders as $label => $accept) {
            $request = $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withHeader('Accept', $accept);

            $response = $this->failureResponder->respond($request);

            self::assertSame(403, $response->getStatusCode(), "Case: {$label}");
            self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $response->getHeaderLine('Content-Type'), "Case: {$label}");
            self::assertSame(CsrfMiddleware::CACHE_CONTROL_NO_STORE, $response->getHeaderLine('Cache-Control'), "Case: {$label}");
            self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'), "Case: {$label}");

            $body = (string) $response->getBody();
            self::assertStringContainsString('<title>Forbidden — PhrameCMS Admin</title>', $body, "Case: {$label}");
            self::assertStringContainsString('403 — Forbidden', $body, "Case: {$label}");
            self::assertStringContainsString(LoginCsrfFailureResponder::HTML_ERROR_MESSAGE, $body, "Case: {$label}");
            self::assertStringContainsString('href="/admin/login"', $body, "Case: {$label}");
            self::assertStringContainsString('Back to Sign In', $body, "Case: {$label}");
        }
    }

    public function testUsesCustomLoginPathInHtmlErrorPage(): void
    {
        $renderer = new TwigTemplateRenderer(
            baseTemplatesDir: dirname(__DIR__, 2) . '/templates',
            baseNamespace: 'admin_base',
        );
        $adminResponder = new AdminResponder(
            renderer: $renderer,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            menuBuilder: new AdminMenuBuilder([], $this->allowAllPolicyEnforcer()),
        );

        $customResponder = new LoginCsrfFailureResponder(
            responder: $adminResponder,
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            loginPath: '/cms-admin/login',
        );

        $response = $customResponder->respond(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/cms-admin/login')
                ->withHeader('Accept', 'text/html'),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('href="/cms-admin/login"', (string) $response->getBody());
    }

    public function testPreservesProblemDetailsJsonWhenAcceptDoesNotPreferHtml(): void
    {
        $nonHtmlAcceptHeaders = [
            'empty accept' => '',
            'whitespace accept' => '   ',
            'explicit json' => 'application/json',
            'explicit problem+json' => 'application/problem+json',
            'wildcard only' => '*/*',
            'plain text only' => 'text/plain',
            'html explicitly excluded with q=0' => 'text/html;q=0',
            'html excluded after extra param' => 'text/html; charset=utf-8; q=0',
            'json preferred over html' => 'text/html;q=0.5, application/json;q=0.9',
            'problem+json preferred over html' => 'text/html;q=0.8, application/problem+json;q=0.9',
            'duplicate json ranges take max q' => 'application/json;q=0.5, application/json;q=0.9, text/html;q=0.8',
            'json without q beats lower-q html' => 'application/json, text/html;q=0.8',
        ];

        foreach ($nonHtmlAcceptHeaders as $label => $accept) {
            $request = $this->psr17->createServerRequest('POST', 'https://example.test/admin/login/one-time');
            if ($accept !== '') {
                $request = $request->withHeader('Accept', $accept);
            }

            $response = $this->failureResponder->respond($request);

            self::assertSame(403, $response->getStatusCode(), "Case: {$label}");
            self::assertSame(ProblemDetailsResponder::CONTENT_TYPE, $response->getHeaderLine('Content-Type'), "Case: {$label}");
            self::assertSame(CsrfMiddleware::CACHE_CONTROL_NO_STORE, $response->getHeaderLine('Cache-Control'), "Case: {$label}");

            $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([
                'type' => CsrfMiddleware::FORBIDDEN_TYPE,
                'title' => 'Forbidden',
                'status' => 403,
                'detail' => 'Invalid or missing CSRF token.',
                'instance' => '/admin/login/one-time',
            ], $decoded, "Case: {$label}");
        }
    }

    public function testProblemDetailsOmitsInstanceWhenRequestPathIsEmpty(): void
    {
        $request = $this->psr17
            ->createServerRequest('POST', '')
            ->withHeader('Accept', 'application/json');

        $response = $this->failureResponder->respond($request);
        $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayNotHasKey('instance', $decoded);
        self::assertSame(403, $decoded['status'] ?? null);
    }

    public function testCsrfRejectionScopeTracksActiveRequestIsolatesNestingAndCleansUpOnException(): void
    {
        self::assertFalse(AdminCsrfRejectionScope::wasRejected());

        // Calling markRejected outside an active scope is a safe no-op
        AdminCsrfRejectionScope::markRejected();
        self::assertFalse(AdminCsrfRejectionScope::wasRejected());

        $outerBefore = null;
        $innerAfterMark = null;
        $outerAfterInner = null;

        AdminCsrfRejectionScope::run(static function () use (&$outerBefore, &$innerAfterMark, &$outerAfterInner): void {
            $outerBefore = AdminCsrfRejectionScope::wasRejected();

            AdminCsrfRejectionScope::run(static function () use (&$innerAfterMark): void {
                AdminCsrfRejectionScope::markRejected();
                $innerAfterMark = AdminCsrfRejectionScope::wasRejected();
            });

            $outerAfterInner = AdminCsrfRejectionScope::wasRejected();
        });

        self::assertFalse($outerBefore);
        self::assertTrue($innerAfterMark);
        self::assertFalse($outerAfterInner);
        self::assertFalse(AdminCsrfRejectionScope::wasRejected());

        // Scope cleans up even if callback throws
        try {
            AdminCsrfRejectionScope::run(static function (): void {
                AdminCsrfRejectionScope::markRejected();
                self::assertTrue(AdminCsrfRejectionScope::wasRejected());

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }
        self::assertFalse(AdminCsrfRejectionScope::wasRejected());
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
