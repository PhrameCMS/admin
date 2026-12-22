<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\AuthController;
use PhrameCms\Admin\Http\DashboardController;
use PhrameCms\Admin\Http\LoginCsrfFailureResponder;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Admin\View\AdminPresenterFilterProvider;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class AdminHttpKernelIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->kernel = new Kernel([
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

        $this->seedUsersAndRoles();
    }

    public function testAdminModuleMetadataAndContainerWiring(): void
    {
        $module = new AdminModule();

        self::assertSame('phrame.admin', $module->name());
        self::assertSame(
            ['phrame.routing', 'phrame.user', 'phrame.entity', 'phrame.config', 'phrame.theme', 'phrame.form'],
            $module->dependencies(),
        );

        $container = $this->kernel->container();
        self::assertInstanceOf(TemplateRendererInterface::class, $container->get(AdminModule::RENDERER_SERVICE));
        self::assertInstanceOf(AdminSecurityHeadersMiddleware::class, $container->get(AdminSecurityHeadersMiddleware::class));
        self::assertInstanceOf(CsrfMiddleware::class, $container->get(AdminModule::LOGIN_CSRF_MIDDLEWARE_SERVICE));
        self::assertInstanceOf(LoginCsrfFailureResponder::class, $container->get(LoginCsrfFailureResponder::class));
        self::assertInstanceOf(DashboardController::class, $container->get(DashboardController::class));
        self::assertInstanceOf(ThemeRegistry::class, $container->get(AdminModule::THEME_REGISTRY_SERVICE));
        self::assertInstanceOf(DefaultAdminTheme::class, $container->get(AdminThemeInterface::class));
    }

    public function testUnauthenticatedDashboardRedirectsToLoginWithSecurityHeaders(): void
    {
        $request = $this->psr17->createServerRequest('GET', 'http://localhost/admin');
        $response = $this->httpKernel->handle($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/login', $response->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($response);
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $response->getHeaderLine('Cache-Control'));
    }

    public function testLoginGetAndInvalidPostDoNotLeakUsernameExistence(): void
    {
        // GET /admin/login
        $getResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );

        self::assertSame(200, $getResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $getResponse->getHeaderLine('Content-Type'));
        self::assertSecurityHeadersPresent($getResponse);
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $getResponse->getHeaderLine('Cache-Control'));

        $loginHtml = (string) $getResponse->getBody();
        $loginCsrfCookies = $getResponse->getHeader('Set-Cookie');
        self::assertCount(1, $loginCsrfCookies);
        self::assertStringContainsString('Path=/admin; HttpOnly; SameSite=Lax', $loginCsrfCookies[0]);
        $loginCsrfToken = self::extractCookieValue($loginCsrfCookies[0], CsrfMiddleware::DEFAULT_COOKIE_NAME);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $loginCsrfToken);

        self::assertStringContainsString('action="/admin/login"', $loginHtml);
        self::assertStringContainsString(sprintf('<input type="hidden" name="_csrf" value="%s">', $loginCsrfToken), $loginHtml);
        self::assertStringContainsString('Sign in to your account.', $loginHtml);
        self::assertStringNotContainsString('administrator account', $loginHtml);
        self::assertStringContainsString('autofocus', $loginHtml);
        self::assertStringContainsString('btn btn-primary btn-block', $loginHtml);
        self::assertStringContainsString('data-password-toggle', $loginHtml);
        self::assertStringContainsString('autocomplete="username"', $loginHtml);
        self::assertStringContainsString('autocomplete="current-password"', $loginHtml);

        // GET /admin/login with stale session cookie clears it while also issuing phrame_csrf
        $staleResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin/login')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => 'invalid-stale-token']),
        );
        self::assertSame(200, $staleResponse->getStatusCode());
        $staleCookies = $staleResponse->getHeader('Set-Cookie');
        self::assertCount(2, $staleCookies);
        self::assertStringContainsString('phrame_session=;', $staleCookies[0]);
        self::assertStringContainsString('Max-Age=0', $staleCookies[0]);
        self::assertStringContainsString('Path=/admin', $staleCookies[0]);
        self::assertStringStartsWith(CsrfMiddleware::DEFAULT_COOKIE_NAME . '=', $staleCookies[1]);

        // POST /admin/login with nonexistent user
        $missingUserResp = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrfToken])
                ->withParsedBody([
                    '_csrf' => $loginCsrfToken,
                    'username' => 'nobody_here',
                    'password' => 'wrong-password',
                ]),
        );

        // POST /admin/login with existing user and wrong password
        $wrongPassResp = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrfToken])
                ->withParsedBody([
                    '_csrf' => $loginCsrfToken,
                    'username' => 'admin',
                    'password' => 'wrong-password',
                ]),
        );

        self::assertSame(401, $missingUserResp->getStatusCode());
        self::assertSame(401, $wrongPassResp->getStatusCode());
        self::assertSecurityHeadersPresent($wrongPassResp);

        $missingBody = (string) $missingUserResp->getBody();
        $wrongPassBody = (string) $wrongPassResp->getBody();

        self::assertStringContainsString('Invalid username or password.', $missingBody);
        self::assertStringContainsString('Invalid username or password.', $wrongPassBody);
        self::assertSame($loginCsrfToken, self::extractHiddenCsrfToken($wrongPassBody));
        self::assertSame('', $wrongPassResp->getHeaderLine('Set-Cookie'));

        // XSS payload in username is strictly escaped on re-render
        $xssResp = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrfToken])
                ->withParsedBody([
                    '_csrf' => $loginCsrfToken,
                    'username' => '<script>alert(1)</script>',
                    'password' => 'bad',
                ]),
        );
        self::assertSame(401, $xssResp->getStatusCode());
        $xssBody = (string) $xssResp->getBody();
        self::assertStringNotContainsString('<script>alert(1)</script>', $xssBody);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $xssBody);
        self::assertSame($loginCsrfToken, self::extractHiddenCsrfToken($xssBody));
    }

    public function testFullLoginDashboardAndLogoutLifecycle(): void
    {
        $this->seedContentAndAuditActivity();

        // 1. Fetch login CSRF token via GET, then login via POST /admin/login (form-urlencoded stream body fallback)
        $loginFormResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'https://example.test/admin/login'),
        );
        self::assertSame(200, $loginFormResponse->getStatusCode());
        $loginCsrfHeader = $loginFormResponse->getHeaderLine('Set-Cookie');
        self::assertStringEndsWith('; Secure', $loginCsrfHeader);
        $loginCsrfToken = self::extractCookieValue($loginCsrfHeader, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        self::assertSame($loginCsrfToken, self::extractHiddenCsrfToken((string) $loginFormResponse->getBody()));

        $loginRequest = $this->psr17
            ->createServerRequest('POST', 'https://example.test/admin/login')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrfToken])
            ->withBody($this->psr17->createStream(http_build_query([
                '_csrf' => $loginCsrfToken,
                'username' => 'admin',
                'password' => 'super-secret-password',
            ])));

        $loginResponse = $this->httpKernel->handle($loginRequest);

        self::assertSame(302, $loginResponse->getStatusCode());
        self::assertSame('/admin', $loginResponse->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($loginResponse);

        $setCookies = $loginResponse->getHeader('Set-Cookie');
        self::assertCount(2, $setCookies);
        self::assertStringContainsString('phrame_session=', $setCookies[0]);
        self::assertStringContainsString('Max-Age=28800', $setCookies[0]);
        self::assertStringContainsString('HttpOnly', $setCookies[0]);
        self::assertStringContainsString('SameSite=Lax', $setCookies[0]);
        self::assertStringContainsString('Path=/admin', $setCookies[0]);
        self::assertStringContainsString('Secure', $setCookies[0]);
        self::assertSame(
            CsrfMiddleware::clearCookieHeader(path: '/admin', secure: true),
            $setCookies[1],
        );

        $sessionToken = self::extractCookieValue($setCookies[0], SessionCookie::DEFAULT_NAME);
        self::assertNotSame('', $sessionToken);

        // 2. GET /admin/login while already authenticated redirects to /admin
        $alreadyLoggedIn = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'https://example.test/admin/login')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(302, $alreadyLoggedIn->getStatusCode());
        self::assertSame('/admin', $alreadyLoggedIn->getHeaderLine('Location'));

        // 3. GET /admin renders HTML 200 with CSP, full sidebar, escaped live OperationBus data
        $dashboardResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'https://example.test/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );

        self::assertSame(200, $dashboardResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $dashboardResponse->getHeaderLine('Content-Type'));
        self::assertSecurityHeadersPresent($dashboardResponse);
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $dashboardResponse->getHeaderLine('Cache-Control'));

        $dashboardHtml = (string) $dashboardResponse->getBody();

        // Topbar shows human-readable username ("admin") with raw user ID in hover title (never raw ID as label)
        self::assertStringContainsString('<span title="user_admin">admin</span>', $dashboardHtml);
        self::assertStringNotContainsString('<span>user_admin</span>', $dashboardHtml);

        // Sidebar items visible to super-admin
        self::assertStringContainsString('href="/admin"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/content"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/schema"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/config"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/users"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/roles"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/agent-tokens"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/audit"', $dashboardHtml);
        self::assertStringContainsString('href="/admin/appearance"', $dashboardHtml);

        // Responsive auto-fit clickable KPI strip, live OperationBus content model & queue, and auto-escaped XSS title
        self::assertStringContainsString('class="kpi-grid" aria-label="Overview metrics"', $dashboardHtml);
        self::assertStringNotContainsString('kpi-grid-4', $dashboardHtml);
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/content/content/article?state=published">', $dashboardHtml);
        self::assertMatchesRegularExpression('/Published Content<\/p>\s*<p class="kpi-value">0<\/p>/', $dashboardHtml);
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/content/content/article?state=draft">', $dashboardHtml);
        self::assertMatchesRegularExpression('/Drafts &amp; In Review<\/p>\s*<p class="kpi-value">2<\/p>/', $dashboardHtml);
        self::assertStringContainsString('1 Draft · 1 In Review', $dashboardHtml);
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/audit?outcome=denied&amp;mutations_only=0">', $dashboardHtml);
        self::assertMatchesRegularExpression('/Denied RBAC Attempts<\/p>\s*<p class="kpi-value">2<\/p>/', $dashboardHtml);
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/audit?actor_type=agent&amp;mutations_only=1">', $dashboardHtml);
        self::assertMatchesRegularExpression('/AI Agent Mutations<\/p>\s*<p class="kpi-value">3<\/p>/', $dashboardHtml);

        // Content Model summary includes item counts and + Create shortcut
        self::assertStringContainsString('1 type · 1 bundle', $dashboardHtml);
        self::assertStringContainsString('Article', $dashboardHtml);
        self::assertStringContainsString('href="/admin/content/content/article/create"', $dashboardHtml);
        self::assertStringContainsString('+ Create', $dashboardHtml);
        self::assertMatchesRegularExpression('/<td><code>content<\/code><\/td>\s*<td>2<\/td>\s*<td>1<\/td>/', $dashboardHtml);

        // Drafts & In-Review queue links titles directly to /edit with human bundle label, humanized state, and <time>
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $dashboardHtml);
        self::assertStringNotContainsString('<script>alert("xss")</script>', $dashboardHtml);
        self::assertStringContainsString('Review Ready Post', $dashboardHtml);
        self::assertMatchesRegularExpression('/href="\/admin\/content\/content\/article\/[^"]+\/edit"/', $dashboardHtml);
        self::assertStringNotContainsString('<td><code>content.article</code></td>', $dashboardHtml);
        self::assertStringContainsString('class="badge badge-in_review">In Review</span>', $dashboardHtml);
        self::assertStringContainsString('class="admin-time"', $dashboardHtml);

        // Live AI Agent activity and denied RBAC attempts (both static and bundle-scoped execution-stage denials)
        self::assertStringContainsString('class="admin-table dashboard-activity-table"', $dashboardHtml);
        self::assertStringContainsString('class="dashboard-target-value"', $dashboardHtml);
        self::assertStringContainsString('agent_writer', $dashboardHtml);
        self::assertStringContainsString('AI Agent', $dashboardHtml);
        self::assertStringContainsString('config.delete', $dashboardHtml);
        self::assertStringContainsString('entity.transition', $dashboardHtml);
        self::assertStringContainsString('entity.content.article.publish', $dashboardHtml);
        self::assertStringContainsString('Missing required permissions', $dashboardHtml);

        $csrfToken = self::extractHiddenCsrfToken($dashboardHtml);
        self::assertNotSame('', $csrfToken);

        // 4. POST /admin/logout without _csrf -> 403
        $missingCsrfLogout = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/logout')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(403, $missingCsrfLogout->getStatusCode());
        self::assertSecurityHeadersPresent($missingCsrfLogout);

        // 5. POST /admin/logout with invalid _csrf -> 403
        $invalidCsrfLogout = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/logout')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken])
                ->withParsedBody(['_csrf' => 'wrong-csrf-token']),
        );
        self::assertSame(403, $invalidCsrfLogout->getStatusCode());

        // 6. POST /admin/logout with valid _csrf -> 302, clears cookie, revokes session
        $logoutResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/logout')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken])
                ->withParsedBody(['_csrf' => $csrfToken]),
        );

        self::assertSame(302, $logoutResponse->getStatusCode());
        self::assertSame('/admin/login', $logoutResponse->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($logoutResponse);

        $clearCookie = $logoutResponse->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('phrame_session=;', $clearCookie);
        self::assertStringContainsString('Max-Age=0', $clearCookie);
        self::assertStringContainsString('Path=/admin', $clearCookie);
        self::assertStringContainsString('HttpOnly', $clearCookie);
        self::assertStringContainsString('SameSite=Lax', $clearCookie);

        // 7. Reusing revoked session cookie on GET /admin redirects back to /admin/login
        $afterLogout = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'https://example.test/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(302, $afterLogout->getStatusCode());
        self::assertSame('/admin/login', $afterLogout->getHeaderLine('Location'));
        self::assertStringContainsString('Path=/admin', $afterLogout->getHeaderLine('Set-Cookie'));
    }

    public function testHttpLoginOmitsSecureCookieFlag(): void
    {
        $csrfToken = $this->issueLoginCsrfToken('http://localhost/admin/login');
        $response = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
        );

        self::assertSame(302, $response->getStatusCode());
        $setCookies = $response->getHeader('Set-Cookie');
        self::assertCount(2, $setCookies);
        self::assertStringContainsString('HttpOnly; SameSite=Lax; Path=/admin', $setCookies[0]);
        self::assertStringNotContainsString('; Secure', $setCookies[0]);
        self::assertSame(
            CsrfMiddleware::clearCookieHeader(path: '/admin', secure: false),
            $setCookies[1],
        );
    }

    public function testLoginCsrfProtectionAndSecurityRegressions(): void
    {
        $csrfToken = $this->issueLoginCsrfToken('https://example.test/admin/login');

        $rejectedCases = [
            'missing cookie and field' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withParsedBody([
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
            'missing cookie with field' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
            'missing field with cookie' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
            'mismatched _csrf field' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => str_repeat('b1', 32),
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
            'cross-site Sec-Fetch-Site' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withHeader('Sec-Fetch-Site', 'cross-site')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
            'mismatched Origin' => $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withHeader('Origin', 'https://evil.example')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
        ];

        foreach ($rejectedCases as $label => $request) {
            $response = $this->httpKernel->handle($request);
            self::assertSame(403, $response->getStatusCode(), "Expected 403 for login CSRF case: {$label}");
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame([], $response->getHeader('Set-Cookie'));
        }

        // Browser CSRF failure (Accept: text/html) on POST /admin/login renders 403 HTML error page
        $browserFailure = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withHeader('Accept', 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => str_repeat('b1', 32),
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
        );
        self::assertSame(403, $browserFailure->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $browserFailure->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $browserFailure->getHeaderLine('Cache-Control'));
        self::assertSame('no-referrer', $browserFailure->getHeaderLine('Referrer-Policy'));
        self::assertSame([], $browserFailure->getHeader('Set-Cookie'));
        $browserBody = (string) $browserFailure->getBody();
        self::assertStringContainsString('403 — Forbidden', $browserBody);
        self::assertStringContainsString('Your sign-in session or security token expired. Please try again.', $browserBody);
        self::assertStringContainsString('href="/admin/login"', $browserBody);
        self::assertStringContainsString('Back to Sign In', $browserBody);

        // Explicit JSON Accept header preserves 403 application/problem+json
        $jsonFailure = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withHeader('Accept', 'application/json')
                ->withParsedBody([
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
        );
        self::assertSame(403, $jsonFailure->getStatusCode());
        self::assertSame('application/problem+json', $jsonFailure->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $jsonFailure->getHeaderLine('Cache-Control'));

        // Failed password login with valid CSRF re-populates csrf_token so immediate retry succeeds.
        $failedLogin = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'username' => 'admin',
                    'password' => 'wrong-password',
                ]),
        );
        self::assertSame(401, $failedLogin->getStatusCode());
        $retryCsrfToken = self::extractHiddenCsrfToken((string) $failedLogin->getBody());
        self::assertSame($csrfToken, $retryCsrfToken);

        $retryLogin = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'https://example.test/admin/login')
                ->withHeader(CsrfMiddleware::CSRF_HEADER, $retryCsrfToken)
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
        );
        self::assertSame(302, $retryLogin->getStatusCode());
        self::assertSame('/admin', $retryLogin->getHeaderLine('Location'));
        $retryCookies = $retryLogin->getHeader('Set-Cookie');
        self::assertCount(2, $retryCookies);
        self::assertStringStartsWith(SessionCookie::DEFAULT_NAME . '=', $retryCookies[0]);
        self::assertSame(CsrfMiddleware::clearCookieHeader(path: '/admin', secure: true), $retryCookies[1]);

        // Static assets do NOT attach CsrfMiddleware (no phrame_csrf Set-Cookie).
        $assetResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'https://example.test/admin/assets/admin.css'),
        );
        self::assertSame(200, $assetResponse->getStatusCode());
        self::assertSame([], $assetResponse->getHeader('Set-Cookie'));

        // Explicit secureCookie: true on AdminModule propagates to CsrfMiddleware on http:// requests.
        $secureKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(secureCookie: true),
        ]);
        $secureKernel->boot();
        $secureHttpKernel = $secureKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $secureHttpKernel);

        $secureGet = $secureHttpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $secureGet->getStatusCode());
        self::assertStringEndsWith('; Secure', $secureGet->getHeaderLine('Set-Cookie'));

        // Direct AuthController::loginForm() without middleware attribute renders empty csrf_token safely.
        $authController = $this->kernel->container()->get(AuthController::class);
        self::assertInstanceOf(AuthController::class, $authController);
        $directResponse = $authController->loginForm(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $directResponse->getStatusCode());
        self::assertStringContainsString('<input type="hidden" name="_csrf" value="">', (string) $directResponse->getBody());
    }

    public function testDashboardGracefullyDegradesWidgetsAndFiltersSidebarForLimitedRole(): void
    {
        $this->seedContentAndAuditActivity();

        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        // User with ONLY schema.read (no entity.content.article.read, no audit.read, no user.read, etc.)
        $schemaOnlySession = $authenticator->loginWithPassword('schema_viewer', 'viewer-password');

        $response = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $schemaOnlySession->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Sidebar includes Dashboard, Content, Schema Builder, and omits Audit Log / Users / Roles / Config / Agent Tokens
        self::assertStringContainsString('href="/admin"', $html);
        self::assertStringContainsString('href="/admin/content"', $html);
        self::assertStringContainsString('href="/admin/schema"', $html);
        self::assertStringNotContainsString('href="/admin/audit"', $html);
        self::assertStringNotContainsString('href="/admin/users"', $html);
        self::assertStringNotContainsString('href="/admin/roles"', $html);
        self::assertStringNotContainsString('href="/admin/agent-tokens"', $html);
        self::assertStringNotContainsString('href="/admin/config"', $html);
        self::assertStringNotContainsString('href="/admin/appearance"', $html);

        // Schema widget works; Queue and Audit widgets gracefully degrade
        self::assertStringContainsString('Article', $html);
        self::assertStringContainsString('Editorial queue is unavailable', $html);
        self::assertStringContainsString('Audit activity is unavailable', $html);

        // User with ZERO permissions at all still renders 200 with all widgets degraded
        $noPermSession = $authenticator->loginWithPassword('basic_user', 'basic-password');
        $basicResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $noPermSession->plaintextToken]),
        );

        self::assertSame(200, $basicResponse->getStatusCode());
        $basicHtml = (string) $basicResponse->getBody();
        self::assertStringContainsString('Content model summary is unavailable', $basicHtml);
        self::assertStringContainsString('Editorial queue is unavailable', $basicHtml);
        self::assertStringContainsString('Audit activity is unavailable', $basicHtml);
        self::assertStringNotContainsString('href="/admin/content"', $basicHtml);
    }

    public function testStaticAssetsServeAllowedFilesAndBlockTraversal(): void
    {
        // admin.css
        $cssResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.css'),
        );

        self::assertSame(200, $cssResponse->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $cssResponse->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $cssResponse->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($cssResponse);

        $css = (string) $cssResponse->getBody();
        self::assertStringContainsString(':root', $css);
        self::assertStringContainsString('--admin-primary', $css);
        self::assertStringContainsString('--admin-rail-width: 64px;', $css);
        self::assertStringContainsString('position: sticky;', $css);
        self::assertStringContainsString('z-index: 30;', $css);
        self::assertStringContainsString('@media (max-width: 960px)', $css);
        self::assertStringContainsString('.admin-shell.is-rail-collapsed', $css);
        self::assertStringContainsString('.admin-shell.is-drawer-open .admin-sidebar', $css);
        self::assertStringContainsString('.admin-sidebar:target', $css);
        self::assertStringContainsString('.admin-account-menu', $css);
        self::assertStringContainsString('.admin-confirm-dialog', $css);
        self::assertStringContainsString('.btn-secondary.markdown-mode-btn.is-active', $css);
        self::assertStringContainsString('.btn-secondary.markdown-mode-btn.is-active:hover', $css);
        self::assertStringContainsString('.btn-secondary.markdown-mode-btn.is-active:focus-visible', $css);
        self::assertStringContainsString('gap: 0.3rem;', $css);
        self::assertStringContainsString('.card-intro', $css);
        self::assertStringContainsString('.btn-danger-outline', $css);
        self::assertStringContainsString('.filter-actions', $css);
        self::assertStringContainsString('.filter-inline-form .form-input', $css);
        self::assertStringNotContainsString('https://', $css);
        self::assertStringNotContainsString('http://', $css);
        self::assertStringNotContainsString('@import', $css);

        // admin.js
        $jsResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.js'),
        );

        self::assertSame(200, $jsResponse->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $jsResponse->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $jsResponse->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($jsResponse);

        $js = (string) $jsResponse->getBody();
        self::assertStringContainsString('data-copy-target', $js);
        self::assertStringContainsString('phrame:repeater-row-added', $js);
        self::assertStringContainsString('data-confirm', $js);
        self::assertStringContainsString('phrame_admin_rail_collapsed', $js);
        self::assertStringContainsString('data-sidebar-rail-toggle', $js);
        self::assertStringContainsString('data-sidebar-drawer-toggle', $js);
        self::assertStringContainsString('data-confirm-dialog', $js);
        self::assertStringContainsString('showModal', $js);
        self::assertStringContainsString('data-account-menu', $js);
        self::assertStringContainsString('data-password-toggle', $js);
        self::assertStringNotContainsString('eval(', $js);

        // Bundled phramecms/form progressive-enhancement asset served at /admin/assets/ext/form/form.js
        $formJsResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/ext/form/form.js'),
        );
        self::assertSame(200, $formJsResponse->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $formJsResponse->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $formJsResponse->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($formJsResponse);
        $formJs = (string) $formJsResponse->getBody();
        self::assertStringContainsString('data-repeater-add', $formJs);
        self::assertStringContainsString('data-slug-target', $formJs);
        self::assertStringContainsString('data-color-field', $formJs);
        self::assertStringNotContainsString('eval(', $formJs);

        // logo.svg
        $logoResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/logo.svg'),
        );
        self::assertSame(200, $logoResponse->getStatusCode());
        self::assertSame('image/svg+xml', $logoResponse->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $logoResponse->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($logoResponse, StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY);
        self::assertStringContainsString('phrame-admin-stem', (string) $logoResponse->getBody());

        // favicon.svg
        $faviconResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/favicon.svg'),
        );
        self::assertSame(200, $faviconResponse->getStatusCode());
        self::assertSame('image/svg+xml', $faviconResponse->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $faviconResponse->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($faviconResponse, StaticAssetResponder::SVG_CONTENT_SECURITY_POLICY);
        self::assertStringContainsString('phrame-badge-bg', (string) $faviconResponse->getBody());

        // Raw path traversal -> 404
        $traversalRaw = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/../composer.json'),
        );
        self::assertSame(404, $traversalRaw->getStatusCode());

        // URL-encoded path traversal (decoded by Router into ../composer.json) -> 404
        $traversalEncoded = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/%2e%2e%2fcomposer.json'),
        );
        self::assertSame(404, $traversalEncoded->getStatusCode());
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $traversalEncoded->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($traversalEncoded);

        // Unknown file -> 404
        $unknown = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/secret.env'),
        );
        self::assertSame(404, $unknown->getStatusCode());
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $unknown->getHeaderLine('Cache-Control'));
    }

    public function testAssetControllerHandlesMissingDirectoryGracefully(): void
    {
        $controller = new AssetController(
            responseFactory: $this->psr17,
            streamFactory: $this->psr17,
            assetsDirectory: '/nonexistent/phrame/assets',
        );

        $request = $this->psr17
            ->createServerRequest('GET', 'http://localhost/admin/assets/admin.css')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['file' => 'admin.css']);

        $response = $controller->serve($request);
        self::assertSame(404, $response->getStatusCode());
    }

    public function testAdminResponderRendersErrorPage(): void
    {
        $responder = $this->kernel->container()->get(AdminResponder::class);
        self::assertInstanceOf(AdminResponder::class, $responder);

        $unauthRequest = $this->psr17->createServerRequest('GET', 'http://localhost/admin/unknown');
        $unauthError = $responder->error($unauthRequest, 404, 'Not Found', 'Page does not exist.');

        self::assertSame(404, $unauthError->getStatusCode());
        self::assertStringContainsString('404 — Not Found', (string) $unauthError->getBody());
        self::assertStringContainsString('/admin/login', (string) $unauthError->getBody());

        $authRequest = $unauthRequest->withAttribute(
            'phrame.actor',
            new AuthenticatedActor(id: 'user_admin', type: ActorType::Human),
        );
        $authError = $responder->error($authRequest, 403, 'Forbidden', 'Insufficient permissions.');

        self::assertSame(403, $authError->getStatusCode());
        self::assertStringContainsString('/admin', (string) $authError->getBody());
        self::assertStringContainsString('Back to Dashboard', (string) $authError->getBody());
    }

    public function testDashboardControllerRequiresAuthenticatedActorAttribute(): void
    {
        $controller = $this->kernel->container()->get(DashboardController::class);
        self::assertInstanceOf(DashboardController::class, $controller);

        $this->expectException(\PhrameCms\User\Exception\UserException::class);
        $this->expectExceptionMessage('Authenticated actor is required');

        $controller->index($this->psr17->createServerRequest('GET', 'http://localhost/admin'));
    }

    public function testNonAdminRoutesDoNotReceiveAdminSecurityHeaders(): void
    {
        $customKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new class implements \PhrameCms\Core\Contract\ModuleInterface {
                public function name(): string
                {
                    return 'test.public';
                }

                public function dependencies(): array
                {
                    return [RoutingModule::NAME];
                }

                public function register(\PhrameCms\Core\Contract\ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'test.public.routes',
                        static fn(\Psr\Container\ContainerInterface $container): RouteProviderInterface => new class ($container) implements RouteProviderInterface {
                            public function __construct(private readonly \Psr\Container\ContainerInterface $container) {}

                            public function registerRoutes(RouteCollection $routes): void
                            {
                                $routes->add(new Route(
                                    name: 'test.health',
                                    methods: ['GET'],
                                    path: '/health',
                                    handler: function (ServerRequestInterface $request): ResponseInterface {
                                        $rf = $this->container->get(ResponseFactoryInterface::class);
                                        $sf = $this->container->get(StreamFactoryInterface::class);
                                        assert($rf instanceof ResponseFactoryInterface);
                                        assert($sf instanceof StreamFactoryInterface);

                                        return $rf->createResponse(200)->withBody($sf->createStream('ok'));
                                    },
                                    meta: ['public' => true],
                                ));
                            }
                        },
                        [RouteProviderInterface::SERVICE_TAG],
                    );
                }

                public function boot(\Psr\Container\ContainerInterface $container): void {}
            },
        ]);
        $customKernel->boot();

        $httpKernel = $customKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $response = $httpKernel->handle($this->psr17->createServerRequest('GET', 'http://localhost/health'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    public function testTopbarAndDashboardResolveDisplayLabelsForUsersAndAgentTokens(): void
    {
        $now = new DateTimeImmutable('2026-11-25T10:00:00Z', new DateTimeZone('UTC'));
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        $tokens = $this->kernel->container()->get(AgentTokenRepositoryInterface::class);
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        $bus = $this->kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokens);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(OperationBus::class, $bus);

        $users->save(new User(
            id: 'usr_super_alice',
            username: 'alice_admin',
            email: 'alice@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('alice-secret'),
        ));

        $tokens->save(new AgentToken(
            id: 'tok_editorial_bot',
            name: 'dev-agent',
            tokenPrefix: 'phm_agent_abcd',
            scopes: ['schema.read'],
            onBehalfOf: 'usr_super_alice',
            expiresAt: null,
            revokedAt: null,
            lastUsedAt: null,
            createdAt: $now,
            tokenHash: hash('sha256', 'phm_agent_dummy_secret_for_dashboard_test'),
        ));

        $agentActor = new AuthenticatedActor(
            id: 'tok_editorial_bot',
            type: ActorType::Agent,
            scopes: ['schema.read'],
            onBehalfOf: 'usr_super_alice',
            displayName: 'dev-agent',
        );

        // Allowed agent op + denied RBAC op recorded in audit log
        $bus->execute(new OperationRequest('entity.schema', [], new ExecutionContext($agentActor, correlationId: 'dash-ok')));
        try {
            $bus->execute(new OperationRequest('config.delete', ['name' => 'site.settings'], new ExecutionContext($agentActor, correlationId: 'dash-denied')));
        } catch (AuthorizationException) {
            // Expected
        }

        $session = $authenticator->loginWithPassword('alice_admin', 'alice-secret');
        $response = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Topbar renders username with raw usr_ ID in hover title
        self::assertStringContainsString('<span title="usr_super_alice">alice_admin</span>', $html);
        self::assertStringNotContainsString('<span>usr_super_alice</span>', $html);

        // Dashboard AI Agent Activity & Denied RBAC tables render token display name with raw tok_ ID in hover title
        self::assertStringContainsString('<span title="tok_editorial_bot">dev-agent</span>', $html);
        self::assertStringNotContainsString('<code>tok_editorial_bot</code>', $html);
    }

    public function testCustomAdminThemeAndProjectOverridesIntegrateWithHttpKernel(): void
    {
        $tempRoot = sys_get_temp_dir() . '/phrame_admin_theme_it_' . bin2hex(random_bytes(8));
        $themeTemplatesDir = $tempRoot . '/theme-templates';
        $themeAssetsDir = $tempRoot . '/theme-assets';
        $projectTemplatesDir = $tempRoot . '/project-templates';
        $projectAssetsDir = $tempRoot . '/project-assets';

        mkdir($themeTemplatesDir, 0o777, true);
        mkdir($themeAssetsDir, 0o777, true);
        mkdir($projectTemplatesDir, 0o777, true);
        mkdir($projectAssetsDir, 0o777, true);

        try {
            file_put_contents(
                $themeTemplatesDir . '/layout.html.twig',
                <<<'TWIG'
                {% extends '@admin_base/layout.html.twig' %}

                {% block brand %}
                    <a class="admin-brand-link" href="/admin">{{ theme.brand_name }} — {{ theme.variables.tagline }}</a>
                {% endblock %}
                TWIG,
            );
            file_put_contents(
                $projectTemplatesDir . '/error.html.twig',
                <<<'TWIG'
                {% extends '@admin_base/error.html.twig' %}

                {% block head_extra %}
                    <link rel="stylesheet" href="/admin/assets/custom.css">
                {% endblock %}
                TWIG,
            );
            file_put_contents($themeAssetsDir . '/acme.css', ':root { --admin-primary: #4f46e5; }');
            file_put_contents($themeAssetsDir . '/acme.js', '/* acme theme js */');
            file_put_contents($projectAssetsDir . '/custom.css', '/* project override custom css */');
            file_put_contents($projectAssetsDir . '/secret.env', 'APP_ENV=testing');

            $customTheme = new class ($themeTemplatesDir, $themeAssetsDir) implements AdminThemeInterface {
                public function __construct(
                    private readonly string $templatesDir,
                    private readonly string $assetsDir,
                ) {}

                public function id(): string
                {
                    return 'acme_studio';
                }

                public function label(): string
                {
                    return 'Acme Studio';
                }

                public function templatePaths(): array
                {
                    return [$this->templatesDir];
                }

                public function assets(): array
                {
                    return [
                        'acme.css' => [
                            'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'acme.css',
                            'contentType' => 'text/css; charset=utf-8',
                        ],
                        'acme.js' => [
                            'path' => $this->assetsDir . DIRECTORY_SEPARATOR . 'acme.js',
                            'contentType' => 'application/javascript; charset=utf-8',
                        ],
                    ];
                }

                public function stylesheets(): array
                {
                    return ['/admin/assets/admin.css', '/admin/assets/acme.css'];
                }

                public function scripts(): array
                {
                    return ['/admin/assets/admin.js', '/admin/assets/acme.js'];
                }

                public function variables(): array
                {
                    return ['tagline' => 'Editorial Studio'];
                }
            };

            $themeModule = new class ($customTheme) implements \PhrameCms\Core\Contract\ModuleInterface {
                public function __construct(private readonly AdminThemeInterface $theme) {}

                public function name(): string
                {
                    return 'test.acme_theme';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(\PhrameCms\Core\Contract\ContainerBuilderInterface $builder): void
                {
                    $theme = $this->theme;
                    $builder->singleton(
                        'test.acme_theme.theme',
                        static fn(): AdminThemeInterface => $theme,
                        [AdminThemeInterface::SERVICE_TAG],
                    );
                }

                public function boot(\Psr\Container\ContainerInterface $container): void {}
            };

            $themedKernel = new Kernel([
                new DatabaseModule('memory'),
                new ConfigModule(),
                new RoutingModule(),
                new UserModule(),
                new EntityModule(),
                new ThemeModule(),
                new FormModule(),
                new AdminModule(
                    templateOverridePaths: [$projectTemplatesDir],
                    assetsOverrideDir: $projectAssetsDir,
                    activeTheme: 'acme_studio',
                    brandName: 'Acme Portal',
                ),
                $themeModule,
            ]);
            $themedKernel->boot();

            $container = $themedKernel->container();
            $registry = $container->get(AdminModule::THEME_REGISTRY_SERVICE);
            self::assertInstanceOf(ThemeRegistry::class, $registry);
            self::assertTrue($registry->has('default'));
            self::assertTrue($registry->has('acme_studio'));

            $activeTheme = $container->get(AdminThemeInterface::class);
            self::assertSame($customTheme, $activeTheme);

            $themedHttp = $container->get(HttpKernel::class);
            self::assertInstanceOf(HttpKernel::class, $themedHttp);

            // Seed an admin user for authenticated dashboard verification
            $roles = $container->get(RoleRepositoryInterface::class);
            $users = $container->get(UserRepositoryInterface::class);
            $authenticator = $container->get(SessionAuthenticatorInterface::class);
            self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
            self::assertInstanceOf(UserRepositoryInterface::class, $users);
            self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

            $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
            $now = new DateTimeImmutable('2026-11-25T09:00:00Z', new DateTimeZone('UTC'));
            $users->save(new User(
                id: 'user_admin',
                username: 'admin',
                email: 'admin@example.test',
                active: true,
                roleIds: ['role_admin'],
                createdAt: $now,
                updatedAt: $now,
                passwordHash: TestPasswordHasher::hash('secret'),
            ));
            $session = $authenticator->loginWithPassword('admin', 'secret');

            // 1. Login page inherits active theme stylesheets, scripts, and brand name
            $loginResp = $themedHttp->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/login'));
            self::assertSame(200, $loginResp->getStatusCode());
            self::assertSecurityHeadersPresent($loginResp);
            $loginHtml = (string) $loginResp->getBody();
            self::assertStringContainsString('<title>Sign in — Acme Portal Admin</title>', $loginHtml);
            self::assertStringContainsString('Acme Portal Admin', $loginHtml);
            self::assertStringContainsString('href="/admin/assets/acme.css"', $loginHtml);
            self::assertStringContainsString('src="/admin/assets/acme.js" defer', $loginHtml);

            // 2. Authenticated dashboard renders overridden layout brand block + theme stylesheet + built-in dashboard body
            $dashResp = $themedHttp->handle(
                $this->psr17
                    ->createServerRequest('GET', 'http://localhost/admin')
                    ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
            );
            self::assertSame(200, $dashResp->getStatusCode());
            self::assertSecurityHeadersPresent($dashResp);
            $dashHtml = (string) $dashResp->getBody();
            self::assertStringContainsString('<title>Dashboard — Acme Portal Admin</title>', $dashHtml);
            self::assertStringContainsString('Acme Portal — Editorial Studio', $dashHtml);
            self::assertStringContainsString('href="/admin/assets/acme.css"', $dashHtml);
            self::assertStringContainsString('src="/admin/assets/acme.js" defer', $dashHtml);
            self::assertStringContainsString('Published Content', $dashHtml);

            // 3. Error page inherits active theme styling + project override head_extra
            $responder = $container->get(AdminResponder::class);
            self::assertInstanceOf(AdminResponder::class, $responder);
            $errResp = $responder->error(
                $this->psr17->createServerRequest('GET', 'http://localhost/admin/missing'),
                404,
                'Not Found',
                'Missing resource.',
            );
            $errHtml = (string) $errResp->getBody();
            self::assertStringContainsString('<title>Not Found — Acme Portal Admin</title>', $errHtml);
            self::assertStringContainsString('href="/admin/assets/acme.css"', $errHtml);
            self::assertStringContainsString('href="/admin/assets/custom.css"', $errHtml);

            // 4. Custom theme and project override assets served cleanly; traversal & disallowed files blocked
            $acmeCssResp = $themedHttp->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/acme.css'));
            self::assertSame(200, $acmeCssResp->getStatusCode());
            self::assertSame('text/css; charset=utf-8', $acmeCssResp->getHeaderLine('Content-Type'));
            self::assertSame(':root { --admin-primary: #4f46e5; }', (string) $acmeCssResp->getBody());

            $customCssResp = $themedHttp->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/custom.css'));
            self::assertSame(200, $customCssResp->getStatusCode());
            self::assertSame('text/css; charset=utf-8', $customCssResp->getHeaderLine('Content-Type'));
            self::assertSame('/* project override custom css */', (string) $customCssResp->getBody());

            $blockedEnv = $themedHttp->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/secret.env'));
            self::assertSame(404, $blockedEnv->getStatusCode());

            $blockedTraversal = $themedHttp->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/%2e%2e%2fcomposer.json'));
            self::assertSame(404, $blockedTraversal->getStatusCode());
        } finally {
            self::removeDirectory($tempRoot);
        }
    }

    public function testUnknownActiveThemeFallsBackToDefaultThemeAndRejectsInvalidTaggedTheme(): void
    {
        $fallbackKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(activeTheme: 'does_not_exist', brandName: '   '),
        ]);
        $fallbackKernel->boot();

        $active = $fallbackKernel->container()->get(AdminThemeInterface::class);
        self::assertInstanceOf(DefaultAdminTheme::class, $active);

        $fallbackHttp = $fallbackKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $fallbackHttp);
        $fallbackLogin = $fallbackHttp->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/login'));
        self::assertSame(200, $fallbackLogin->getStatusCode());
        self::assertStringContainsString('<title>Sign in — PhrameCMS Admin</title>', (string) $fallbackLogin->getBody());

        $brokenKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            new class implements \PhrameCms\Core\Contract\ModuleInterface {
                public function name(): string
                {
                    return 'test.broken_theme';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(\PhrameCms\Core\Contract\ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'test.broken_theme.invalid',
                        static fn(): \stdClass => new \stdClass(),
                        [AdminThemeInterface::SERVICE_TAG],
                    );
                }

                public function boot(\Psr\Container\ContainerInterface $container): void {}
            },
        ]);
        $brokenKernel->boot();

        try {
            $brokenKernel->container()->get(AdminModule::THEME_REGISTRY_SERVICE);
            self::fail('Expected container exception wrapping AdminException for invalid tagged theme.');
        } catch (\PhrameCms\Core\Exception\ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertStringContainsString('Service tagged "phrame.admin_theme" must implement', $exception->getMessage());
        }
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                unlink($path);
            } else {
                self::removeDirectory($path);
            }
        }

        rmdir($dir);
    }

    private function seedUsersAndRoles(): void
    {
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);

        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_schema_viewer', name: 'schema_viewer', label: 'Schema Viewer', permissions: ['schema.read']));
        $roles->save(new Role(id: 'role_basic', name: 'basic', label: 'Basic', permissions: []));

        $now = new DateTimeImmutable('2026-11-24T12:00:00Z', new DateTimeZone('UTC'));

        $users->save(new User(
            id: 'user_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('super-secret-password'),
        ));

        $users->save(new User(
            id: 'user_schema_viewer',
            username: 'schema_viewer',
            email: 'viewer@example.test',
            active: true,
            roleIds: ['role_schema_viewer'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('viewer-password'),
        ));

        $users->save(new User(
            id: 'user_basic',
            username: 'basic_user',
            email: 'basic@example.test',
            active: true,
            roleIds: ['role_basic'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('basic-password'),
        ));
    }

    private function seedContentAndAuditActivity(): void
    {
        $bus = $this->kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(AuditLoggerInterface::class, $this->kernel->container()->get(AuditLoggerInterface::class));

        $adminActor = new AuthenticatedActor(
            id: 'user_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );
        $adminCtx = new ExecutionContext(actor: $adminActor, correlationId: 'seed-1');

        $bus->execute(new OperationRequest('entity_type.create', [
            'id' => 'content',
            'label' => 'Content',
        ], $adminCtx));

        $bus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'article',
            'label' => 'Article',
        ], $adminCtx));

        $bus->execute(new OperationRequest('field_storage.create', [
            'entity_type' => 'content',
            'name' => 'title',
            'type' => 'string',
            'cardinality' => 1,
        ], $adminCtx));

        $bus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'field_name' => 'title',
            'label' => 'Title',
            'required' => true,
        ], $adminCtx));

        // AI Agent creates a draft article (with XSS payload to verify auto-escaping)
        $agentActor = new AuthenticatedActor(
            id: 'agent_writer',
            type: ActorType::Agent,
            scopes: ['entity.content.article.create', 'entity.content.article.read'],
            onBehalfOf: 'user_admin',
        );
        $agentCtx = new ExecutionContext(actor: $agentActor, correlationId: 'agent-1');

        $agentDraft = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'draft',
            'fields' => [
                'title' => '<script>alert("xss")</script>',
            ],
        ], $agentCtx));

        $agentDraftData = $agentDraft->data['entity'] ?? null;
        self::assertIsArray($agentDraftData);
        $agentDraftId = $agentDraftData['id'] ?? null;
        self::assertIsString($agentDraftId);

        // Agent attempts bundle-scoped publish transition without entity.content.article.publish
        // -> recorded in audit log with stage=execution and exception=AuthorizationException
        try {
            $bus->execute(new OperationRequest('entity.transition', [
                'id' => $agentDraftId,
                'state' => 'published',
            ], $agentCtx));
            self::fail('Expected AuthorizationException for forbidden bundle-scoped entity.transition.');
        } catch (AuthorizationException) {
            // Expected — recorded by OperationBus
        }

        // Human creates an in_review article
        $created = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'draft',
            'fields' => [
                'title' => 'Review Ready Post',
            ],
        ], $adminCtx));

        $entityData = $created->data['entity'] ?? null;
        self::assertIsArray($entityData);
        $entityId = $entityData['id'] ?? null;
        self::assertIsString($entityId);

        $bus->execute(new OperationRequest('entity.transition', [
            'id' => $entityId,
            'state' => 'in_review',
        ], $adminCtx));

        // Agent attempts a forbidden operation -> recorded in immutable audit log as denied RBAC attempt
        try {
            $bus->execute(new OperationRequest('config.delete', [
                'name' => 'site.settings',
            ], $agentCtx));
            self::fail('Expected AuthorizationException for forbidden agent operation.');
        } catch (AuthorizationException) {
            // Expected — recorded by OperationBus
        }
    }

    public function testDashboardKpisItemCountsDenoisedAgentMutationsAndDeniedReadProbes(): void
    {
        $this->seedContentAndAuditActivity();

        $bus = $this->kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $adminActor = new AuthenticatedActor(
            id: 'user_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );
        $adminCtx = new ExecutionContext(actor: $adminActor, correlationId: 'seed-dashboard-12');

        // Add a second bundle ("page") with 0 items and publish 1 article so published_count = 1
        $bus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'content',
            'id' => 'page',
            'label' => 'Page',
        ], $adminCtx));

        $publishedCreated = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'draft',
            'fields' => ['title' => 'Published Launch Post'],
        ], $adminCtx));
        $publishedEntity = $publishedCreated->data['entity'] ?? null;
        self::assertIsArray($publishedEntity);
        $publishedId = $publishedEntity['id'] ?? null;
        self::assertIsString($publishedId);

        $bus->execute(new OperationRequest('entity.transition', [
            'id' => $publishedId,
            'state' => 'published',
        ], $adminCtx));

        // Agent performs a read-only operation (entity.schema) which must NOT count as an AI Agent Mutation
        $agentActor = new AuthenticatedActor(
            id: 'agent_writer',
            type: ActorType::Agent,
            scopes: ['schema.read', 'entity.content.article.read'],
            onBehalfOf: 'user_admin',
        );
        $bus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: [],
            context: new ExecutionContext(actor: $agentActor, correlationId: 'agent-read-noise'),
        ));

        // Flood audit log with 35 read-only operations to simulate browsing multiple admin screens
        for ($i = 0; $i < 35; ++$i) {
            $bus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => 'admin.settings'],
                context: new ExecutionContext(actor: $adminActor, correlationId: 'admin-browse-' . $i),
            ));
        }

        // Limited user attempts a denied READ probe (entity.schema) -> must remain visible in Denied RBAC Attempts
        $basicActor = new AuthenticatedActor(
            id: 'user_basic',
            type: ActorType::Human,
            roleIds: ['role_basic'],
        );
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: new ExecutionContext(actor: $basicActor, correlationId: 'basic-denied-read-probe'),
            ));
            self::fail('Expected AuthorizationException for basic_user entity.schema probe.');
        } catch (AuthorizationException) {
            // Expected — recorded by OperationBus
        }

        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);
        $session = $authenticator->loginWithPassword('admin', 'super-secret-password');

        $response = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Multi-bundle KPI strip links cleanly to /admin/content and reports accurate published & queue counts
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/content">', $html);
        self::assertMatchesRegularExpression('/Published Content<\/p>\s*<p class="kpi-value">1<\/p>/', $html);
        self::assertMatchesRegularExpression('/Drafts &amp; In Review<\/p>\s*<p class="kpi-value">2<\/p>/', $html);

        // Per-bundle item counts (Article: 3 items, Page: 0 items) and + Create buttons
        self::assertStringContainsString('href="/admin/content/content/article/create"', $html);
        self::assertStringContainsString('href="/admin/content/content/page/create"', $html);
        self::assertMatchesRegularExpression('/Article<\/strong>[\s\S]*?<td><code>content<\/code><\/td>\s*<td>3<\/td>/', $html);
        self::assertMatchesRegularExpression('/Page<\/strong>[\s\S]*?<td><code>content<\/code><\/td>\s*<td>0<\/td>/', $html);

        // Real AI Agent mutations (3 from seed) remain visible despite 35+ read ops; agent entity.schema read is excluded
        self::assertMatchesRegularExpression('/AI Agent Mutations<\/p>\s*<p class="kpi-value">3<\/p>/', $html);
        if (preg_match('/<h3 class="card-title">AI Agent Activity<\/h3>[\s\S]*?<h3 class="card-title">Denied RBAC Attempts/', $html, $agentSection) !== 1) {
            self::fail('Expected AI Agent Activity section before Denied RBAC Attempts.');
        }
        self::assertStringContainsString('entity.create', $agentSection[0]);
        self::assertStringNotContainsString('entity.schema', $agentSection[0]);
        self::assertStringNotContainsString('config.get', $agentSection[0]);

        // Denied RBAC Attempts STILL includes the denied read probe (entity.schema by basic_user -> count = 3)
        self::assertMatchesRegularExpression('/Denied RBAC Attempts<\/p>\s*<p class="kpi-value">3<\/p>/', $html);
        if (preg_match('/<h3 class="card-title">Denied RBAC Attempts \(3\)<\/h3>[\s\S]*?<\/section>/', $html, $deniedSection) !== 1) {
            self::fail('Expected Denied RBAC Attempts (3) section.');
        }
        self::assertStringContainsString('entity.schema', $deniedSection[0]);
        self::assertStringContainsString('basic_user', $deniedSection[0]);
    }

    public function testGinShellDrawerControlsTopbarBlocksAccountMenuAndConfirmDialog(): void
    {
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);
        $session = $authenticator->loginWithPassword('admin', 'super-secret-password');

        $response = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSecurityHeadersPresent($response);
        $html = (string) $response->getBody();

        // Collapsible desktop rail & mobile/tablet drawer controls + no-JS fallback
        self::assertStringContainsString('class="admin-shell" data-admin-shell', $html);
        self::assertStringContainsString('id="admin-sidebar" class="admin-sidebar"', $html);
        self::assertStringContainsString('data-sidebar-drawer-backdrop', $html);
        self::assertStringContainsString('data-sidebar-drawer-toggle', $html);
        self::assertStringContainsString('aria-controls="admin-sidebar"', $html);
        self::assertStringContainsString('aria-expanded="false"', $html);
        self::assertStringContainsString('data-sidebar-drawer-close', $html);
        self::assertStringContainsString('<noscript>', $html);
        self::assertStringContainsString('href="#admin-sidebar"', $html);
        self::assertStringContainsString('href="#admin-main"', $html);
        self::assertStringContainsString('data-sidebar-rail-toggle', $html);
        self::assertStringContainsString('aria-expanded="true"', $html);

        // Curated inline SVG icons + tooltips (no external URLs / no http://)
        self::assertStringContainsString('class="admin-nav-icon"', $html);
        self::assertStringContainsString('data-tooltip="Dashboard"', $html);
        self::assertStringContainsString('data-tooltip="Content"', $html);
        self::assertStringNotContainsString('http://', $html);
        self::assertStringNotContainsString('https://', $html);

        // Account menu replaces raw "Human" actor-type badge in topbar
        self::assertStringContainsString('<details class="admin-account-menu" data-account-menu>', $html);
        self::assertStringContainsString('class="admin-account-trigger"', $html);
        self::assertStringContainsString('<span title="user_admin">admin</span>', $html);
        self::assertStringContainsString('action="/admin/logout"', $html);
        if (preg_match('/<header class="admin-topbar">[\s\S]*?<\/header>/', $html, $topbarMatch) !== 1) {
            self::fail('Expected <header class="admin-topbar"> in rendered dashboard.');
        }
        self::assertStringNotContainsString('badge-actor-human', $topbarMatch[0]);
        self::assertStringNotContainsString('>Human<', $topbarMatch[0]);

        // Native <dialog> confirmation modal markup
        self::assertStringContainsString('<dialog', $html);
        self::assertStringContainsString('id="admin-confirm-dialog"', $html);
        self::assertStringContainsString('data-confirm-dialog', $html);
        self::assertStringContainsString('aria-labelledby="admin-confirm-title"', $html);
        self::assertStringContainsString('aria-describedby="admin-confirm-message"', $html);
        self::assertStringContainsString('data-confirm-accept', $html);
        self::assertStringContainsString('data-confirm-cancel', $html);

        // Verify topbar breadcrumbs, page_actions, and account_menu_items slots render inside sticky topbar
        $tempDir = sys_get_temp_dir() . '/phrame_admin_shell_blocks_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0o777, true);
        try {
            file_put_contents(
                $tempDir . '/child_page.html.twig',
                <<<'TWIG'
                {% extends 'layout.html.twig' %}
                {% block breadcrumbs %}<nav class="breadcrumbs" aria-label="Breadcrumb"><a href="/admin/content">Content</a> / <span>Article</span></nav>{% endblock %}
                {% block page_actions %}<button type="submit" class="btn btn-primary btn-sm">Save Changes</button>{% endblock %}
                {% block account_menu_items %}<a class="admin-account-menu-item" href="/admin/account">Account</a>{% endblock %}
                {% block content %}<p>Body content</p>{% endblock %}
                TWIG,
            );

            $renderer = new TwigTemplateRenderer(
                templatePaths: [$tempDir, dirname(__DIR__, 2) . '/templates'],
                scope: FormModule::ADMIN_SCOPE,
                filterProviders: [new AdminPresenterFilterProvider()],
            );
            $childHtml = $renderer->render('child_page.html.twig', [
                'page_title' => 'Edit Article',
                'nav_groups' => [],
                'actor' => [
                    'id' => 'user_admin',
                    'type' => 'human',
                    'display_name' => 'admin',
                ],
                'csrf_token' => 'csrf_test_token',
            ]);

            if (preg_match('/<header class="admin-topbar">[\s\S]*?<\/header>/', $childHtml, $childTopbar) !== 1) {
                self::fail('Expected <header class="admin-topbar"> in child page HTML.');
            }
            self::assertStringContainsString('aria-label="Breadcrumb"', $childTopbar[0]);
            self::assertStringContainsString('Save Changes', $childTopbar[0]);
            self::assertStringContainsString('href="/admin/account"', $childTopbar[0]);
        } finally {
            @unlink($tempDir . '/child_page.html.twig');
            @rmdir($tempDir);
        }

        // Security invariants on nav_icon partial
        $navIconSource = file_get_contents(dirname(__DIR__, 2) . '/templates/partials/nav_icon.html.twig');
        self::assertIsString($navIconSource);
        self::assertStringNotContainsString('|raw', $navIconSource);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/i', $navIconSource);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $navIconSource);
        self::assertStringNotContainsString('https://', $navIconSource);
        self::assertStringNotContainsString('http://', $navIconSource);
    }

    public function testResponsiveMobileOverflowAndTopbarRegression(): void
    {
        // 1. Verify responsive CSS rules preventing mobile grid/card overflow and topbar overlap
        $cssResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.css'),
        );
        self::assertSame(200, $cssResponse->getStatusCode());
        $css = (string) $cssResponse->getBody();

        self::assertMatchesRegularExpression('/\.admin-main\s*\{[^}]*min-width:\s*0;/s', $css);
        self::assertMatchesRegularExpression('/\.card\s*\{[^}]*min-width:\s*0;/s', $css);
        self::assertMatchesRegularExpression('/\.card-header\s*\{[^}]*flex-wrap:\s*wrap;/s', $css);
        self::assertMatchesRegularExpression(
            '/\.dashboard-grid\s*>\s*\*[^\{]*\{[^}]*min-width:\s*0;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/@media\s*\(max-width:\s*960px\)\s*\{[\s\S]*?\.admin-shell\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\);[\s\S]*?\.dashboard-grid,\s*\.builder-grid,\s*\.snippet-grid\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\);/',
            $css,
        );

        if (preg_match('/@media\s*\(max-width:\s*768px\)\s*\{([\s\S]*?)\n\}\s*\n@media\s*\(max-width:\s*480px\)/', $css, $mobileMedia) !== 1) {
            self::fail('Expected @media (max-width: 768px) responsive topbar block before @media (max-width: 480px) in admin.css.');
        }
        $mobileTopbarCss = $mobileMedia[1];
        self::assertMatchesRegularExpression('/\.admin-topbar\s*\{[^}]*flex-wrap:\s*wrap;/s', $mobileTopbarCss);
        self::assertMatchesRegularExpression('/\.admin-topbar-leading\s*\{[^}]*flex:\s*1 1 0;[^}]*min-width:\s*0;[^}]*order:\s*1;/s', $mobileTopbarCss);
        self::assertMatchesRegularExpression('/\.admin-page-title\s*\{[^}]*-webkit-line-clamp:\s*2;[^}]*overflow-wrap:\s*anywhere;/s', $mobileTopbarCss);
        self::assertMatchesRegularExpression('/\.admin-topbar-actions\s*\{[^}]*display:\s*contents;/s', $mobileTopbarCss);
        self::assertMatchesRegularExpression('/\.admin-topbar-actions\s*>\s*:not\(\.admin-page-actions\)\s*\{[^}]*order:\s*2;[^}]*flex-shrink:\s*0;/s', $mobileTopbarCss);
        self::assertMatchesRegularExpression('/\.admin-page-actions\s*\{[^}]*order:\s*3;[^}]*flex:\s*1 0 100%;[^}]*width:\s*100%;[^}]*min-width:\s*0;/s', $mobileTopbarCss);

        // 2. Dashboard (no page_actions) must NOT emit an empty .admin-page-actions wrapper
        $loginCsrfToken = $this->issueLoginCsrfToken('http://localhost/admin/login');
        $loginResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost/admin/login')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrfToken])
                ->withParsedBody([
                    '_csrf' => $loginCsrfToken,
                    'username' => 'admin',
                    'password' => 'super-secret-password',
                ]),
        );
        self::assertSame(302, $loginResponse->getStatusCode());
        $sessionToken = self::extractCookieValue($loginResponse->getHeaderLine('Set-Cookie'), SessionCookie::DEFAULT_NAME);
        self::assertNotSame('', $sessionToken);

        $dashboardResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboardResponse->getStatusCode());
        $dashboardHtml = (string) $dashboardResponse->getBody();

        if (preg_match('/<header class="admin-topbar">[\s\S]*?<\/header>/', $dashboardHtml, $dashboardTopbar) !== 1) {
            self::fail('Expected <header class="admin-topbar"> in rendered dashboard.');
        }
        self::assertStringNotContainsString('class="admin-page-actions"', $dashboardTopbar[0]);
        self::assertStringContainsString('class="admin-topbar-actions"', $dashboardTopbar[0]);
        self::assertStringContainsString('<details class="admin-account-menu" data-account-menu>', $dashboardTopbar[0]);

        // 3. Whitespace-only page_actions override omits wrapper; populated page_actions renders safely & un-double-escaped
        $tempDir = sys_get_temp_dir() . '/phrame_admin_responsive_topbar_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0o777, true);
        try {
            file_put_contents(
                $tempDir . '/whitespace_actions.html.twig',
                <<<'TWIG'
                {% extends 'layout.html.twig' %}
                {% block page_actions %}
                    {% if false %}
                        <button type="button" class="btn btn-primary btn-sm">Hidden</button>
                    {% endif %}
                {% endblock %}
                {% block content %}<p>Body</p>{% endblock %}
                TWIG,
            );
            file_put_contents(
                $tempDir . '/editor_actions.html.twig',
                <<<'TWIG'
                {% extends 'layout.html.twig' %}
                {% block page_actions %}
                    <button type="submit" form="content-entity-form" class="btn btn-primary btn-sm">Save Changes</button>
                    <button type="submit" form="content-entity-form" name="dry_run" value="1" class="btn btn-secondary btn-sm">Validate &amp; Preview Diff</button>
                    <a class="btn btn-secondary btn-sm" href="/admin/content">Cancel</a>
                {% endblock %}
                {% block content %}<p>Editor body</p>{% endblock %}
                TWIG,
            );

            $renderer = new TwigTemplateRenderer(
                templatePaths: [$tempDir, dirname(__DIR__, 2) . '/templates'],
                scope: FormModule::ADMIN_SCOPE,
                filterProviders: [new AdminPresenterFilterProvider()],
            );
            $baseContext = [
                'page_title' => 'Edit Article: Very Long Title That Must Not Overlap Hamburger Toggle',
                'nav_groups' => [],
                'actor' => [
                    'id' => 'user_admin',
                    'type' => 'human',
                    'display_name' => 'admin',
                ],
                'csrf_token' => 'csrf_test_token',
            ];

            $emptyActionsHtml = $renderer->render('whitespace_actions.html.twig', $baseContext);
            self::assertStringNotContainsString('class="admin-page-actions"', $emptyActionsHtml);

            $editorHtml = $renderer->render('editor_actions.html.twig', $baseContext);
            if (preg_match('/<header class="admin-topbar">[\s\S]*?<\/header>/', $editorHtml, $editorTopbar) !== 1) {
                self::fail('Expected <header class="admin-topbar"> in editor template.');
            }
            self::assertStringContainsString('<div class="admin-page-actions">', $editorTopbar[0]);
            self::assertStringContainsString('>Save Changes</button>', $editorTopbar[0]);
            self::assertStringContainsString('>Validate &amp; Preview Diff</button>', $editorTopbar[0]);
            self::assertStringContainsString('>Cancel</a>', $editorTopbar[0]);
            self::assertStringNotContainsString('&lt;button', $editorTopbar[0]);
            $pageActionsPos = strpos($editorTopbar[0], 'class="admin-page-actions"');
            $accountMenuPos = strpos($editorTopbar[0], 'class="admin-account-menu"');
            self::assertNotFalse($pageActionsPos);
            self::assertNotFalse($accountMenuPos);
            self::assertLessThan($accountMenuPos, $pageActionsPos);

            // Dynamic page_actions array stays strictly auto-escaped (XSS safe)
            $xssActionHtml = $renderer->render('layout.html.twig', array_merge($baseContext, [
                'page_actions' => [
                    [
                        'label' => '<script>alert(1)</script>',
                        'href' => '/admin/content',
                        'variant' => 'primary',
                    ],
                ],
            ]));
            self::assertStringContainsString('<div class="admin-page-actions">', $xssActionHtml);
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $xssActionHtml);
            self::assertStringNotContainsString('<script>alert(1)</script>', $xssActionHtml);
        } finally {
            @unlink($tempDir . '/whitespace_actions.html.twig');
            @unlink($tempDir . '/editor_actions.html.twig');
            @rmdir($tempDir);
        }

        // 4. Layout template remains strictly CSP-compliant (zero |raw, zero inline style/script)
        $layoutSource = file_get_contents(dirname(__DIR__, 2) . '/templates/layout.html.twig');
        self::assertIsString($layoutSource);
        self::assertStringNotContainsString('|raw', $layoutSource);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/i', $layoutSource);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $layoutSource);
    }

    public function testDashboardShowsPublishedCountForReadPublishedOnlyActor(): void
    {
        $this->seedContentAndAuditActivity();

        $bus = $this->kernel->container()->get(OperationBus::class);
        $roles = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $users = $this->kernel->container()->get(UserRepositoryInterface::class);
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        $adminCtx = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'user_admin', type: ActorType::Human, roleIds: ['role_admin']),
            correlationId: 'seed-read-published-dashboard',
        );

        // Create and publish 2 articles (in addition to the 1 draft + 1 in_review seeded above)
        foreach (['Published One', 'Published Two'] as $title) {
            $created = $bus->execute(new OperationRequest('entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'state' => 'draft',
                'fields' => ['title' => $title],
            ], $adminCtx));
            $entity = $created->data['entity'] ?? null;
            self::assertIsArray($entity);
            $id = $entity['id'] ?? null;
            self::assertIsString($id);

            $bus->execute(new OperationRequest('entity.transition', [
                'id' => $id,
                'state' => 'published',
            ], $adminCtx));
        }

        // Create a role with schema.read + entity.content.article.read_published ONLY (no .read permission)
        $roles->save(new Role(
            id: 'role_published_reader',
            name: 'published_reader',
            label: 'Published Content Reader',
            permissions: ['schema.read', 'entity.content.article.read_published'],
        ));
        $now = new DateTimeImmutable('2026-12-12T08:00:00Z', new DateTimeZone('UTC'));
        $users->save(new User(
            id: 'user_published_reader',
            username: 'published_reader',
            email: 'published-reader@example.test',
            active: true,
            roleIds: ['role_published_reader'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('published-reader-secret'),
        ));

        $session = $authenticator->loginWithPassword('published_reader', 'published-reader-secret');
        $response = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );

        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        // Published Content KPI shows 2 (non-zero, not unavailable dash)
        self::assertMatchesRegularExpression(
            '/<p class="kpi-label">Published Content<\/p>\s*<p class="kpi-value">2<\/p>/',
            $html,
        );
        // Drafts & In Review KPI remains 0 (does not leak draft or in_review counts)
        self::assertMatchesRegularExpression(
            '/<p class="kpi-label">Drafts &amp; In Review<\/p>\s*<p class="kpi-value">0<\/p>/',
            $html,
        );
        // Bundle table row displays item count 2 for content.article
        self::assertMatchesRegularExpression(
            '#href="/admin/content/content/article"[\s\S]*?<td><code>content</code></td>\s*<td>2</td>#',
            $html,
        );
    }

    public function testDashboardButtonNoWrapActivityGridAndSidebarScrollRegression(): void
    {
        $cssResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.css'),
        );
        self::assertSame(200, $cssResponse->getStatusCode());
        $css = (string) $cssResponse->getBody();

        // 1. Buttons (including .btn-sm like "+ Create") stay single-line
        self::assertMatchesRegularExpression('/\.btn\s*\{[^}]*white-space:\s*nowrap;/s', $css);

        // 2. AI Agent Activity grid stacks cleanly at 1280px and tightens column widths to avoid OUTCOME clipping
        self::assertMatchesRegularExpression(
            '/\.dashboard-audit-grid\s*\{[^}]*grid-template-columns:\s*repeat\(auto-fit,\s*minmax\(min\(100%,\s*520px\),\s*1fr\)\);/s',
            $css,
        );
        self::assertMatchesRegularExpression('/\.dashboard-activity-actor\s*\{[^}]*min-width:\s*5\.5rem;/s', $css);
        self::assertMatchesRegularExpression('/\.dashboard-activity-op\s*\{[^}]*max-width:\s*9rem;/s', $css);
        self::assertMatchesRegularExpression('/\.dashboard-activity-target\s*\{[^}]*max-width:\s*9rem;/s', $css);
        self::assertMatchesRegularExpression('/\.dashboard-target-value\s*\{[^}]*max-width:\s*9rem;[^}]*overflow:\s*hidden;[^}]*text-overflow:\s*ellipsis;[^}]*white-space:\s*nowrap;/s', $css);
        self::assertMatchesRegularExpression('/\.dashboard-activity-outcome\s*\{[^}]*white-space:\s*nowrap;/s', $css);

        // 3. Sidebar .admin-nav scrolls independently so .admin-sidebar-footer stays pinned at 1280x900
        self::assertMatchesRegularExpression('/\.admin-brand\s*\{[^}]*flex-shrink:\s*0;/s', $css);
        self::assertMatchesRegularExpression(
            '/\.admin-nav\s*\{[^}]*flex:\s*1 1 auto;[^}]*min-height:\s*0;[^}]*overflow-y:\s*auto;/s',
            $css,
        );
        self::assertMatchesRegularExpression('/\.admin-sidebar-footer\s*\{[^}]*flex-shrink:\s*0;/s', $css);
        self::assertMatchesRegularExpression(
            '/\.admin-shell\.is-rail-collapsed\s+\.admin-nav\s*\{[^}]*min-height:\s*auto;[^}]*overflow:\s*visible;/s',
            $css,
        );

        // 4. Rendered /admin dashboard wires + Create button, .dashboard-audit-grid, and pinned sidebar footer
        $this->seedContentAndAuditActivity();
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);
        $session = $authenticator->loginWithPassword('admin', 'super-secret-password');

        $dashboardResponse = $this->httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $session->plaintextToken]),
        );
        self::assertSame(200, $dashboardResponse->getStatusCode());
        $html = (string) $dashboardResponse->getBody();

        self::assertMatchesRegularExpression(
            '/<a\s+class="btn btn-primary btn-sm"\s+href="\/admin\/content\/content\/article\/create"\s*>\+ Create<\/a>/s',
            $html,
        );
        self::assertStringContainsString('<div class="dashboard-grid dashboard-audit-grid">', $html);
        self::assertStringContainsString('<th>Outcome</th>', $html);
        self::assertStringContainsString('<nav class="admin-nav">', $html);
        self::assertStringContainsString('<div class="admin-sidebar-footer">', $html);
        self::assertStringContainsString('<span class="admin-rail-toggle-label">Collapse</span>', $html);
    }

    private static function assertSecurityHeadersPresent(
        ResponseInterface $response,
        string $expectedCsp = AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
    ): void {
        self::assertSame(
            $expectedCsp,
            $response->getHeaderLine('Content-Security-Policy'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_FRAME_OPTIONS,
            $response->getHeaderLine('X-Frame-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::X_CONTENT_TYPE_OPTIONS,
            $response->getHeaderLine('X-Content-Type-Options'),
        );
        self::assertSame(
            AdminSecurityHeadersMiddleware::REFERRER_POLICY,
            $response->getHeaderLine('Referrer-Policy'),
        );
    }

    private static function extractCookieValue(string $setCookieHeader, string $cookieName): string
    {
        $pattern = sprintf('/\b%s=([^;]+)/', preg_quote($cookieName, '/'));
        if (preg_match($pattern, $setCookieHeader, $matches) !== 1) {
            return '';
        }

        return $matches[1];
    }

    private function issueLoginCsrfToken(string $url): string
    {
        $response = $this->httpKernel->handle($this->psr17->createServerRequest('GET', $url));
        self::assertSame(200, $response->getStatusCode());

        $token = self::extractCookieValue($response->getHeaderLine('Set-Cookie'), CsrfMiddleware::DEFAULT_COOKIE_NAME);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token);

        return $token;
    }

    private static function extractHiddenCsrfToken(string $html): string
    {
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $matches) !== 1) {
            return '';
        }

        return $matches[1];
    }
}
