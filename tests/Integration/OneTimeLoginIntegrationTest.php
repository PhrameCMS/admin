<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\OneTimeLoginPurpose;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\UserModule;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class OneTimeLoginIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private Psr17Factory $psr17;
    private OneTimeLoginManagerInterface $oneTimeLogin;
    private UserRepositoryInterface $users;
    private DateTimeImmutable $currentTime;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->currentTime = new DateTimeImmutable('2026-11-25T12:00:00+00:00', new DateTimeZone('UTC'));

        $clock = new class ($this->currentTime) implements ClockInterface {
            public function __construct(public DateTimeImmutable &$now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $psr17 = $this->psr17;
        $clockModule = new class ($psr17, $clock) implements ModuleInterface {
            public function __construct(
                private readonly Psr17Factory $psr17,
                private readonly ClockInterface $clock,
            ) {}

            public function name(): string
            {
                return 'test.one_time_login_deps';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(ResponseFactoryInterface::class, fn(): ResponseFactoryInterface => $this->psr17);
                $builder->singleton(StreamFactoryInterface::class, fn(): StreamFactoryInterface => $this->psr17);
                $builder->singleton(ClockInterface::class, fn(): ClockInterface => $this->clock);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $this->kernel = new Kernel([
            $clockModule,
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
        ]);
        $this->kernel->boot();

        $httpKernel = $this->kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->httpKernel = $httpKernel;

        $manager = $this->kernel->container()->get(OneTimeLoginManagerInterface::class);
        self::assertInstanceOf(OneTimeLoginManagerInterface::class, $manager);
        $this->oneTimeLogin = $manager;

        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->users = $users;

        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);

        $roles->save(new Role('role_admin', 'admin', 'Administrator', ['*']));
        $this->users->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.com',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $this->currentTime,
            updatedAt: $this->currentTime,
            passwordHash: TestPasswordHasher::hash('InitialPass123!'),
        ));
    }

    public function testPrefetchSafeGetConfirmationAndSingleUsePostRedemptionFlow(): void
    {
        $issued = $this->oneTimeLogin->issue(
            userId: 'usr_admin',
            purpose: OneTimeLoginPurpose::Login,
            ttlSeconds: 900,
            redirectPath: '/admin/content',
        );

        // 1. First GET returns 200 with strict security headers, issues phrame_csrf cookie, and does not consume token
        $get1 = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $issued->plaintextToken),
        );
        self::assertSame(200, $get1->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $get1->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $get1->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $get1->getHeaderLine('Referrer-Policy'));
        self::assertSame(AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS, $get1->getHeaderLine('X-Frame-Options'));

        $getSetCookies = $get1->getHeader('Set-Cookie');
        self::assertCount(1, $getSetCookies);
        self::assertStringStartsWith(CsrfMiddleware::DEFAULT_COOKIE_NAME . '=', $getSetCookies[0]);
        self::assertStringContainsString('Path=/admin; HttpOnly; SameSite=Lax', $getSetCookies[0]);
        self::assertStringNotContainsString(SessionCookie::DEFAULT_NAME . '=', $getSetCookies[0]);

        $csrfToken = self::extractCookieValue($getSetCookies[0], CsrfMiddleware::DEFAULT_COOKIE_NAME);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $csrfToken);

        $html = (string) $get1->getBody();
        self::assertStringContainsString('Log in as admin', $html);
        self::assertStringContainsString('action="/admin/login/one-time"', $html);
        self::assertStringContainsString(sprintf('<input type="hidden" name="_csrf" value="%s">', $csrfToken), $html);
        self::assertStringContainsString('name="token"', $html);
        self::assertStringContainsString($issued->plaintextToken, $html);
        self::assertStringContainsString('btn btn-primary btn-block', $html);
        self::assertStringContainsString('autofocus', $html);
        self::assertStringContainsString('<time datetime="2026-11-25T12:15:00+00:00">2026-11-25 12:15 UTC</time>', $html);

        // 2. Second GET (simulating email scanner / link prefetcher) still returns 200 and reuses valid CSRF cookie
        $get2 = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $issued->plaintextToken)
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken]),
        );
        self::assertSame(200, $get2->getStatusCode());
        self::assertSame([], $get2->getHeader('Set-Cookie'));

        // 3. POST with valid CSRF consumes token, sets HttpOnly session cookie, clears phrame_csrf, redirects 303
        $post = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withBody($this->psr17->createStream(http_build_query([
                    '_csrf' => $csrfToken,
                    'token' => $issued->plaintextToken,
                ]))),
        );

        self::assertSame(303, $post->getStatusCode());
        self::assertSame('/admin/content', $post->getHeaderLine('Location'));
        self::assertSame('no-store', $post->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $post->getHeaderLine('Referrer-Policy'));

        $setCookies = $post->getHeader('Set-Cookie');
        self::assertCount(2, $setCookies);
        self::assertStringContainsString(SessionCookie::DEFAULT_NAME . '=', $setCookies[0]);
        self::assertStringContainsString('HttpOnly', $setCookies[0]);
        self::assertStringContainsString('SameSite=Lax', $setCookies[0]);
        self::assertStringContainsString('Path=/admin', $setCookies[0]);
        self::assertStringNotContainsString('; Secure', $setCookies[0]);
        self::assertSame(
            CsrfMiddleware::clearCookieHeader(path: '/admin', secure: false),
            $setCookies[1],
        );

        $sessionToken = self::extractCookieValue($setCookies[0], SessionCookie::DEFAULT_NAME);
        self::assertNotSame('', $sessionToken);

        // 4. Resulting session cookie authenticates GET /admin
        $dashboard = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboard->getStatusCode());

        // 5. Replaying POST or GET with already-consumed token returns 410 and sets no session cookie
        $replayPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withBody($this->psr17->createStream(http_build_query([
                    '_csrf' => $csrfToken,
                    'token' => $issued->plaintextToken,
                ]))),
        );
        self::assertSame(410, $replayPost->getStatusCode());
        self::assertSame('', $replayPost->getHeaderLine('Set-Cookie'));
        self::assertSame('no-store', $replayPost->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $replayPost->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString('/admin/login', (string) $replayPost->getBody());

        $replayGet = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $issued->plaintextToken)
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken]),
        );
        self::assertSame(410, $replayGet->getStatusCode());
        self::assertStringContainsString('already been used', (string) $replayGet->getBody());
    }

    public function testDefaultRedirectAndNonAdminRedirectFallbackToDashboard(): void
    {
        $csrfToken = str_repeat('a0', 32);

        // Null redirect defaults to /admin (HTTPS also marks cleared CSRF cookie Secure)
        $issuedDefault = $this->oneTimeLogin->issue(userId: 'usr_admin', ttlSeconds: 600);
        $postDefault = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'token' => $issuedDefault->plaintextToken,
                ]),
        );
        self::assertSame(303, $postDefault->getStatusCode());
        self::assertSame('/admin', $postDefault->getHeaderLine('Location'));
        $httpsCookies = $postDefault->getHeader('Set-Cookie');
        self::assertCount(2, $httpsCookies);
        self::assertStringEndsWith('; Secure', $httpsCookies[0]);
        self::assertSame(CsrfMiddleware::clearCookieHeader(path: '/admin', secure: true), $httpsCookies[1]);

        // Non-admin relative path falls back safely to /admin
        $issuedOutside = $this->oneTimeLogin->issue(
            userId: 'usr_admin',
            ttlSeconds: 600,
            redirectPath: '/other-area',
        );
        $postOutside = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'token' => $issuedOutside->plaintextToken,
                ]),
        );
        self::assertSame(303, $postOutside->getStatusCode());
        self::assertSame('/admin', $postOutside->getHeaderLine('Location'));
    }

    public function testOneTimeLoginPostRejectsMissingOrInvalidCsrfWithoutConsumingToken(): void
    {
        $issued = $this->oneTimeLogin->issue(
            userId: 'usr_admin',
            purpose: OneTimeLoginPurpose::Login,
            ttlSeconds: 900,
            redirectPath: '/admin/content',
        );

        $getResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'https://example.test/admin/login/one-time/' . $issued->plaintextToken),
        );
        self::assertSame(200, $getResponse->getStatusCode());
        $csrfToken = self::extractCookieValue($getResponse->getHeaderLine('Set-Cookie'), CsrfMiddleware::DEFAULT_COOKIE_NAME);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $csrfToken);

        $rejectedRequests = [
            'missing cookie and field' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withParsedBody(['token' => $issued->plaintextToken]),
            'missing form token' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody(['token' => $issued->plaintextToken]),
            'mismatched form token' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => str_repeat('b1', 32),
                    'token' => $issued->plaintextToken,
                ]),
            'cross-site fetch metadata' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withHeader('Sec-Fetch-Site', 'cross-site')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'token' => $issued->plaintextToken,
                ]),
            'mismatched origin' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withHeader('Origin', 'https://evil.example')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'token' => $issued->plaintextToken,
                ]),
        ];

        foreach ($rejectedRequests as $label => $request) {
            $response = $this->httpKernel->handle($request);
            self::assertSame(403, $response->getStatusCode(), "Expected 403 for one-time CSRF case: {$label}");
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame([], $response->getHeader('Set-Cookie'));
        }

        // Token MUST NOT have been consumed by any of the rejected CSRF attempts.
        $validRedemption = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'token' => $issued->plaintextToken,
                ]),
        );
        self::assertSame(303, $validRedemption->getStatusCode());
        self::assertSame('/admin/content', $validRedemption->getHeaderLine('Location'));
    }

    public function testChromeOriginNullWithSameOriginFetchMetadataOneTimeLoginSucceeds(): void
    {
        $issued = $this->oneTimeLogin->issue(
            userId: 'usr_admin',
            purpose: OneTimeLoginPurpose::Login,
            ttlSeconds: 900,
            redirectPath: '/admin/content',
        );

        $browserAccept = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8';

        // 1. Browser GET /admin/login/one-time/{token} receives Referrer-Policy: no-referrer and phrame_csrf cookie
        $getResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost:8080/admin/login/one-time/' . $issued->plaintextToken)
                ->withHeader('Accept', $browserAccept),
        );
        self::assertSame(200, $getResponse->getStatusCode());
        self::assertSame('no-referrer', $getResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('no-store', $getResponse->getHeaderLine('Cache-Control'));

        $csrfToken = self::extractCookieValue(
            $getResponse->getHeaderLine('Set-Cookie'),
            CsrfMiddleware::DEFAULT_COOKIE_NAME,
        );
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $csrfToken);

        // 2. Chrome form POST sends Origin: null + Sec-Fetch-Site: same-origin due to Referrer-Policy: no-referrer
        $postResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost:8080/admin/login/one-time')
                ->withHeader('Accept', $browserAccept)
                ->withHeader('Origin', 'null')
                ->withHeader('Sec-Fetch-Site', 'same-origin')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withBody($this->psr17->createStream(http_build_query([
                    '_csrf' => $csrfToken,
                    'token' => $issued->plaintextToken,
                ]))),
        );

        self::assertSame(303, $postResponse->getStatusCode());
        self::assertSame('/admin/content', $postResponse->getHeaderLine('Location'));
        self::assertSame('no-store', $postResponse->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $postResponse->getHeaderLine('Referrer-Policy'));

        $setCookies = $postResponse->getHeader('Set-Cookie');
        self::assertCount(2, $setCookies);
        $sessionToken = self::extractCookieValue($setCookies[0], SessionCookie::DEFAULT_NAME);
        self::assertNotSame('', $sessionToken);

        // 3. Created session cookie authenticates GET /admin
        $dashboard = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost:8080/admin')
                ->withHeader('Accept', $browserAccept)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboard->getStatusCode());
    }

    public function testOneTimeLoginCsrfRejectionNegotiatesHtmlForBrowserAndProblemJsonForApi(): void
    {
        $issued = $this->oneTimeLogin->issue(
            userId: 'usr_admin',
            purpose: OneTimeLoginPurpose::Login,
            ttlSeconds: 900,
        );

        $browserAccept = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

        // Browser CSRF failure (e.g. Origin: null without Sec-Fetch-Site: same-origin, or missing token) -> 403 HTML
        $htmlFailure = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withHeader('Accept', $browserAccept)
                ->withHeader('Origin', 'null')
                ->withParsedBody(['token' => $issued->plaintextToken]),
        );

        self::assertSame(403, $htmlFailure->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $htmlFailure->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $htmlFailure->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $htmlFailure->getHeaderLine('Referrer-Policy'));
        self::assertSame([], $htmlFailure->getHeader('Set-Cookie'));
        $htmlBody = (string) $htmlFailure->getBody();
        self::assertStringContainsString('Your sign-in session or security token expired. Please try again.', $htmlBody);
        self::assertStringContainsString('href="/admin/login"', $htmlBody);
        self::assertStringContainsString('Back to Sign In', $htmlBody);

        // API/JSON CSRF failure -> 403 application/problem+json
        $jsonFailure = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login/one-time')
                ->withHeader('Accept', 'application/json')
                ->withParsedBody(['token' => $issued->plaintextToken]),
        );

        self::assertSame(403, $jsonFailure->getStatusCode());
        self::assertSame('application/problem+json', $jsonFailure->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $jsonFailure->getHeaderLine('Cache-Control'));
        self::assertSame([], $jsonFailure->getHeader('Set-Cookie'));
    }

    public function testInvalidEmptyExpiredAndInactiveUserTokensAreRejectedWithoutSettingCookie(): void
    {
        $csrfToken = str_repeat('a0', 32);

        // Unknown token GET & POST -> 400
        $unknownGet = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/login/one-time/unknown-token-value')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken]),
        );
        self::assertSame(400, $unknownGet->getStatusCode());
        self::assertSame('no-store', $unknownGet->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $unknownGet->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString('/admin/login', (string) $unknownGet->getBody());

        $emptyPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody(['_csrf' => $csrfToken, 'token' => '']),
        );
        self::assertSame(400, $emptyPost->getStatusCode());
        self::assertSame('', $emptyPost->getHeaderLine('Set-Cookie'));

        $unknownPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody(['_csrf' => $csrfToken, 'token' => 'unknown-token-value']),
        );
        self::assertSame(400, $unknownPost->getStatusCode());
        self::assertSame('', $unknownPost->getHeaderLine('Set-Cookie'));

        // Expired token -> 410 on GET and POST
        $expiring = $this->oneTimeLogin->issue(userId: 'usr_admin', ttlSeconds: 300);
        $this->currentTime = $this->currentTime->modify('+301 seconds');

        $expiredGet = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $expiring->plaintextToken)
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken]),
        );
        self::assertSame(410, $expiredGet->getStatusCode());
        self::assertStringContainsString('expired', (string) $expiredGet->getBody());

        $expiredPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody(['_csrf' => $csrfToken, 'token' => $expiring->plaintextToken]),
        );
        self::assertSame(410, $expiredPost->getStatusCode());
        self::assertSame('', $expiredPost->getHeaderLine('Set-Cookie'));

        // Deactivated user -> 400 on GET and POST, no session cookie
        $forDeactivated = $this->oneTimeLogin->issue(userId: 'usr_admin', ttlSeconds: 600);
        $this->users->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.com',
            active: false,
            roleIds: ['role_admin'],
            createdAt: $this->currentTime,
            updatedAt: $this->currentTime,
        ));

        $inactiveGet = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $forDeactivated->plaintextToken)
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken]),
        );
        self::assertSame(400, $inactiveGet->getStatusCode());
        self::assertSame('', $inactiveGet->getHeaderLine('Set-Cookie'));

        $inactivePost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody(['_csrf' => $csrfToken, 'token' => $forDeactivated->plaintextToken]),
        );
        self::assertSame(400, $inactivePost->getStatusCode());
        self::assertSame('', $inactivePost->getHeaderLine('Set-Cookie'));
    }

    private static function extractCookieValue(string $setCookieHeader, string $cookieName): string
    {
        $prefix = $cookieName . '=';
        $parts = explode(';', $setCookieHeader);
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if (str_starts_with($trimmed, $prefix)) {
                return substr($trimmed, strlen($prefix));
            }
        }

        return '';
    }
}
