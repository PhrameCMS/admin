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
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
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
            passwordHash: password_hash('InitialPass123!', PASSWORD_ARGON2ID),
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

        // 1. First GET returns 200 with strict security headers and does not consume token
        $get1 = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $issued->plaintextToken),
        );
        self::assertSame(200, $get1->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $get1->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $get1->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $get1->getHeaderLine('Referrer-Policy'));
        self::assertSame(AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS, $get1->getHeaderLine('X-Frame-Options'));
        self::assertSame('', $get1->getHeaderLine('Set-Cookie'));

        $html = (string) $get1->getBody();
        self::assertStringContainsString('Log in as admin', $html);
        self::assertStringContainsString('action="/admin/login/one-time"', $html);
        self::assertStringContainsString('name="token"', $html);
        self::assertStringContainsString($issued->plaintextToken, $html);
        self::assertStringContainsString('btn btn-primary btn-block', $html);
        self::assertStringContainsString('autofocus', $html);
        self::assertStringContainsString('<time datetime="2026-11-25T12:15:00+00:00">2026-11-25 12:15 UTC</time>', $html);

        // 2. Second GET (simulating email scanner / link prefetcher) still returns 200
        $get2 = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $issued->plaintextToken),
        );
        self::assertSame(200, $get2->getStatusCode());

        // 3. POST consumes token, sets HttpOnly session cookie, redirects 303 to safe redirectPath
        $post = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($this->psr17->createStream(http_build_query(['token' => $issued->plaintextToken]))),
        );

        self::assertSame(303, $post->getStatusCode());
        self::assertSame('/admin/content', $post->getHeaderLine('Location'));
        self::assertSame('no-store', $post->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $post->getHeaderLine('Referrer-Policy'));

        $setCookie = $post->getHeaderLine('Set-Cookie');
        self::assertStringContainsString(SessionCookie::DEFAULT_NAME . '=', $setCookie);
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringContainsString('SameSite=Lax', $setCookie);
        self::assertStringContainsString('Path=/admin', $setCookie);

        $sessionToken = self::extractCookieValue($setCookie, SessionCookie::DEFAULT_NAME);
        self::assertNotSame('', $sessionToken);

        // 4. Resulting session cookie authenticates GET /admin
        $dashboard = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboard->getStatusCode());

        // 5. Replaying POST or GET with already-consumed token returns 410 and sets no cookie
        $replayPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($this->psr17->createStream(http_build_query(['token' => $issued->plaintextToken]))),
        );
        self::assertSame(410, $replayPost->getStatusCode());
        self::assertSame('', $replayPost->getHeaderLine('Set-Cookie'));
        self::assertSame('no-store', $replayPost->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $replayPost->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString('/admin/login', (string) $replayPost->getBody());

        $replayGet = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $issued->plaintextToken),
        );
        self::assertSame(410, $replayGet->getStatusCode());
        self::assertStringContainsString('already been used', (string) $replayGet->getBody());
    }

    public function testDefaultRedirectAndNonAdminRedirectFallbackToDashboard(): void
    {
        // Null redirect defaults to /admin
        $issuedDefault = $this->oneTimeLogin->issue(userId: 'usr_admin', ttlSeconds: 600);
        $postDefault = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withParsedBody(['token' => $issuedDefault->plaintextToken]),
        );
        self::assertSame(303, $postDefault->getStatusCode());
        self::assertSame('/admin', $postDefault->getHeaderLine('Location'));

        // Non-admin relative path falls back safely to /admin
        $issuedOutside = $this->oneTimeLogin->issue(
            userId: 'usr_admin',
            ttlSeconds: 600,
            redirectPath: '/other-area',
        );
        $postOutside = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withParsedBody(['token' => $issuedOutside->plaintextToken]),
        );
        self::assertSame(303, $postOutside->getStatusCode());
        self::assertSame('/admin', $postOutside->getHeaderLine('Location'));
    }

    public function testInvalidEmptyExpiredAndInactiveUserTokensAreRejectedWithoutSettingCookie(): void
    {
        // Unknown token GET & POST -> 400
        $unknownGet = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/unknown-token-value'),
        );
        self::assertSame(400, $unknownGet->getStatusCode());
        self::assertSame('no-store', $unknownGet->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $unknownGet->getHeaderLine('Referrer-Policy'));
        self::assertStringContainsString('/admin/login', (string) $unknownGet->getBody());

        $emptyPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withParsedBody(['token' => '']),
        );
        self::assertSame(400, $emptyPost->getStatusCode());
        self::assertSame('', $emptyPost->getHeaderLine('Set-Cookie'));

        $unknownPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withParsedBody(['token' => 'unknown-token-value']),
        );
        self::assertSame(400, $unknownPost->getStatusCode());
        self::assertSame('', $unknownPost->getHeaderLine('Set-Cookie'));

        // Expired token -> 410 on GET and POST
        $expiring = $this->oneTimeLogin->issue(userId: 'usr_admin', ttlSeconds: 300);
        $this->currentTime = $this->currentTime->modify('+301 seconds');

        $expiredGet = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $expiring->plaintextToken),
        );
        self::assertSame(410, $expiredGet->getStatusCode());
        self::assertStringContainsString('expired', (string) $expiredGet->getBody());

        $expiredPost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withParsedBody(['token' => $expiring->plaintextToken]),
        );
        self::assertSame(410, $expiredPost->getStatusCode());
        self::assertSame('', $expiredPost->getHeaderLine('Set-Cookie'));

        // Deactivated user -> 400 on GET and POST, no cookie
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
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login/one-time/' . $forDeactivated->plaintextToken),
        );
        self::assertSame(400, $inactiveGet->getStatusCode());
        self::assertSame('', $inactiveGet->getHeaderLine('Set-Cookie'));

        $inactivePost = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login/one-time')
                ->withParsedBody(['token' => $forDeactivated->plaintextToken]),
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
