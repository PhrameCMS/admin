<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Internal;

use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Internal\AdminLogPathSanitizer;
use PhrameCms\Routing\Route;
use Psr\Http\Message\ResponseInterface;

final class AdminLogPathSanitizerTest extends TestCase
{
    public function testSubstitutesMatchedOneTimeLoginRouteTemplate(): void
    {
        $route = new Route(
            name: 'admin.login.one_time.form',
            methods: ['GET'],
            path: '/admin/login/one-time/{token}',
            handler: static fn(): ResponseInterface => new Response(200),
        );

        self::assertSame(
            '/admin/login/one-time/{token}',
            AdminLogPathSanitizer::sanitize('/admin/login/one-time/secret-otl-token-123', $route),
        );

        // Even with a custom path template that has no {token} placeholder, matching the route name substitutes $route->path
        $customNamedRoute = new Route(
            name: 'admin.login.one_time.form',
            methods: ['GET'],
            path: '/custom-auth/magic-link',
            handler: static fn(): ResponseInterface => new Response(200),
        );

        self::assertSame(
            '/custom-auth/magic-link',
            AdminLogPathSanitizer::sanitize('/custom-auth/magic-link/secret-value', $customNamedRoute),
        );
    }

    public function testSubstitutesCustomRouteContainingTokenPlaceholder(): void
    {
        $customTokenRoute = new Route(
            name: 'custom.admin.invite',
            methods: ['GET'],
            path: '/admin/invite/{token}/accept',
            handler: static fn(): ResponseInterface => new Response(200),
        );

        self::assertSame(
            '/admin/invite/{token}/accept',
            AdminLogPathSanitizer::sanitize('/admin/invite/super-secret-invite/accept', $customTokenRoute),
        );
    }

    public function testRedactsOneTimeLoginPathsWithoutMatchingRoute(): void
    {
        self::assertSame(
            '/admin/login/one-time/{token}',
            AdminLogPathSanitizer::sanitize('/admin/login/one-time/secret-token-abc'),
        );
        self::assertSame(
            '/cms-admin/login/one-time/{token}',
            AdminLogPathSanitizer::sanitize('/cms-admin/login/one-time/secret-token-abc/extra'),
        );
        self::assertSame(
            '/login/one-time/{token}',
            AdminLogPathSanitizer::sanitize('/login/one-time/root-prefix-secret'),
        );
        // Case-insensitive match and multiline token segments
        self::assertSame(
            '/ADMIN/LOGIN/ONE-TIME/{token}',
            AdminLogPathSanitizer::sanitize('/ADMIN/LOGIN/ONE-TIME/SecretToken'),
        );
        self::assertSame(
            '/admin/login/one-time/{token}',
            AdminLogPathSanitizer::sanitize("/admin/login/one-time/line1\nline2"),
        );
        // Non-greedy prefix redacts from the first /login/one-time/ occurrence onward
        self::assertSame(
            '/admin/login/one-time/{token}',
            AdminLogPathSanitizer::sanitize('/admin/login/one-time/secret-1/login/one-time/secret-2'),
        );
    }

    public function testPreservesPathsWithoutEmbeddedOneTimeLoginToken(): void
    {
        $dashboardRoute = new Route(
            name: 'admin.dashboard',
            methods: ['GET'],
            path: '/admin',
            handler: static fn(): ResponseInterface => new Response(200),
        );

        self::assertSame('/admin', AdminLogPathSanitizer::sanitize('/admin', $dashboardRoute));
        self::assertSame('/admin/login/one-time', AdminLogPathSanitizer::sanitize('/admin/login/one-time'));
        self::assertSame('/admin/login/one-time/', AdminLogPathSanitizer::sanitize('/admin/login/one-time/'));
        self::assertSame('/admin/content/node/article/42/edit', AdminLogPathSanitizer::sanitize('/admin/content/node/article/42/edit'));
    }
}
