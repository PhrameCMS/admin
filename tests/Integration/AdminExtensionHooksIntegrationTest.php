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
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DashboardController;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Admin\Navigation\CoreAdminMenuProvider;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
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
            new ThemeModule(),
            new FormModule(),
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

        // 1. Wildcard content editor (schema.read + entity.content.*) sees first 8 bundles + All Content Types, hides secret vault
        $editorToken = $this->seedUserSession($kernel, 'editor', 'role_editor', ['schema.read', 'entity.content.*']);
        $resp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $editorToken]),
        );

        self::assertSame(200, $resp->getStatusCode());
        $html = (string) $resp->getBody();

        $sidebarHtml = self::extractSidebarHtml($html);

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

        // Clicking a rendered sidebar bundle link returns 200 (not 403)
        $bundleListResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/content/content/type_01')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $editorToken]),
        );
        self::assertSame(200, $bundleListResp->getStatusCode());

        // 2. Bundle-scoped reader (schema.read + entity.content.type_01.read_published) sees ONLY Bundle 01 + All Content Types
        $scopedToken = $this->seedUserSession(
            $kernel,
            'scoped_reader',
            'role_scoped_reader',
            ['schema.read', 'entity.content.type_01.read_published'],
        );
        $scopedResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $scopedToken]),
        );
        self::assertSame(200, $scopedResp->getStatusCode());
        $scopedSidebarHtml = self::extractSidebarHtml((string) $scopedResp->getBody());
        self::assertStringContainsString('Bundle 01', $scopedSidebarHtml);
        self::assertStringNotContainsString('Bundle 02', $scopedSidebarHtml);
        self::assertStringContainsString('All Content Types', $scopedSidebarHtml);

        $scopedListResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/content/content/type_01?state=published')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $scopedToken]),
        );
        self::assertSame(200, $scopedListResp->getStatusCode());

        // 3. User lacking schema.read / proposal.read viewing /admin/users does NOT emit denied entity.schema or proposal.list audit records
        $userManagerToken = $this->seedUserSession($kernel, 'user_mgr', 'role_user_mgr', ['user.read']);
        $usersResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/users')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $userManagerToken]),
        );
        self::assertSame(200, $usersResp->getStatusCode());

        $auditResult = $bus->execute(new OperationRequest(
            operation: 'audit.list',
            input: ['actor_id' => 'usr_user_mgr', 'limit' => 50],
            context: $sysCtx,
        ));
        $auditRecords = is_array($auditResult->data['records'] ?? null) ? $auditResult->data['records'] : [];
        foreach ($auditRecords as $record) {
            if (!is_array($record)) {
                continue;
            }
            $op = is_string($record['operation'] ?? null) ? $record['operation'] : '';
            $success = (bool) ($record['success'] ?? false);
            self::assertFalse(
                !$success && in_array($op, ['entity.schema', 'proposal.list'], true),
                sprintf('Unexpected denied audit record for "%s" emitted during sidebar rendering.', $op),
            );
        }
    }

    public function testSidebarProposalsLiveBadgeRendersWhenPendingAndOmitsWhenZeroOrUnauthorized(): void
    {
        $pendingState = new class {
            public int $pending = 3;
        };

        $stubProposalModule = new class ($pendingState) implements ModuleInterface {
            public function __construct(private readonly object $state) {}

            public function name(): string
            {
                return 'test.stub_proposals';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $state = $this->state;
                $builder->singleton(
                    'test.stub_proposals.list_op',
                    static fn(): OperationInterface => new class ($state) implements OperationInterface {
                        public function __construct(private readonly object $state) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'proposal.list',
                                description: 'Stub proposal list',
                                inputSchema: ['type' => 'object'],
                                outputSchema: ['type' => 'object'],
                                requiredPermissions: ['proposal.read'],
                                mutatesState: false,
                                supportsDryRun: false,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            $count = is_int($this->state->pending ?? null) ? $this->state->pending : 0;

                            return new OperationResult(
                                data: [
                                    'total' => $count,
                                    'counts' => ['pending' => $count],
                                    'proposals' => [],
                                ],
                                dryRun: false,
                            );
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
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
            $stubProposalModule,
        ]);
        $kernel->boot();

        $http = $kernel->container()->get(HttpKernel::class);
        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(HttpKernel::class, $http);
        self::assertInstanceOf(OperationBus::class, $bus);

        $reviewerToken = $this->seedUserSession($kernel, 'reviewer', 'role_reviewer', ['proposal.read']);
        $noProposalToken = $this->seedUserSession($kernel, 'noproposal', 'role_noproposal', ['user.read']);

        // 1. Pending = 3 and actor has proposal.read -> renders badge "3"
        $resp3 = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $reviewerToken]),
        );
        self::assertSame(200, $resp3->getStatusCode());
        self::assertStringContainsString('<span class="admin-nav-badge">3</span>', self::extractSidebarHtml((string) $resp3->getBody()));

        // 2. Pending = 0 -> omits badge
        $pendingState->pending = 0;
        $resp0 = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $reviewerToken]),
        );
        self::assertSame(200, $resp0->getStatusCode());
        self::assertStringNotContainsString('admin-nav-badge', self::extractSidebarHtml((string) $resp0->getBody()));

        // 3. Actor without proposal.read viewing /admin/users does not emit denied proposal.list audit records
        $pendingState->pending = 5;
        $noPermResp = $http->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/users')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $noProposalToken]),
        );
        self::assertSame(200, $noPermResp->getStatusCode());
        self::assertStringNotContainsString('admin-nav-badge', self::extractSidebarHtml((string) $noPermResp->getBody()));

        $adminCtx = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'usr_audit_check', type: ActorType::Human, scopes: ['*']),
            correlationId: 'audit-check-proposals',
        );
        $auditRes = $bus->execute(new OperationRequest(
            operation: 'audit.list',
            input: ['actor_id' => 'usr_noproposal', 'limit' => 50],
            context: $adminCtx,
        ));
        $records = is_array($auditRes->data['records'] ?? null) ? $auditRes->data['records'] : [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            self::assertNotSame('proposal.list', $record['operation'] ?? null);
        }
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
                                    'label' => 'System Errors (24h)',
                                    'value' => 3,
                                    'href' => '/admin/logs',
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
            new ThemeModule(),
            new FormModule(),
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

        self::assertStringContainsString('class="kpi-grid" aria-label="Overview metrics"', $viewerHtml);
        self::assertStringNotContainsString('kpi-grid-4', $viewerHtml);
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/content" data-custom-kpi>', $viewerHtml);
        self::assertStringContainsString('Active Dogs', $viewerHtml);
        self::assertStringContainsString('<p class="kpi-hint muted-text">Browse dogs</p>', $viewerHtml);
        self::assertStringContainsString('<a class="kpi-card kpi-card-link" href="/admin/logs" data-custom-kpi>', $viewerHtml);
        self::assertStringContainsString('System Errors (24h)', $viewerHtml);
        self::assertMatchesRegularExpression('/<div class="kpi-card" data-custom-kpi>\s*<p class="kpi-label">Unsafe Link KPI<\/p>/', $viewerHtml);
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

        self::assertMatchesRegularExpression('/<div class="kpi-card" data-custom-kpi>\s*<p class="kpi-label">Monthly MRR<\/p>/', $financeHtml);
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
                    static fn(): EntityUrlProviderInterface => new class implements EntityUrlProviderInterface {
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
                    [EntityUrlProviderInterface::SERVICE_TAG],
                );

                // Provider 2: resolves canonical relative & https URLs for content.article
                $builder->singleton(
                    'test.preview_urls.site',
                    static fn(): EntityUrlProviderInterface => new class implements EntityUrlProviderInterface {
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
                    [EntityUrlProviderInterface::SERVICE_TAG],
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

        $unsafeCases = [
            ['title' => 'Unsafe JS Scheme Item', 'slug' => 'evil-js', 'payload' => 'javascript:alert(1)'],
            ['title' => 'Unsafe Protocol-Relative Item', 'slug' => 'evil-proto', 'payload' => '//evil.example/steal'],
            ['title' => 'Unsafe Data Scheme Item', 'slug' => 'evil-data', 'payload' => 'data:text/html'],
        ];
        $unsafeIds = [];
        foreach ($unsafeCases as $unsafeCase) {
            $created = $bus->execute(new OperationRequest('entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'state' => 'draft',
                'fields' => ['title' => $unsafeCase['title'], 'slug' => $unsafeCase['slug']],
            ], $sysCtx));
            $createdId = is_array($created->data['entity'] ?? null) && is_string($created->data['entity']['id'] ?? null)
                ? $created->data['entity']['id']
                : '';
            self::assertNotSame('', $createdId);
            $unsafeIds[] = ['id' => $createdId, 'payload' => $unsafeCase['payload']];
        }

        $adminToken = $this->seedUserSession($kernel, 'admin', 'role_admin', ['*']);

        // 1. Content List renders safe https:// and relative preview links with rel="noopener noreferrer" and omits unsafe URLs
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
        self::assertStringNotContainsString('//evil.example/steal', $listHtml);
        self::assertStringNotContainsString('data:text/html', $listHtml);

        // 2. Content Edit page renders "View on site" for safe URL and suppresses it for all unsafe schemes
        $editSafeResp = $http->handle(
            $this->psr17->createServerRequest('GET', "http://localhost/admin/content/content/article/{$publishedId}/edit")
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminToken]),
        );
        self::assertSame(200, $editSafeResp->getStatusCode());
        $editSafeHtml = (string) $editSafeResp->getBody();
        self::assertStringContainsString('href="https://site.example.test/articles/hello-world"', $editSafeHtml);
        self::assertStringContainsString('View on site', $editSafeHtml);

        foreach ($unsafeIds as $unsafeItem) {
            $editUnsafeResp = $http->handle(
                $this->psr17->createServerRequest('GET', "http://localhost/admin/content/content/article/{$unsafeItem['id']}/edit")
                    ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminToken]),
            );
            self::assertSame(200, $editUnsafeResp->getStatusCode());
            $editUnsafeHtml = (string) $editUnsafeResp->getBody();
            self::assertStringNotContainsString($unsafeItem['payload'], $editUnsafeHtml);
            self::assertStringNotContainsString('View on site', $editUnsafeHtml);
        }
    }

    public function testInvalidTaggedWidgetOrUrlProviderThrowsExpectedException(): void
    {
        $brokenWidgetKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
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
            new ThemeModule(),
            new FormModule(),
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
                        [EntityUrlProviderInterface::SERVICE_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            },
        ]);
        $brokenUrlKernel->boot();

        try {
            $brokenUrlKernel->container()->get(ContentAdminController::class);
            self::fail('Expected ContainerException wrapping EntityException for invalid tagged entity URL provider.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(EntityException::class, $exception->getPrevious());
            self::assertStringContainsString(EntityUrlProviderInterface::SERVICE_TAG, $exception->getPrevious()->getMessage());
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
            passwordHash: TestPasswordHasher::hash('test-password-123'),
            roleIds: [$roleId],
            active: true,
            createdAt: $now,
            updatedAt: $now,
        ));

        return $sessions->loginWithPassword($username, 'test-password-123')->plaintextToken;
    }

    private static function extractSidebarHtml(string $html): string
    {
        if (preg_match('/<aside id="admin-sidebar".*?<\/aside>/s', $html, $match) !== 1) {
            self::fail('Expected admin sidebar markup in response.');
        }

        return $match[0];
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
