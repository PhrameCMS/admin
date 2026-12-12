<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Exception\ThemeException;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use stdClass;

final class AdminAssetProviderIntegrationTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];
    }

    public function testNamespacedAssetsServeWithSecurityHeadersRejectTraversalAndEnqueueWithPathScoping(): void
    {
        $assetsDir = $this->createTempDir();
        $outsideDir = $this->createTempDir();

        file_put_contents($assetsDir . '/global.css', '.acme-global { color: #2563eb; }');
        file_put_contents($assetsDir . '/global.js', 'console.info("acme-global");');
        file_put_contents($assetsDir . '/content_widget.css', '.acme-widget { border: 1px solid #cbd5e1; }');
        file_put_contents($assetsDir . '/content_widget.js', 'console.info("acme-widget");');
        file_put_contents($outsideDir . '/secret.js', '/* secret outside dir */');
        symlink($outsideDir . '/secret.js', $assetsDir . '/escaped.js');

        $globalProvider = self::createProvider(
            namespace: 'acme_global',
            assets: [
                'global.css' => ['path' => $assetsDir . '/global.css', 'contentType' => 'text/css; charset=utf-8'],
                'global.js' => ['path' => $assetsDir . '/global.js', 'contentType' => 'application/javascript; charset=utf-8'],
                'escaped.js' => ['path' => $assetsDir . '/escaped.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ],
            stylesheets: ['/admin/assets/ext/acme_global/global.css'],
            scripts: ['/admin/assets/ext/acme_global/global.js'],
            pathPrefixes: [],
        );

        $contentScopedProvider = self::createProvider(
            namespace: 'acme_widget',
            assets: [
                'content_widget.css' => ['path' => $assetsDir . '/content_widget.css', 'contentType' => 'text/css; charset=utf-8'],
                'content_widget.js' => ['path' => $assetsDir . '/content_widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
            ],
            stylesheets: ['/admin/assets/ext/acme_widget/content_widget.css'],
            scripts: ['/admin/assets/ext/acme_widget/content_widget.js'],
            pathPrefixes: ['/admin/content'],
        );

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createAssetModule('test.assets_ok', [$globalProvider, $contentScopedProvider]),
        ]);
        $kernel->boot();

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        // 1. Serves allowlisted CSS and JS under /admin/assets/ext/{namespace}/{file} with CSP & cache headers
        $cssResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/ext/acme_global/global.css'),
        );
        self::assertSame(200, $cssResp->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $cssResp->getHeaderLine('Content-Type'));
        self::assertSame(AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL, $cssResp->getHeaderLine('Cache-Control'));
        self::assertSame(AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY, $cssResp->getHeaderLine('Content-Security-Policy'));
        self::assertSame('nosniff', $cssResp->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('.acme-global { color: #2563eb; }', (string) $cssResp->getBody());

        $jsResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/ext/acme_widget/content_widget.js'),
        );
        self::assertSame(200, $jsResp->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $jsResp->getHeaderLine('Content-Type'));
        self::assertSame('console.info("acme-widget");', (string) $jsResp->getBody());

        // 2. Traversal, unregistered namespaces/keys, and symlink escapes return 404
        foreach ([
            '/admin/assets/ext/acme_global/escaped.js',
            '/admin/assets/ext/acme_global/missing.js',
            '/admin/assets/ext/unregistered/global.js',
            '/admin/assets/ext/acme_global/..%2Fsecret.js',
            '/admin/assets/ext/BAD_NS/global.js',
        ] as $badPath) {
            $resp = $httpKernel->handle(
                $this->psr17->createServerRequest('GET', 'http://localhost' . $badPath),
            );
            self::assertSame(404, $resp->getStatusCode(), sprintf('Expected 404 for "%s".', $badPath));
        }

        // 3. Login page (unauthenticated html()) does not enqueue extension assets
        $loginResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/login'),
        );
        self::assertSame(200, $loginResp->getStatusCode());
        $loginHtml = (string) $loginResp->getBody();
        self::assertStringNotContainsString('/admin/assets/ext/acme_global/global.css', $loginHtml);
        self::assertStringNotContainsString('/admin/assets/ext/acme_widget/content_widget.css', $loginHtml);

        // 4. Authenticated /admin (Dashboard) enqueues global provider ONLY, NOT /admin/content-scoped provider
        $sessionToken = $this->seedAdminSession($kernel);
        $dashboardResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboardResp->getStatusCode());
        self::assertSame(AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY, $dashboardResp->getHeaderLine('Content-Security-Policy'));
        $dashboardHtml = (string) $dashboardResp->getBody();
        self::assertStringContainsString('<link rel="stylesheet" href="/admin/assets/ext/acme_global/global.css">', $dashboardHtml);
        self::assertStringContainsString('<script src="/admin/assets/ext/acme_global/global.js" defer></script>', $dashboardHtml);
        self::assertStringNotContainsString('/admin/assets/ext/acme_widget/content_widget.css', $dashboardHtml);
        self::assertStringNotContainsString('/admin/assets/ext/acme_widget/content_widget.js', $dashboardHtml);

        // 5. Authenticated /admin/content enqueues BOTH global and /admin/content-scoped providers
        $contentResp = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/content')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $contentResp->getStatusCode());
        $contentHtml = (string) $contentResp->getBody();
        self::assertStringContainsString('<link rel="stylesheet" href="/admin/assets/ext/acme_global/global.css">', $contentHtml);
        self::assertStringContainsString('<script src="/admin/assets/ext/acme_global/global.js" defer></script>', $contentHtml);
        self::assertStringContainsString('<link rel="stylesheet" href="/admin/assets/ext/acme_widget/content_widget.css">', $contentHtml);
        self::assertStringContainsString('<script src="/admin/assets/ext/acme_widget/content_widget.js" defer></script>', $contentHtml);
    }

    public function testDuplicateNamespaceAcrossTaggedProvidersFailsFast(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            self::createAssetModule('test.dup_assets', [
                self::createProvider('duplicate_ns'),
                self::createProvider('duplicate_ns'),
            ]),
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(AdminModule::ASSET_REGISTRY_SERVICE);
            self::fail('Expected ContainerException wrapping ThemeException for duplicate namespace.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(ThemeException::class, $exception->getPrevious());
            self::assertStringContainsString('Duplicate asset namespace "duplicate_ns"', $exception->getPrevious()->getMessage());
        }
    }

    public function testInvalidTaggedAssetProviderThrowsAdminException(): void
    {
        $brokenModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.broken_asset_provider';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.broken_asset_provider.service',
                    static fn(): stdClass => new stdClass(),
                    [AdminAssetProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $brokenModule,
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(AdminModule::ASSET_REGISTRY_SERVICE);
            self::fail('Expected ContainerException wrapping AdminException for invalid tagged asset provider.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertStringContainsString(AdminAssetProviderInterface::SERVICE_TAG, $exception->getPrevious()->getMessage());
        }
    }

    /**
     * @param list<AdminAssetProviderInterface> $providers
     */
    private static function createAssetModule(string $name, array $providers): ModuleInterface
    {
        return new class ($name, $providers) implements ModuleInterface {
            /**
             * @param list<AdminAssetProviderInterface> $providers
             */
            public function __construct(
                private readonly string $name,
                private readonly array $providers,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                foreach ($this->providers as $index => $provider) {
                    $builder->singleton(
                        $this->name . '.provider_' . $index,
                        static fn(): AdminAssetProviderInterface => $provider,
                        [AdminAssetProviderInterface::SERVICE_TAG],
                    );
                }
            }

            public function boot(ContainerInterface $container): void {}
        };
    }

    /**
     * @param array<string, array{path: string, contentType: string}> $assets
     * @param list<string> $stylesheets
     * @param list<string> $scripts
     * @param list<string> $pathPrefixes
     */
    private static function createProvider(
        string $namespace,
        array $assets = [],
        array $stylesheets = [],
        array $scripts = [],
        array $pathPrefixes = [],
    ): AdminAssetProviderInterface {
        return new class ($namespace, $assets, $stylesheets, $scripts, $pathPrefixes) implements AdminAssetProviderInterface {
            /**
             * @param array<string, array{path: string, contentType: string}> $assets
             * @param list<string> $stylesheets
             * @param list<string> $scripts
             * @param list<string> $pathPrefixes
             */
            public function __construct(
                private readonly string $namespace,
                private readonly array $assets,
                private readonly array $stylesheets,
                private readonly array $scripts,
                private readonly array $pathPrefixes,
            ) {}

            public function namespace(): string
            {
                return $this->namespace;
            }

            public function assets(): array
            {
                return $this->assets;
            }

            public function stylesheets(): array
            {
                return $this->stylesheets;
            }

            public function scripts(): array
            {
                return $this->scripts;
            }

            public function pathPrefixes(): array
            {
                return $this->pathPrefixes;
            }
        };
    }

    private function seedAdminSession(Kernel $kernel): string
    {
        $container = $kernel->container();
        $roleRepo = $container->get(RoleRepositoryInterface::class);
        $userRepo = $container->get(UserRepositoryInterface::class);
        $sessions = $container->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $sessions);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $roleRepo->save(new Role(id: 'role_admin', name: 'admin', label: 'Admin', permissions: ['*']));
        $userRepo->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.test',
            passwordHash: TestPasswordHasher::hash('test-password-123'),
            roleIds: ['role_admin'],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));

        return $sessions->loginWithPassword('admin', 'test-password-123')->plaintextToken;
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_asset_provider_' . bin2hex(random_bytes(8));
        mkdir($dir, 0o777, true);
        $this->tempDirs[] = $dir;

        return $dir;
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
}
