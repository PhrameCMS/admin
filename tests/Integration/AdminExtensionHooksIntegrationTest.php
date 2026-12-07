<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\EntityPreviewUrlProviderInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DashboardController;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Admin\Navigation\CoreAdminMenuProvider;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use stdClass;

final class AdminExtensionHooksIntegrationTest extends TestCase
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

    public function testSidebarBundleSubLinksWithCapAndEnrichedMenuItemsRenderCleanly(): void
    {
        $customMenuModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.site_menu';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.site_menu.provider',
                    static fn(): AdminMenuProviderInterface => new class implements AdminMenuProviderInterface {
                        public function items(): array
                        {
                            return [
                                new AdminMenuItem(
                                    id: 'view_live_site',
                                    label: 'View Live Site',
                                    path: 'https://dogs.example.test',
                                    group: 'overview',
                                    weight: 50,
                                    icon: 'globe',
                                    badge: 'Live',
                                    external: true,
                                ),
                            ];
                        }
                    },
                    [AdminMenuProviderInterface::SERVICE_TAG],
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
            new AdminModule(),
            $customMenuModule,
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $http = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(HttpKernel::class, $http);

        $sysCtx = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'usr_seed', type: ActorType::Human, scopes: ['*']),
            correlationId: 'seed-bundles',
        );

        // Seed 2 entity types: "content" with 9 bundles (exceeds MAX_SIDEBAR_BUNDLES=8) + "secret" with 1 bundle
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $sysCtx));
        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'secret', 'label' => 'Secret'], $sysCtx));

        foreach (range(1, 9) as $i) {
            $bus->execute(new OperationRequest('bundle.create', [
                'entity_type' => 'content',
                'id' => sprintf('type_%02d', $i),
                'label' => sprintf('Bundle %02d', $i),
            ], $sysCtx));
        }

        $bus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'secret',
            'id' => 'vault',
            'label' => 'AAA Secret Vault',
        ], $sysCtx));

        // Editor has schema.read + entity.content.read (NO entity.secret.read)
        $editorToken = $this->seedUserSession($kernel, 'editor', 'role_editor', ['schema.read', 'entity.content.read']);
        $resp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $editorToken]),
        );

        self::assertSame(200, $resp->getStatusCode());
        $html = (string) $resp->getBody();

        // Extract the <aside id="admin-sidebar">...</aside> markup to assert strictly on sidebar navigation
        $matched = preg_match('/<aside id="admin-sidebar".*?<\/aside>/s', $html, $sidebarMatch);
        self::assertSame(1, $matched, 'Expected admin sidebar markup in response.');
        $sidebarHtml = $sidebarMatch[0];

        // Enriched custom external menu item renders with rel="noopener noreferrer", badge, and external icon
        self::assertStringContainsString('href="https://dogs.example.test"', $sidebarHtml);
        self::assertStringContainsString('target="_blank" rel="noopener noreferrer"', $sidebarHtml);
        self::assertStringContainsString('<span class="admin-nav-badge">Live</span>', $sidebarHtml);

        // First 8 accessible content bundles listed under Content, 9th capped, secret bundle RBAC-hidden, "All Content Types" shown
        self::assertStringContainsString('class="admin-nav-sublist"', $sidebarHtml);
        self::assertStringContainsString('Bundle 01', $sidebarHtml);
        self::assertStringContainsString('Bundle 08', $sidebarHtml);
        self::assertStringNotContainsString('Bundle 09', $sidebarHtml);
        self::assertStringNotContainsString('AAA Secret Vault', $sidebarHtml);
        self::assertStringContainsString('All Content Types', $sidebarHtml);
        self::assertSame(8, CoreAdminMenuProvider::MAX_SIDEBAR_BUNDLES);
    }

    public function testDashboardWidgetsEnforceRbacValidateUrlsAndEscapeTemplateOutput(): void
    {
        $templatesDir = $this->createTempDir();
        file_put_contents(
            $templatesDir . '/analytics_card.html.twig',
            '<div class="acme-analytics-panel"><p>Visitors: <strong>{{ visitors }}</strong></p><p>Note: {{ note }}</p></div>',
        );

        $widgetModule = new class ($templatesDir) implements ModuleInterface {
            public function __construct(private readonly string $templatesDir) {}

            public function name(): string
            {
                return 'test.dashboard_widgets';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $dir = $this->templatesDir;

                $builder->singleton(
                    'test.dashboard_widgets.ns',
                    static fn(): AdminTemplateNamespaceProviderInterface => new class ($dir) implements AdminTemplateNamespaceProviderInterface {
                        public function __construct(private readonly string $dir) {}

                        public function namespaces(): array
                        {
                            return ['acme_dash' => $this->dir];
                        }
                    },
                    [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
                );

                // Public-to-authenticated-admin widget (requiredPermission = null) with KPI + Twig panel + unsafe URL test
                $builder->singleton(
                    'test.dashboard_widgets.public',
                    static fn(): AdminDashboardWidgetInterface => new class implements AdminDashboardWidgetInterface {
                        public function id(): string
                        {
                            return 'acme_analytics';
                        }

                        public function title(): string
                        {
                            return 'Site Analytics';
                        }

                        public function weight(): int
                        {
                            return 10;
                        }

                        public function requiredPermission(): ?string
                        {
                            return null;
                        }

                        public function kpiItems(ActorInterface $actor, ExecutionContext $context): array
                        {
                            return [
                                [
                                    'label' => 'Active Dogs',
                                    'value' => 42,
                                    'href' => '/admin/content',
                                    'link_label' => 'Browse dogs',
                                ],
                                [
                                    'label' => 'Unsafe Link KPI',
                                    'value' => 9,
                                    'href' => 'javascript:alert(1)',
                                    'link_label' => 'Do Not Render Link',
                                ],
                            ];
                        }

                        public function template(): string
                        {
                            return '@acme_dash/analytics_card.html.twig';
                        }

                        public function templateContext(ActorInterface $actor, ExecutionContext $context): array
                        {
                            return [
                                'visitors' => 1337,
                                'note' => '<script>alert("dash-xss")</script>',
                            ];
                        }
                    },
                    [AdminDashboardWidgetInterface::SERVICE_TAG],
                );

                // Restricted widget requiring acme.billing.read
                $builder->singleton(
                    'test.dashboard_widgets.restricted',
                    static fn(): AdminDashboardWidgetInterface => new class implements AdminDashboardWidgetInterface {
                        public function id(): string
                        {
                            return 'acme_billing';
                        }

                        public function title(): string
                        {
                            return 'Revenue Summary';
                        }

                        public function weight(): int
                        {
                            return 5;
                        }

                        public function requiredPermission(): string
                        {
                            return 'acme.billing.read';
                        }

                        public function kpiItems(ActorInterface $actor, ExecutionContext $context): array
                        {
                            return [
                                [
                                    'label' => 'Monthly MRR',
                                    'value' => '$9,500',
                                ],
                            ];
                        }

                        public function template(): ?string
                        {
                            return null;
                        }

                        public function templateContext(ActorInterface $actor, ExecutionContext $context): array
                        {
                            return [];
                        }
                    },
                    [AdminDashboardWidgetInterface::SERVICE_TAG],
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
            new AdminModule(),
            $widgetModule,
        ]);
        $kernel->boot();

        $http = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $http);

        // 1. Viewer without acme.billing.read sees public analytics widget ONLY; restricted billing widget is hidden
        $viewerToken = $this->seedUserSession($kernel, 'viewer', 'role_viewer', []);
        $viewerResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $viewerToken]),
        );
        self::assertSame(200, $viewerResp->getStatusCode());
        $viewerHtml = (string) $viewerResp->getBody();

        self::assertStringContainsString('Active Dogs', $viewerHtml);
        self::assertStringContainsString('Browse dogs', $viewerHtml);
        self::assertStringContainsString('Site Analytics', $viewerHtml);
        self::assertStringContainsString('Visitors: <strong>1337</strong>', $viewerHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;dash-xss&quot;)&lt;/script&gt;', $viewerHtml);
        self::assertStringNotContainsString('<script>alert("dash-xss")</script>', $viewerHtml);
        self::assertStringNotContainsString('javascript:alert(1)', $viewerHtml);
        self::assertStringNotContainsString('Do Not Render Link', $viewerHtml);
        self::assertStringNotContainsString('Monthly MRR', $viewerHtml);
        self::assertStringNotContainsString('Revenue Summary', $viewerHtml);

        // 2. Finance user WITH acme.billing.read sees BOTH widgets
        $financeToken = $this->seedUserSession($kernel, 'finance', 'role_finance', ['acme.billing.read']);
        $financeResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $financeToken]),
        );
        self::assertSame(200, $financeResp->getStatusCode());
        $financeHtml = (string) $financeResp->getBody();

        self::assertStringContainsString('Monthly MRR', $financeHtml);
        self::assertStringContainsString('$9,500', $financeHtml);
        self::assertStringContainsString('Active Dogs', $financeHtml);
    }

    public function testEntityPreviewUrlProviderRendersSafeLinksAndRejectsUnsafeSchemes(): void
    {
        $urlProviderModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.preview_urls';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                // Provider 1: intentionally returns unsafe schemes for specific slugs to prove strict rejection
                $builder->singleton(
                    'test.preview_urls.unsafe_probe',
                    static fn(): EntityPreviewUrlProviderInterface => new class implements EntityPreviewUrlProviderInterface {
                        public function resolveUrl(
                            string $entityType,
                            string $bundle,
                            string $id,
                            array $fields,
                            string $state,
                        ): ?string {
                            $slug = is_string($fields['slug'] ?? null) ? $fields['slug'] : '';

                            return match ($slug) {
                                'evil-js' => 'javascript:alert(1)',
                                'evil-proto' => '//evil.example/steal',
                                'evil-data' => 'data:text/html,<script>alert(1)</script>',
                                default => null,
                            };
                        }
                    },
                    [EntityPreviewUrlProviderInterface::SERVICE_TAG],
                );

                // Provider 2: resolves canonical relative & https URLs for content.article
                $builder->singleton(
                    'test.preview_urls.site',
                    static fn(): EntityPreviewUrlProviderInterface => new class implements EntityPreviewUrlProviderInterface {
                        public function resolveUrl(
                            string $entityType,
                            string $bundle,
                            string $id,
                            array $fields,
                            string $state,
                        ): ?string {
                            if ($entityType !== 'content' || $bundle !== 'article') {
                                return null;
                            }

                            $slug = is_string($fields['slug'] ?? null) ? $fields['slug'] : '';
                            if ($slug === '' || str_starts_with($slug, 'evil-')) {
                                return null;
                            }

                            if ($state === 'published') {
                                return 'https://site.example.test/articles/' . rawurlencode($slug);
                            }

                            return '/preview/articles/' . rawurlencode($slug);
                        }
                    },
                    [EntityPreviewUrlProviderInterface::SERVICE_TAG],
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
            new AdminModule(),
            $urlProviderModule,
        ]);
        $kernel->boot();

        $bus = $kernel->container()->get(OperationBus::class);
        $http = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(HttpKernel::class, $http);

        $sysCtx = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'usr_seed', type: ActorType::Human, scopes: ['*']),
            correlationId: 'seed-preview-urls',
        );

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $sysCtx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], $sysCtx));
        foreach (['title', 'slug'] as $fieldName) {
            $bus->execute(new OperationRequest('field_storage.create', [
                'entity_type' => 'content',
                'name' => $fieldName,
                'type' => 'string',
                'cardinality' => 1,
            ], $sysCtx));
            $bus->execute(new OperationRequest('field_instance.attach', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => $fieldName,
                'label' => ucfirst($fieldName),
                'required' => true,
            ], $sysCtx));
        }

        $published = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'published',
            'fields' => ['title' => 'Hello World', 'slug' => 'hello-world'],
        ], $sysCtx));
        $publishedId = is_array($published->data['entity'] ?? null) && is_string($published->data['entity']['id'] ?? null)
            ? $published->data['entity']['id']
            : '';
        self::assertNotSame('', $publishedId);

        $draft = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'draft',
            'fields' => ['title' => 'Draft Post', 'slug' => 'draft-post'],
        ], $sysCtx));
        $draftId = is_array($draft->data['entity'] ?? null) && is_string($draft->data['entity']['id'] ?? null)
            ? $draft->data['entity']['id']
            : '';
        self::assertNotSame('', $draftId);

        $evil = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'state' => 'draft',
            'fields' => ['title' => 'Unsafe Scheme Item', 'slug' => 'evil-js'],
        ], $sysCtx));
        $evilId = is_array($evil->data['entity'] ?? null) && is_string($evil->data['entity']['id'] ?? null)
            ? $evil->data['entity']['id']
            : '';
        self::assertNotSame('', $evilId);

        $adminToken = $this->seedUserSession($kernel, 'admin', 'role_admin', ['*']);

        // 1. Content List renders safe https:// and relative preview links with rel="noopener noreferrer" and omits unsafe javascript: URL
        $listResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/content/content/article')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminToken]),
        );
        self::assertSame(200, $listResp->getStatusCode());
        $listHtml = (string) $listResp->getBody();

        self::assertStringContainsString('href="https://site.example.test/articles/hello-world"', $listHtml);
        self::assertStringContainsString('href="/preview/articles/draft-post"', $listHtml);
        self::assertStringContainsString('View on site', $listHtml);
        self::assertStringContainsString('target="_blank"', $listHtml);
        self::assertStringContainsString('rel="noopener noreferrer"', $listHtml);
        self::assertStringNotContainsString('javascript:alert(1)', $listHtml);

        // 2. Content Edit page renders "View on site" for safe URL and suppresses it for unsafe URL
        $editSafeResp = $http->handle(
            $this->psr17->createServerRequest('GET', "http://localhost/admin/content/content/article/{$publishedId}/edit")
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminToken]),
        );
        self::assertSame(200, $editSafeResp->getStatusCode());
        $editSafeHtml = (string) $editSafeResp->getBody();
        self::assertStringContainsString('href="https://site.example.test/articles/hello-world"', $editSafeHtml);
        self::assertStringContainsString('View on site', $editSafeHtml);

        $editEvilResp = $http->handle(
            $this->psr17->createServerRequest('GET', "http://localhost/admin/content/content/article/{$evilId}/edit")
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminToken]),
        );
        self::assertSame(200, $editEvilResp->getStatusCode());
        $editEvilHtml = (string) $editEvilResp->getBody();
        self::assertStringNotContainsString('javascript:alert(1)', $editEvilHtml);
        self::assertStringNotContainsString('View on site', $editEvilHtml);
    }

    public function testInvalidTaggedWidgetOrPreviewProviderThrowsAdminException(): void
    {
        $brokenWidgetKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new AdminModule(),
            new class implements ModuleInterface {
                public function name(): string
                {
                    return 'test.broken_dash_widget';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'test.broken_dash_widget.svc',
                        static fn(): stdClass => new stdClass(),
                        [AdminDashboardWidgetInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $brokenWidgetKernel->boot();

        try {
            $brokenWidgetKernel->container()->get(DashboardController::class);
            self::fail('Expected ContainerException wrapping AdminException for invalid tagged dashboard widget.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertStringContainsString(AdminDashboardWidgetInterface::SERVICE_TAG, $exception->getPrevious()->getMessage());
        }

        $brokenUrlKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new AdminModule(),
            new class implements ModuleInterface {
                public function name(): string
                {
                    return 'test.broken_url_provider';
                }

                public function dependencies(): array
                {
                    return [AdminModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(
                        'test.broken_url_provider.svc',
                        static fn(): stdClass => new stdClass(),
                        [EntityPreviewUrlProviderInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $brokenUrlKernel->boot();

        try {
            $brokenUrlKernel->container()->get(ContentAdminController::class);
            self::fail('Expected ContainerException wrapping AdminException for invalid tagged entity preview URL provider.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertStringContainsString(EntityPreviewUrlProviderInterface::SERVICE_TAG, $exception->getPrevious()->getMessage());
        }
    }

    /**
     * @param list<string> $permissions
     */
    private function seedUserSession(Kernel $kernel, string $username, string $roleId, array $permissions): string
    {
        $container = $kernel->container();
        $roleRepo = $container->get(RoleRepositoryInterface::class);
        $userRepo = $container->get(UserRepositoryInterface::class);
        $sessions = $container->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $sessions);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $roleRepo->save(new Role(id: $roleId, name: $roleId, label: ucfirst($username), permissions: $permissions));
        $userRepo->save(new User(
            id: 'usr_' . $username,
            username: $username,
            email: $username . '@example.test',
            passwordHash: password_hash('test-password-123', PASSWORD_BCRYPT),
            roleIds: [$roleId],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));

        return $sessions->loginWithPassword($username, 'test-password-123')->plaintextToken;
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phrame_admin_ext_hooks_' . bin2hex(random_bytes(8));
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
