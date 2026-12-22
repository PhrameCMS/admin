<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\ProposalAdminController;
use PhrameCms\Admin\Tests\Integration\Support\InMemoryProposalStore;
use PhrameCms\Admin\Tests\Integration\Support\TestProposalConflictException;
use PhrameCms\Admin\Tests\Integration\Support\TestProposalNotFoundException;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class ProposalAdminIntegrationTest extends TestCase
{
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    public function testProposalsListFilterPaginationAndActorLabels(): void
    {
        $store = $this->createSeededStore();
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        // Unauthenticated request redirects to /admin/login with security headers
        $unauth = $httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/proposals'),
        );
        self::assertSame(302, $unauth->getStatusCode());
        self::assertSame('/admin/login', $unauth->getHeaderLine('Location'));
        self::assertSecurityHeadersPresent($unauth);

        [$adminCookie] = $this->login($kernel, 'admin', 'admin-secret');

        // Default tab is `pending`
        $pendingResp = $this->get($httpKernel, '/admin/proposals', $adminCookie);
        self::assertSame(200, $pendingResp->getStatusCode());
        self::assertSecurityHeadersPresent($pendingResp);
        $pendingHtml = (string) $pendingResp->getBody();

        self::assertStringContainsString('href="/admin/proposals"', $pendingHtml);
        // Redundant top KPI cards are removed; status filter tabs carry counts directly
        self::assertStringNotContainsString('class="kpi-card"', $pendingHtml);
        self::assertStringNotContainsString('Pending Review', $pendingHtml);
        self::assertStringContainsString('Pending (2)', $pendingHtml);
        self::assertStringContainsString('Approved (1)', $pendingHtml);
        self::assertStringContainsString('Rejected (1)', $pendingHtml);
        self::assertStringContainsString('Cancelled (0)', $pendingHtml);

        // Pending items rendered with resolved AI Agent display name & on_behalf_of human username
        self::assertStringContainsString('prop_cfg_1', $pendingHtml);
        self::assertStringContainsString('prop_ent_2', $pendingHtml);
        self::assertStringNotContainsString('prop_rej_3', $pendingHtml);
        self::assertStringContainsString('AI Agent', $pendingHtml);
        self::assertStringContainsString('<span title="tok_proposer_bot">editorial-proposer</span>', $pendingHtml);
        self::assertStringContainsString('<span title="usr_alice">alice</span>', $pendingHtml);
        self::assertStringContainsString('Update site branding title', $pendingHtml);
        // XSS in reason is strictly escaped
        self::assertStringContainsString('&lt;script&gt;alert(&quot;prop&quot;)&lt;/script&gt;', $pendingHtml);
        self::assertStringNotContainsString('<script>alert("prop")</script>', $pendingHtml);

        // Pagination (limit=1, offset=0 -> Next link; offset=1 -> Previous link)
        $page1Resp = $this->get($httpKernel, '/admin/proposals?status=pending&limit=1&offset=0', $adminCookie);
        self::assertSame(200, $page1Resp->getStatusCode());
        $page1Html = (string) $page1Resp->getBody();
        self::assertStringContainsString('Showing 1–1 of 2', $page1Html);
        self::assertStringContainsString('offset=1', $page1Html);
        self::assertStringContainsString('Next', $page1Html);

        $page2Resp = $this->get($httpKernel, '/admin/proposals?status=pending&limit=1&offset=1', $adminCookie);
        self::assertSame(200, $page2Resp->getStatusCode());
        $page2Html = (string) $page2Resp->getBody();
        self::assertStringContainsString('Showing 2–2 of 2', $page2Html);
        self::assertStringContainsString('Previous', $page2Html);

        // Filter by `rejected`
        $rejectedResp = $this->get($httpKernel, '/admin/proposals?status=rejected', $adminCookie);
        self::assertSame(200, $rejectedResp->getStatusCode());
        $rejectedHtml = (string) $rejectedResp->getBody();
        self::assertStringContainsString('prop_rej_3', $rejectedHtml);
        self::assertStringNotContainsString('prop_cfg_1', $rejectedHtml);

        // Filter by `all`
        $allResp = $this->get($httpKernel, '/admin/proposals?status=all', $adminCookie);
        self::assertSame(200, $allResp->getStatusCode());
        $allHtml = (string) $allResp->getBody();
        self::assertStringContainsString('prop_cfg_1', $allHtml);
        self::assertStringContainsString('prop_ent_2', $allHtml);
        self::assertStringContainsString('prop_rej_3', $allHtml);
        self::assertStringContainsString('prop_app_4', $allHtml);

        // Invalid status falls back safely to `pending`
        $fallbackResp = $this->get($httpKernel, '/admin/proposals?status=bogus_status', $adminCookie);
        self::assertSame(200, $fallbackResp->getStatusCode());
        self::assertStringContainsString('prop_cfg_1', (string) $fallbackResp->getBody());
        self::assertStringNotContainsString('prop_rej_3', (string) $fallbackResp->getBody());

        // Empty status tab (`cancelled` has 0 items) renders onboarding empty state with /admin/agent-tokens link
        $emptyResp = $this->get($httpKernel, '/admin/proposals?status=cancelled', $adminCookie);
        self::assertSame(200, $emptyResp->getStatusCode());
        $emptyHtml = (string) $emptyResp->getBody();
        self::assertStringContainsString('class="ui-empty-state"', $emptyHtml);
        self::assertStringContainsString('human-in-the-loop', $emptyHtml);
        self::assertStringContainsString('href="/admin/agent-tokens"', $emptyHtml);
        self::assertStringContainsString('Manage AI Agent Tokens', $emptyHtml);
    }

    public function testViewProposalDetailShowsCanonicalDiffsAndRespectsReviewPermissions(): void
    {
        $store = $this->createSeededStore();
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        [$adminCookie] = $this->login($kernel, 'admin', 'admin-secret');

        // ConfigDiff-shaped proposal
        $cfgView = $this->get($httpKernel, '/admin/proposals/prop_cfg_1', $adminCookie);
        self::assertSame(200, $cfgView->getStatusCode());
        self::assertSecurityHeadersPresent($cfgView);
        $cfgHtml = (string) $cfgView->getBody();
        if (preg_match('/<header class="admin-topbar">.*?<\/header>/s', $cfgHtml, $cfgTopbar) !== 1) {
            self::fail('Expected topbar header in proposal view HTML.');
        }
        if (preg_match('/<main id="admin-main" class="admin-main">.*?<\/main>/s', $cfgHtml, $cfgMain) !== 1) {
            self::fail('Expected main container in proposal view HTML.');
        }
        self::assertStringContainsString('aria-label="Breadcrumb"', $cfgTopbar[0]);
        self::assertStringContainsString('<a href="/admin/proposals">Proposals</a>', $cfgTopbar[0]);
        self::assertStringContainsString('<span aria-current="page">prop_cfg_1</span>', $cfgTopbar[0]);
        self::assertStringNotContainsString('class="breadcrumbs"', $cfgMain[0]);

        self::assertStringContainsString('Proposed Canonical Diff', $cfgHtml);
        self::assertStringContainsString('~ admin.settings', $cfgHtml);
        self::assertStringContainsString('Acme Editorial Portal', $cfgHtml);
        self::assertStringContainsString('Submitted Operation Input JSON', $cfgHtml);
        self::assertStringContainsString('<span title="tok_proposer_bot">editorial-proposer</span>', $cfgHtml);
        self::assertStringContainsString('<span title="usr_alice">alice</span>', $cfgHtml);
        self::assertStringContainsString('action="/admin/proposals/prop_cfg_1/approve"', $cfgHtml);
        self::assertStringContainsString('action="/admin/proposals/prop_cfg_1/reject"', $cfgHtml);
        self::assertStringContainsString('Dry-Run Re-Check', $cfgHtml);

        // ObjectDiff-shaped proposal (before/after)
        $entView = $this->get($httpKernel, '/admin/proposals/prop_ent_2', $adminCookie);
        self::assertSame(200, $entView->getStatusCode());
        $entHtml = (string) $entView->getBody();
        self::assertStringContainsString('Update Launch Announcement headline', $entHtml);
        self::assertStringContainsString('Before: <code>sha256_before_ent_2</code>', $entHtml);
        self::assertStringContainsString('After: <code>sha256_after_ent_2</code>', $entHtml);
        self::assertStringContainsString('<code>2026-11-25T09:30:00+00:00</code>', $entHtml);
        self::assertStringContainsString('<span class="badge badge-actor-human">Human</span>', $entHtml);
        self::assertStringContainsString('Proposed Canonical Diff', $entHtml);
        self::assertStringContainsString('View Raw Canonical JSON Diff', $entHtml);
        self::assertStringContainsString('Launch Announcement', $entHtml);

        // Already-decided proposal hides Approve/Reject forms and displays review metadata
        $appView = $this->get($httpKernel, '/admin/proposals/prop_app_4', $adminCookie);
        self::assertSame(200, $appView->getStatusCode());
        $appHtml = (string) $appView->getBody();
        self::assertStringContainsString('Reviewed by:', $appHtml);
        self::assertStringContainsString('2026-11-25T07:10:00+00:00', $appHtml);
        self::assertStringContainsString('Before: <code>null</code>', $appHtml);
        self::assertStringContainsString('After: <code>sha256_after_4</code>', $appHtml);
        self::assertStringContainsString('<span title="usr_admin">admin</span>', $appHtml);
        self::assertStringContainsString('corr-live-applied-4', $appHtml);
        self::assertStringContainsString('Looks great, shipped!', $appHtml);
        self::assertStringNotContainsString('action="/admin/proposals/prop_app_4/approve"', $appHtml);
        self::assertStringNotContainsString('action="/admin/proposals/prop_app_4/reject"', $appHtml);

        // Whitespace-only optional fields normalize to null and display_label falls back to operation (target)
        $store->proposals['prop_blank_5'] = [
            'id' => 'prop_blank_5',
            'operation' => 'config.set',
            'input' => ['name' => 'system.site'],
            'target' => 'system.site',
            'status' => 'pending',
            'display_label' => '   ',
            'diff' => null,
            'before_hash' => '   ',
            'after_hash' => '   ',
            'reason' => '',
            'proposed_by' => 'usr_alice',
            'proposed_by_type' => ActorType::Human->value,
            'on_behalf_of' => '   ',
            'reviewed_by' => '   ',
            'review_note' => '   ',
            'applied_correlation_id' => '   ',
            'created_at' => '2026-11-25T06:00:00+00:00',
            'updated_at' => '2026-11-25T06:00:00+00:00',
            'reviewed_at' => '   ',
        ];
        $blankResp = $this->get($httpKernel, '/admin/proposals/prop_blank_5', $adminCookie);
        self::assertSame(200, $blankResp->getStatusCode());
        $blankHtml = (string) $blankResp->getBody();
        self::assertStringContainsString('config.set (system.site)', $blankHtml);
        self::assertStringContainsString('Before: <code>null</code>', $blankHtml);
        self::assertStringContainsString('After: <code>null</code>', $blankHtml);
        self::assertStringNotContainsString('<th>On Behalf Of</th>', $blankHtml);
        self::assertStringNotContainsString('<th>Human Review</th>', $blankHtml);
        self::assertStringNotContainsString('Applied correlation:', $blankHtml);

        // Read-only viewer (proposal.read only, no proposal.review) can view detail, but does NOT see Approve/Reject forms
        [$viewerCookie] = $this->login($kernel, 'proposal_viewer', 'viewer-secret');
        $viewerResp = $this->get($httpKernel, '/admin/proposals/prop_cfg_1', $viewerCookie);
        self::assertSame(200, $viewerResp->getStatusCode());
        $viewerHtml = (string) $viewerResp->getBody();
        self::assertStringContainsString('prop_cfg_1', $viewerHtml);
        self::assertStringNotContainsString('action="/admin/proposals/prop_cfg_1/approve"', $viewerHtml);
        self::assertStringNotContainsString('action="/admin/proposals/prop_cfg_1/reject"', $viewerHtml);

        // Unknown proposal ID returns 404 on view, approve, and reject
        $missingResp = $this->get($httpKernel, '/admin/proposals/prop_does_not_exist', $adminCookie);
        self::assertSame(404, $missingResp->getStatusCode());
        self::assertStringContainsString('Proposal Not Found', (string) $missingResp->getBody());

        [$adminCookie2, $csrf] = $this->login($kernel, 'admin', 'admin-secret');
        self::assertSame(404, $this->post($httpKernel, '/admin/proposals/prop_does_not_exist/approve', $adminCookie2, ['_csrf' => $csrf])->getStatusCode());
        self::assertSame(404, $this->post($httpKernel, '/admin/proposals/prop_does_not_exist/reject', $adminCookie2, ['_csrf' => $csrf])->getStatusCode());
    }

    public function testApproveDryRunPreviewAndLiveExecutionFlow(): void
    {
        $store = $this->createSeededStore();
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        [$adminCookie, $csrf] = $this->login($kernel, 'admin', 'admin-secret');

        // 1. Dry-run re-check preview returns 200 with fresh diff and does NOT mutate live config or proposal status
        $dryRunResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'review_note' => 'Verified diff before apply',
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        self::assertSecurityHeadersPresent($dryRunResp);
        $dryRunHtml = (string) $dryRunResp->getBody();

        self::assertStringContainsString('Dry-Run Re-Check Result', $dryRunHtml);
        self::assertStringContainsString('Up to Date', $dryRunHtml);
        self::assertStringContainsString('Approve &amp; Apply Live', $dryRunHtml);
        self::assertStringContainsString('Verified diff before apply', $dryRunHtml);
        self::assertSame('pending', $store->proposals['prop_cfg_1']['status']);

        $configStorage = $kernel->container()->get(ConfigStorageInterface::class);
        self::assertInstanceOf(ConfigStorageInterface::class, $configStorage);
        $beforeLive = $configStorage->read('admin.settings');
        self::assertNull($beforeLive);

        // 2. Live approve applies config.set through OperationBus and redirects with ?status=approved
        $approveResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
            'review_note' => 'Approved via Admin UI',
        ]);
        self::assertSame(302, $approveResp->getStatusCode());
        self::assertSame('/admin/proposals/prop_cfg_1?status=approved', $approveResp->getHeaderLine('Location'));

        $storedConfig = $configStorage->read('admin.settings');
        self::assertIsArray($storedConfig);
        self::assertSame('Acme Editorial Portal', $storedConfig['brand_name'] ?? null);
        self::assertSame('approved', $store->proposals['prop_cfg_1']['status']);

        // 3. Follow redirect: notice + review metadata + status-aware applied diff badge rendered
        $afterResp = $this->get($httpKernel, '/admin/proposals/prop_cfg_1?status=approved', $adminCookie);
        self::assertSame(200, $afterResp->getStatusCode());
        $afterHtml = (string) $afterResp->getBody();
        self::assertStringContainsString('Proposal approved and applied live successfully.', $afterHtml);
        self::assertStringContainsString('Approved via Admin UI', $afterHtml);
        self::assertStringContainsString('<span title="usr_admin">admin</span>', $afterHtml);
        self::assertStringContainsString('<span class="badge badge-success">1 applied change(s)</span>', $afterHtml);
        self::assertStringNotContainsString('pending change(s)', $afterHtml);

        // 4. Attempting to approve again fails cleanly with 422
        $repeatResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(422, $repeatResp->getStatusCode());
        self::assertStringContainsString('already decided', (string) $repeatResp->getBody());
    }

    public function testSchemaApplyProposalRendersStructuredConfigDiffRowsAndEmptyDiff(): void
    {
        $store = new InMemoryProposalStore([
            'prop_schema_full' => [
                'id' => 'prop_schema_full',
                'operation' => 'schema.apply',
                'input' => ['fields' => []],
                'target' => 'schema',
                'status' => 'pending',
                'display_label' => 'schema.apply (content.article)',
                'diff' => [
                    'added' => [
                        [
                            'name' => 'field.storage.content.subtitle',
                            'before' => null,
                            'after' => ['entity_type' => 'content', 'name' => 'subtitle', 'type' => 'string'],
                        ],
                    ],
                    'modified' => [
                        [
                            'name' => 'field.instance.content.article.title',
                            'before' => ['label' => 'Title'],
                            'after' => ['label' => 'Headline'],
                        ],
                    ],
                    'removed' => [
                        [
                            'name' => 'field.instance.content.article.legacy',
                            'before' => ['label' => 'Legacy'],
                            'after' => null,
                        ],
                    ],
                ],
                'before_hash' => 'sha256_before_schema_full',
                'after_hash' => 'sha256_after_schema_full',
                'reason' => 'Apply schema changes',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-12T08:00:00+00:00',
                'updated_at' => '2026-12-12T08:00:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_schema_empty' => [
                'id' => 'prop_schema_empty',
                'operation' => 'schema.apply',
                'input' => ['fields' => []],
                'target' => 'schema',
                'status' => 'pending',
                'display_label' => 'schema.apply (no-op)',
                'diff' => [
                    'added' => [],
                    'modified' => [],
                    'removed' => [],
                ],
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'No-op schema sync',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-12T08:01:00+00:00',
                'updated_at' => '2026-12-12T08:01:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_schema_added_only' => [
                'id' => 'prop_schema_added_only',
                'operation' => 'schema.apply',
                'input' => ['fields' => []],
                'target' => 'schema',
                'status' => 'pending',
                'display_label' => 'schema.apply (added only)',
                'diff' => [
                    'added' => [
                        ['name' => 'field.storage.content.kicker', 'before' => null, 'after' => ['type' => 'string']],
                    ],
                ],
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Add kicker storage',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-12T08:02:00+00:00',
                'updated_at' => '2026-12-12T08:02:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_schema_modified_only' => [
                'id' => 'prop_schema_modified_only',
                'operation' => 'schema.apply',
                'input' => ['fields' => []],
                'target' => 'schema',
                'status' => 'pending',
                'display_label' => 'schema.apply (modified only)',
                'diff' => [
                    'modified' => [
                        ['name' => 'field.instance.content.article.title', 'before' => ['label' => 'Old'], 'after' => ['label' => 'New']],
                    ],
                ],
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Modify title label',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-12T08:03:00+00:00',
                'updated_at' => '2026-12-12T08:03:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_schema_removed_only' => [
                'id' => 'prop_schema_removed_only',
                'operation' => 'schema.apply',
                'input' => ['fields' => []],
                'target' => 'schema',
                'status' => 'pending',
                'display_label' => 'schema.apply (removed only)',
                'diff' => [
                    'removed' => [
                        ['name' => 'field.instance.content.article.obsolete', 'before' => ['label' => 'Obsolete'], 'after' => null],
                    ],
                ],
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Remove obsolete field',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-12T08:04:00+00:00',
                'updated_at' => '2026-12-12T08:04:00+00:00',
                'reviewed_at' => null,
            ],
        ]);
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        [$adminCookie] = $this->login($kernel, 'admin', 'admin-secret');

        // 1. Full schema.apply diff with added, modified, and removed renders structured config_diff sections
        $fullResp = $this->get($httpKernel, '/admin/proposals/prop_schema_full', $adminCookie);
        self::assertSame(200, $fullResp->getStatusCode());
        $fullHtml = (string) $fullResp->getBody();
        self::assertStringContainsString('Created: 1', $fullHtml);
        self::assertStringContainsString('Updated: 1', $fullHtml);
        self::assertStringContainsString('Deleted: 1', $fullHtml);
        self::assertStringContainsString('field.storage.content.subtitle', $fullHtml);
        self::assertStringContainsString('field.instance.content.article.title', $fullHtml);
        self::assertStringContainsString('field.instance.content.article.legacy', $fullHtml);
        self::assertStringContainsString('Headline', $fullHtml);
        self::assertStringNotContainsString('No configuration differences detected.', $fullHtml);

        // 2. Empty schema.apply diff renders is_empty config_diff state (not object_diff with changed: true)
        $emptyResp = $this->get($httpKernel, '/admin/proposals/prop_schema_empty', $adminCookie);
        self::assertSame(200, $emptyResp->getStatusCode());
        $emptyHtml = (string) $emptyResp->getBody();
        self::assertStringContainsString('No configuration differences detected.', $emptyHtml);

        // 3. Individual added / modified / removed keys each route through config_diff mode
        $addedOnlyHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_schema_added_only', $adminCookie)->getBody();
        self::assertStringContainsString('Created: 1', $addedOnlyHtml);
        self::assertStringContainsString('field.storage.content.kicker', $addedOnlyHtml);

        $modifiedOnlyHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_schema_modified_only', $adminCookie)->getBody();
        self::assertStringContainsString('Updated: 1', $modifiedOnlyHtml);
        self::assertStringContainsString('field.instance.content.article.title', $modifiedOnlyHtml);

        $removedOnlyHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_schema_removed_only', $adminCookie)->getBody();
        self::assertStringContainsString('Deleted: 1', $removedOnlyHtml);
        self::assertStringContainsString('field.instance.content.article.obsolete', $removedOnlyHtml);
    }

    public function testProposalDiffPreviewRendersStatusAwareChangeCountBadge(): void
    {
        $singleChangeDiff = [
            'updated' => [
                [
                    'name' => 'admin.settings',
                    'before' => ['brand_name' => 'PhrameCMS'],
                    'after' => ['brand_name' => 'Updated Brand'],
                ],
            ],
        ];
        $twoChangesDiff = [
            'created' => [
                [
                    'name' => 'site.a',
                    'before' => null,
                    'after' => ['enabled' => true],
                ],
            ],
            'updated' => [
                [
                    'name' => 'site.b',
                    'before' => ['title' => 'Old'],
                    'after' => ['title' => 'New'],
                ],
            ],
        ];

        $store = new InMemoryProposalStore([
            'prop_status_pending' => [
                'id' => 'prop_status_pending',
                'operation' => 'config.set',
                'input' => ['name' => 'admin.settings'],
                'target' => 'admin.settings',
                'status' => 'pending',
                'display_label' => 'Pending Config Change',
                'diff' => $singleChangeDiff,
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Pending review',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-22T06:00:00+00:00',
                'updated_at' => '2026-12-22T06:00:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_status_approved' => [
                'id' => 'prop_status_approved',
                'operation' => 'config.import',
                'input' => ['name' => 'site.a'],
                'target' => 'config',
                'status' => 'approved',
                'display_label' => 'Approved Config Changes',
                'diff' => $twoChangesDiff,
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Shipped changes',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => 'usr_admin',
                'review_note' => 'Approved.',
                'applied_correlation_id' => 'corr-approved-2',
                'created_at' => '2026-12-22T06:01:00+00:00',
                'updated_at' => '2026-12-22T06:02:00+00:00',
                'reviewed_at' => '2026-12-22T06:02:00+00:00',
            ],
            'prop_status_rejected' => [
                'id' => 'prop_status_rejected',
                'operation' => 'config.set',
                'input' => ['name' => 'admin.settings'],
                'target' => 'admin.settings',
                'status' => 'rejected',
                'display_label' => 'Rejected Config Change',
                'diff' => $singleChangeDiff,
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Unwanted change',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => 'usr_admin',
                'review_note' => 'Not needed.',
                'applied_correlation_id' => null,
                'created_at' => '2026-12-22T06:03:00+00:00',
                'updated_at' => '2026-12-22T06:04:00+00:00',
                'reviewed_at' => '2026-12-22T06:04:00+00:00',
            ],
            'prop_status_cancelled' => [
                'id' => 'prop_status_cancelled',
                'operation' => 'config.import',
                'input' => ['name' => 'site.a'],
                'target' => 'config',
                'status' => 'cancelled',
                'display_label' => 'Cancelled Config Changes',
                'diff' => $twoChangesDiff,
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Withdrawn by proposer',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-12-22T06:05:00+00:00',
                'updated_at' => '2026-12-22T06:06:00+00:00',
                'reviewed_at' => null,
            ],
        ]);
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        [$adminCookie] = $this->login($kernel, 'admin', 'admin-secret');

        // pending -> amber "N pending change(s)"
        $pendingHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_status_pending', $adminCookie)->getBody();
        self::assertStringContainsString('<span class="badge badge-in_review">1 pending change(s)</span>', $pendingHtml);

        // approved -> green/success "N applied change(s)", never "pending change(s)"
        $approvedHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_status_approved', $adminCookie)->getBody();
        self::assertStringContainsString('<span class="badge badge-success">2 applied change(s)</span>', $approvedHtml);
        self::assertStringNotContainsString('pending change(s)', $approvedHtml);

        // rejected -> neutral/muted "N proposed change(s)", never "pending change(s)"
        $rejectedHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_status_rejected', $adminCookie)->getBody();
        self::assertStringContainsString('<span class="badge badge-archived">1 proposed change(s)</span>', $rejectedHtml);
        self::assertStringNotContainsString('pending change(s)', $rejectedHtml);

        // cancelled -> neutral/muted "N proposed change(s)", never "pending change(s)"
        $cancelledHtml = (string) $this->get($httpKernel, '/admin/proposals/prop_status_cancelled', $adminCookie)->getBody();
        self::assertStringContainsString('<span class="badge badge-archived">2 proposed change(s)</span>', $cancelledHtml);
        self::assertStringNotContainsString('pending change(s)', $cancelledHtml);
    }

    public function testStaleConflictReturns409WithFreshDiffAndForceApproveSucceeds(): void
    {
        $store = $this->createSeededStore();
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        // Mutate live `admin.settings` out-of-band so `prop_cfg_1`'s beforeHash becomes stale!
        $bus = $kernel->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);
        $authenticator = $kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);
        $adminSession = $authenticator->loginWithPassword('admin', 'admin-secret');
        $adminActor = $authenticator->authenticate($adminSession->plaintextToken)->actor;

        $bus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'default',
                    'brand_name' => 'Interim Live Brand',
                ],
            ],
            context: new ExecutionContext($adminActor, correlationId: 'out-of-band-change'),
        ));

        [$adminCookie, $csrf] = $this->login($kernel, 'admin', 'admin-secret');

        // 1. Dry-run re-check flags staleness and embeds hidden force=1 in confirm form
        $staleDryRun = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
        ]);
        self::assertSame(200, $staleDryRun->getStatusCode());
        $staleDryRunHtml = (string) $staleDryRun->getBody();
        self::assertStringContainsString('Stale — Target Changed', $staleDryRunHtml);
        self::assertStringContainsString('name="force" value="1"', $staleDryRunHtml);

        // 2. Live approve without force=1 returns 409 Conflict with fresh diff & Force Approve form
        $conflictResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
            'review_note' => 'Override after inspection',
        ]);
        self::assertSame(409, $conflictResp->getStatusCode());
        self::assertSecurityHeadersPresent($conflictResp);
        $conflictHtml = (string) $conflictResp->getBody();

        self::assertStringContainsString('Conflict Detected (409)', $conflictHtml);
        self::assertStringContainsString('Fresh Diff Against Current State', $conflictHtml);
        self::assertStringContainsString('Interim Live Brand', $conflictHtml);
        self::assertStringContainsString('Acme Editorial Portal', $conflictHtml);
        self::assertStringContainsString('name="force" value="1"', $conflictHtml);
        self::assertStringContainsString('Force Approve &amp; Apply', $conflictHtml);
        self::assertStringContainsString('Override after inspection', $conflictHtml);
        self::assertSame('pending', $store->proposals['prop_cfg_1']['status']);

        // 3. Explicit force=1 succeeds, overwrites live config, and redirects
        $forceResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
            'force' => '1',
            'review_note' => 'Forced after reviewing fresh diff',
        ]);
        self::assertSame(302, $forceResp->getStatusCode());
        self::assertSame('/admin/proposals/prop_cfg_1?status=approved', $forceResp->getHeaderLine('Location'));

        $configStorage = $kernel->container()->get(ConfigStorageInterface::class);
        self::assertInstanceOf(ConfigStorageInterface::class, $configStorage);
        $stored = $configStorage->read('admin.settings');
        self::assertIsArray($stored);
        self::assertSame('Acme Editorial Portal', $stored['brand_name'] ?? null);
        self::assertSame('approved', $store->proposals['prop_cfg_1']['status']);
        self::assertSame('Forced after reviewing fresh diff', $store->proposals['prop_cfg_1']['review_note']);
    }

    public function testRejectProposalRecordsReviewNoteAndUpdatesStatus(): void
    {
        $store = $this->createSeededStore();
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        [$adminCookie, $csrf] = $this->login($kernel, 'admin', 'admin-secret');

        $rejectResp = $this->post($httpKernel, '/admin/proposals/prop_ent_2/reject', $adminCookie, [
            '_csrf' => $csrf,
            'review_note' => 'Please revise the headline before resubmitting.',
        ]);
        self::assertSame(302, $rejectResp->getStatusCode());
        self::assertSame('/admin/proposals/prop_ent_2?status=rejected', $rejectResp->getHeaderLine('Location'));

        self::assertSame('rejected', $store->proposals['prop_ent_2']['status']);
        self::assertSame('Please revise the headline before resubmitting.', $store->proposals['prop_ent_2']['review_note']);

        $detailResp = $this->get($httpKernel, '/admin/proposals/prop_ent_2?status=rejected', $adminCookie);
        self::assertSame(200, $detailResp->getStatusCode());
        $detailHtml = (string) $detailResp->getBody();

        self::assertStringContainsString('Proposal rejected and reviewer feedback recorded.', $detailHtml);
        self::assertStringContainsString('Please revise the headline before resubmitting.', $detailHtml);
        self::assertStringContainsString('Rejected', $detailHtml);

        // Re-rejecting returns 422
        $secondReject = $this->post($httpKernel, '/admin/proposals/prop_ent_2/reject', $adminCookie, [
            '_csrf' => $csrf,
            'review_note' => 'Duplicate reject',
        ]);
        self::assertSame(422, $secondReject->getStatusCode());
    }

    public function testUnauthorizedAndMissingCsrfReturn403(): void
    {
        $store = $this->createSeededStore();
        [$kernel, $httpKernel] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernel);

        // User with NO proposal permissions gets 403 on all proposal endpoints
        [$noPermCookie, $noPermCsrf] = $this->login($kernel, 'no_perms', 'noperms-secret');

        self::assertSame(403, $this->get($httpKernel, '/admin/proposals', $noPermCookie)->getStatusCode());
        self::assertSame(403, $this->get($httpKernel, '/admin/proposals/prop_cfg_1', $noPermCookie)->getStatusCode());
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $noPermCookie, ['_csrf' => $noPermCsrf])->getStatusCode());
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/reject', $noPermCookie, ['_csrf' => $noPermCsrf])->getStatusCode());

        // User with proposal.read only gets 403 on POST approve & reject
        [$viewerCookie, $viewerCsrf] = $this->login($kernel, 'proposal_viewer', 'viewer-secret');
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $viewerCookie, ['_csrf' => $viewerCsrf])->getStatusCode());
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/reject', $viewerCookie, ['_csrf' => $viewerCsrf])->getStatusCode());

        // Missing or invalid CSRF on approve & reject returns 403 even for super-admin
        [$adminCookie] = $this->login($kernel, 'admin', 'admin-secret');
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [])->getStatusCode());
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, ['_csrf' => 'invalid'])->getStatusCode());
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/reject', $adminCookie, [])->getStatusCode());
        self::assertSame(403, $this->post($httpKernel, '/admin/proposals/prop_cfg_1/reject', $adminCookie, ['_csrf' => 'invalid'])->getStatusCode());

        // Proposal remains untouched
        self::assertSame('pending', $store->proposals['prop_cfg_1']['status']);
    }

    public function testDashboardAndNavigationWithAndWithoutProposalOperations(): void
    {
        // 1. WITHOUT proposal.* operations registered: /admin boots and renders cleanly
        $kernelWithout = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(secureCookie: false),
        ]);
        $kernelWithout->boot();
        $this->seedUsersRolesAndTokens($kernelWithout);

        $httpWithout = $kernelWithout->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpWithout);

        [$adminCookieWithout] = $this->login($kernelWithout, 'admin', 'admin-secret');

        $dashWithout = $this->get($httpWithout, '/admin', $adminCookieWithout);
        self::assertSame(200, $dashWithout->getStatusCode());
        $dashWithoutHtml = (string) $dashWithout->getBody();
        self::assertStringNotContainsString('Pending Proposals', $dashWithoutHtml);
        self::assertStringNotContainsString('href="/admin/proposals"', $dashWithoutHtml);

        // Direct visit to /admin/proposals degrades gracefully to 404 (no 500 crash)
        $unavailResp = $this->get($httpWithout, '/admin/proposals', $adminCookieWithout);
        self::assertSame(404, $unavailResp->getStatusCode());
        self::assertStringContainsString('Proposals Unavailable', (string) $unavailResp->getBody());
        self::assertSecurityHeadersPresent($unavailResp);

        // 2. WITH proposal.* operations registered: Dashboard shows Pending Proposals KPI card & quick link
        $store = $this->createSeededStore();
        [$kernelWith, $httpWith] = $this->bootKernelWithProposals($store);
        $this->seedUsersRolesAndTokens($kernelWith);

        [$adminCookieWith] = $this->login($kernelWith, 'admin', 'admin-secret');
        $dashWith = $this->get($httpWith, '/admin', $adminCookieWith);
        self::assertSame(200, $dashWith->getStatusCode());
        $dashWithHtml = (string) $dashWith->getBody();

        self::assertStringContainsString('Pending Proposals', $dashWithHtml);
        self::assertMatchesRegularExpression('/Pending Proposals<\/p>\s*<p class="kpi-value">2<\/p>/', $dashWithHtml);
        self::assertStringContainsString('href="/admin/proposals"', $dashWithHtml);

        // User lacking proposal.read sees degraded `—` KPI value and no sidebar link
        [$noPermCookie] = $this->login($kernelWith, 'no_perms', 'noperms-secret');
        $dashNoPerm = $this->get($httpWith, '/admin', $noPermCookie);
        self::assertSame(200, $dashNoPerm->getStatusCode());
        $dashNoPermHtml = (string) $dashNoPerm->getBody();
        self::assertMatchesRegularExpression('/Pending Proposals<\/p>\s*<p class="kpi-value">—<\/p>/', $dashNoPermHtml);
        self::assertStringNotContainsString('href="/admin/proposals"', $dashNoPermHtml);
    }

    public function testAgentTokensAndRolesIncludeProposalAndProposePresetCheckboxes(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(secureCookie: false),
        ]);
        $kernel->boot();
        $this->seedUsersRolesAndTokens($kernel);

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        [$adminCookie, $csrf] = $this->login($kernel, 'admin', 'admin-secret');

        // /admin/agent-tokens includes all required proposal.* and propose.* scope presets
        $tokensResp = $this->get($httpKernel, '/admin/agent-tokens', $adminCookie);
        self::assertSame(200, $tokensResp->getStatusCode());
        $tokensHtml = (string) $tokensResp->getBody();

        foreach ([
            'proposal.read',
            'proposal.create',
            'propose.schema.modify',
            'propose.config.write',
            'propose.entity.content.create',
            'propose.entity.content.update',
        ] as $scope) {
            self::assertStringContainsString('value="' . $scope . '"', $tokensHtml, 'Missing agent token scope preset: ' . $scope);
        }

        // Can mint a propose-only AI Agent Token directly from the checkboxes
        $mintResp = $this->post($httpKernel, '/admin/agent-tokens/create', $adminCookie, [
            '_csrf' => $csrf,
            'name' => 'propose-only-agent',
            'scopes' => ['proposal.read', 'proposal.create', 'propose.config.write'],
        ]);
        self::assertSame(201, $mintResp->getStatusCode());
        $mintHtml = (string) $mintResp->getBody();
        self::assertStringContainsString('propose.config.write', $mintHtml);

        // /admin/roles includes proposal.read, proposal.create, proposal.review presets
        $rolesResp = $this->get($httpKernel, '/admin/roles', $adminCookie);
        self::assertSame(200, $rolesResp->getStatusCode());
        $rolesHtml = (string) $rolesResp->getBody();

        foreach (['proposal.read', 'proposal.create', 'proposal.review'] as $permission) {
            self::assertStringContainsString('value="' . $permission . '"', $rolesHtml, 'Missing role permission preset: ' . $permission);
        }
    }

    public function testControllerRequiresAuthenticatedActorAttribute(): void
    {
        $store = $this->createSeededStore();
        [$kernel] = $this->bootKernelWithProposals($store);
        $controller = $kernel->container()->get(ProposalAdminController::class);
        self::assertInstanceOf(ProposalAdminController::class, $controller);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Authenticated actor is required');

        $controller->index($this->psr17->createServerRequest('GET', 'http://localhost/admin/proposals'));
    }

    public function testNonCoreRuntimeExceptionWithBeforeHashPropagatesAs500WhileCoreConflictReturns409(): void
    {
        $store = $this->createSeededStore();
        /** @var ?Throwable $nextApproveException */
        $nextApproveException = null;

        [$kernel, $httpKernel] = $this->bootKernelWithProposals(
            $store,
            static function () use (&$nextApproveException): void {
                if ($nextApproveException !== null) {
                    throw $nextApproveException;
                }
            },
        );
        $this->seedUsersRolesAndTokens($kernel);

        [$adminCookie, $csrf] = $this->login($kernel, 'admin', 'admin-secret');

        // 1. Non-CoreException RuntimeException mentioning `before_hash` propagates as HTTP 500 (not 409)
        $nextApproveException = new RuntimeException('SQLSTATE: column before_hash corrupt');
        $runtimeResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(500, $runtimeResp->getStatusCode());
        self::assertSame('application/problem+json', $runtimeResp->getHeaderLine('Content-Type'));
        $runtimeBody = (string) $runtimeResp->getBody();
        self::assertStringContainsString('Internal Server Error', $runtimeBody);
        self::assertStringNotContainsString('Conflict Detected (409)', $runtimeBody);

        // Direct controller invocation also rethrows the non-domain RuntimeException
        $controller = $kernel->container()->get(ProposalAdminController::class);
        self::assertInstanceOf(ProposalAdminController::class, $controller);

        try {
            $controller->approve(
                $this->psr17
                    ->createServerRequest('POST', 'http://localhost/admin/proposals/prop_cfg_1/approve')
                    ->withAttribute(
                        BearerAuthMiddleware::ACTOR_ATTRIBUTE,
                        new AuthenticatedActor('usr_admin', ActorType::Human, roleIds: ['role_admin']),
                    )
                    ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['id' => 'prop_cfg_1']),
            );
            self::fail('Expected RuntimeException to propagate out of ProposalAdminController::approve().');
        } catch (RuntimeException $exception) {
            self::assertSame('SQLSTATE: column before_hash corrupt', $exception->getMessage());
        }

        // 2. Domain conflict CoreException (message fallback) still returns HTTP 409
        $nextApproveException = new CoreException('Proposal "prop_cfg_1" conflicts with current state (before_hash mismatch).');
        $conflictResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(409, $conflictResp->getStatusCode());
        self::assertStringContainsString('Conflict Detected (409)', (string) $conflictResp->getBody());

        // 3. Non-conflict CoreException still returns HTTP 422
        $nextApproveException = new CoreException('Proposal "prop_cfg_1" is already decided (approved).');
        $nonConflictResp = $this->post($httpKernel, '/admin/proposals/prop_cfg_1/approve', $adminCookie, [
            '_csrf' => $csrf,
        ]);
        self::assertSame(422, $nonConflictResp->getStatusCode());
        self::assertStringContainsString('already decided', (string) $nonConflictResp->getBody());
    }

    /**
     * @param (Closure(string, array<string, mixed>, ExecutionContext): void)|null $onApprove
     *
     * @return array{0: Kernel, 1: HttpKernel}
     */
    private function bootKernelWithProposals(InMemoryProposalStore $store, ?Closure $onApprove = null): array
    {
        $proposalStubModule = new class ($store, $onApprove) implements ModuleInterface {
            /**
             * @param (Closure(string, array<string, mixed>, ExecutionContext): void)|null $onApprove
             */
            public function __construct(
                private readonly InMemoryProposalStore $store,
                private readonly ?Closure $onApprove = null,
            ) {}

            public function name(): string
            {
                return 'test.proposal_stub';
            }

            public function dependencies(): array
            {
                return [ConfigModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $store = $this->store;
                $onApprove = $this->onApprove;

                $builder->singleton(
                    'test.op.proposal.list',
                    static fn(): OperationInterface => new class ($store) implements OperationInterface {
                        public function __construct(private readonly InMemoryProposalStore $store) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'proposal.list',
                                description: 'List proposals',
                                inputSchema: [
                                    'type' => 'object',
                                    'properties' => [
                                        'status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected', 'cancelled']],
                                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                                        'offset' => ['type' => 'integer', 'minimum' => 0],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: ['type' => 'object'],
                                requiredPermissions: ['proposal.read'],
                                mutatesState: false,
                                supportsDryRun: false,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            /** @var array<string, array<string, mixed>> $all */
                            $all = $this->store->proposals;
                            $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
                            foreach ($all as $item) {
                                $st = is_string($item['status'] ?? null) ? $item['status'] : 'pending';
                                if (isset($counts[$st])) {
                                    ++$counts[$st];
                                }
                            }

                            $statusFilter = is_string($input['status'] ?? null) ? $input['status'] : null;
                            $filtered = array_values(array_filter(
                                $all,
                                static fn(array $item): bool => $statusFilter === null || ($item['status'] ?? null) === $statusFilter,
                            ));

                            $limit = is_int($input['limit'] ?? null) ? $input['limit'] : 50;
                            $offset = is_int($input['offset'] ?? null) ? $input['offset'] : 0;

                            return new OperationResult(
                                data: [
                                    'items' => array_slice($filtered, $offset, $limit),
                                    'total' => count($filtered),
                                    'limit' => $limit,
                                    'offset' => $offset,
                                    'counts' => $counts,
                                ],
                                dryRun: false,
                            );
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );

                $builder->singleton(
                    'test.op.proposal.get',
                    static fn(): OperationInterface => new class ($store) implements OperationInterface {
                        public function __construct(private readonly InMemoryProposalStore $store) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'proposal.get',
                                description: 'Get proposal',
                                inputSchema: [
                                    'type' => 'object',
                                    'required' => ['id'],
                                    'properties' => [
                                        'id' => ['type' => 'string', 'minLength' => 1],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: ['type' => 'object'],
                                requiredPermissions: ['proposal.read'],
                                mutatesState: false,
                                supportsDryRun: false,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            $id = is_string($input['id'] ?? null) ? $input['id'] : '';
                            /** @var array<string, array<string, mixed>> $all */
                            $all = $this->store->proposals;
                            if (!isset($all[$id])) {
                                throw new TestProposalNotFoundException(sprintf('Proposal "%s" was not found.', $id));
                            }

                            return new OperationResult(
                                data: ['proposal' => $all[$id]],
                                dryRun: false,
                                target: 'proposal:' . $id,
                            );
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );

                $builder->singleton(
                    'test.op.proposal.approve',
                    static fn(ContainerInterface $container): OperationInterface => new class ($store, $container, $onApprove) implements OperationInterface {
                        /**
                         * @param (Closure(string, array<string, mixed>, ExecutionContext): void)|null $onApprove
                         */
                        public function __construct(
                            private readonly InMemoryProposalStore $store,
                            private readonly ContainerInterface $container,
                            private readonly ?Closure $onApprove = null,
                        ) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'proposal.approve',
                                description: 'Approve proposal',
                                inputSchema: [
                                    'type' => 'object',
                                    'required' => ['id'],
                                    'properties' => [
                                        'id' => ['type' => 'string', 'minLength' => 1],
                                        'review_note' => ['type' => 'string', 'maxLength' => 1000],
                                        'force' => ['type' => 'boolean'],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: ['type' => 'object'],
                                requiredPermissions: ['proposal.review'],
                                mutatesState: true,
                                supportsDryRun: true,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            $id = is_string($input['id'] ?? null) ? $input['id'] : '';
                            if ($this->onApprove !== null) {
                                ($this->onApprove)($id, $input, $context);
                            }

                            $force = ($input['force'] ?? false) === true;
                            $reviewNote = is_string($input['review_note'] ?? null) ? $input['review_note'] : null;

                            /** @var array<string, array<string, mixed>> $all */
                            $all = $this->store->proposals;
                            if (!isset($all[$id])) {
                                throw new TestProposalNotFoundException(sprintf('Proposal "%s" was not found.', $id));
                            }

                            $proposal = $all[$id];
                            if (($proposal['status'] ?? null) !== 'pending') {
                                throw new CoreException(sprintf('Proposal "%s" is already decided (%s).', $id, is_string($proposal['status'] ?? null) ? $proposal['status'] : 'unknown'));
                            }

                            $bus = $this->container->get(OperationBus::class);
                            assert($bus instanceof OperationBus);

                            $operation = is_string($proposal['operation'] ?? null) ? $proposal['operation'] : '';
                            /** @var array<string, mixed> $opInput */
                            $opInput = is_array($proposal['input'] ?? null) ? $proposal['input'] : [];

                            $preview = $bus->execute(new OperationRequest(
                                operation: $operation,
                                input: $opInput,
                                context: new ExecutionContext(
                                    actor: $context->actor,
                                    correlationId: $context->correlationId,
                                    dryRun: true,
                                ),
                            ));

                            $expectedHash = is_string($proposal['before_hash'] ?? null) ? $proposal['before_hash'] : null;
                            $actualHash = $preview->beforeHash;
                            $stale = $expectedHash !== $actualHash;

                            if ($context->dryRun) {
                                return new OperationResult(
                                    data: [
                                        'proposal' => $proposal,
                                        'stale' => $stale,
                                        'expected_before_hash' => $expectedHash,
                                        'actual_before_hash' => $actualHash,
                                        'diff' => $preview->diff,
                                        'execution' => null,
                                    ],
                                    dryRun: true,
                                    diff: $preview->diff,
                                    target: 'proposal:' . $id,
                                    beforeHash: $actualHash,
                                    afterHash: $preview->afterHash,
                                );
                            }

                            if ($stale && !$force) {
                                throw new TestProposalConflictException(
                                    proposalId: $id,
                                    expectedBeforeHash: $expectedHash,
                                    actualBeforeHash: $actualHash,
                                    freshDiff: $preview->diff,
                                );
                            }

                            $liveResult = $bus->execute(new OperationRequest(
                                operation: $operation,
                                input: $opInput,
                                context: new ExecutionContext(
                                    actor: $context->actor,
                                    correlationId: $context->correlationId,
                                    dryRun: false,
                                ),
                            ));

                            $proposal['status'] = 'approved';
                            $proposal['reviewed_by'] = $context->actor->id();
                            $proposal['review_note'] = $reviewNote;
                            $proposal['applied_correlation_id'] = $context->correlationId;
                            $proposal['reviewed_at'] = '2026-11-25T12:30:00+00:00';
                            $proposal['updated_at'] = '2026-11-25T12:30:00+00:00';
                            $this->store->proposals[$id] = $proposal;

                            return new OperationResult(
                                data: [
                                    'proposal' => $proposal,
                                    'stale' => $stale,
                                    'expected_before_hash' => $expectedHash,
                                    'actual_before_hash' => $actualHash,
                                    'diff' => $liveResult->diff ?? $preview->diff,
                                    'execution' => ['data' => $liveResult->data],
                                ],
                                dryRun: false,
                                diff: $liveResult->diff ?? $preview->diff,
                                target: 'proposal:' . $id,
                            );
                        }
                    },
                    [OperationRegistry::OPERATION_TAG],
                );

                $builder->singleton(
                    'test.op.proposal.reject',
                    static fn(): OperationInterface => new class ($store) implements OperationInterface {
                        public function __construct(private readonly InMemoryProposalStore $store) {}

                        public function metadata(): OperationMetadata
                        {
                            return new OperationMetadata(
                                name: 'proposal.reject',
                                description: 'Reject proposal',
                                inputSchema: [
                                    'type' => 'object',
                                    'required' => ['id'],
                                    'properties' => [
                                        'id' => ['type' => 'string', 'minLength' => 1],
                                        'review_note' => ['type' => 'string', 'maxLength' => 1000],
                                    ],
                                    'additionalProperties' => false,
                                ],
                                outputSchema: ['type' => 'object'],
                                requiredPermissions: ['proposal.review'],
                                mutatesState: true,
                                supportsDryRun: false,
                            );
                        }

                        public function execute(array $input, ExecutionContext $context): OperationResult
                        {
                            $id = is_string($input['id'] ?? null) ? $input['id'] : '';
                            $reviewNote = is_string($input['review_note'] ?? null) ? $input['review_note'] : null;

                            /** @var array<string, array<string, mixed>> $all */
                            $all = $this->store->proposals;
                            if (!isset($all[$id])) {
                                throw new TestProposalNotFoundException(sprintf('Proposal "%s" was not found.', $id));
                            }

                            $proposal = $all[$id];
                            if (($proposal['status'] ?? null) !== 'pending') {
                                throw new CoreException(sprintf('Proposal "%s" is already decided (%s).', $id, is_string($proposal['status'] ?? null) ? $proposal['status'] : 'unknown'));
                            }

                            $proposal['status'] = 'rejected';
                            $proposal['reviewed_by'] = $context->actor->id();
                            $proposal['review_note'] = $reviewNote;
                            $proposal['reviewed_at'] = '2026-11-25T12:35:00+00:00';
                            $proposal['updated_at'] = '2026-11-25T12:35:00+00:00';
                            $this->store->proposals[$id] = $proposal;

                            return new OperationResult(
                                data: ['proposal' => $proposal],
                                dryRun: false,
                                target: 'proposal:' . $id,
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
            $proposalStubModule,
            new ThemeModule(),
            new FormModule(),
            new AdminModule(secureCookie: false),
        ]);
        $kernel->boot();

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        return [$kernel, $httpKernel];
    }

    private function createSeededStore(): InMemoryProposalStore
    {
        return new InMemoryProposalStore([
            'prop_cfg_1' => [
                'id' => 'prop_cfg_1',
                'operation' => 'config.set',
                'input' => [
                    'name' => 'admin.settings',
                    'data' => [
                        'theme' => 'default',
                        'brand_name' => 'Acme Editorial Portal',
                    ],
                ],
                'target' => 'admin.settings',
                'status' => 'pending',
                'display_label' => 'config.set (admin.settings)',
                'diff' => [
                    'created' => [],
                    'updated' => [
                        [
                            'name' => 'admin.settings',
                            'before' => ['theme' => 'default', 'brand_name' => 'PhrameCMS'],
                            'after' => ['theme' => 'default', 'brand_name' => 'Acme Editorial Portal'],
                        ],
                    ],
                    'deleted' => [],
                ],
                'before_hash' => null,
                'after_hash' => 'sha256_after_cfg_1',
                'reason' => 'Update site branding title <script>alert("prop")</script>',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-11-25T10:00:00+00:00',
                'updated_at' => '2026-11-25T10:00:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_ent_2' => [
                'id' => 'prop_ent_2',
                'operation' => 'entity.update',
                'input' => [
                    'id' => 'ent_article_1',
                    'fields' => ['title' => 'Launch Announcement'],
                ],
                'target' => 'ent_article_1',
                'status' => 'pending',
                'display_label' => 'Update Launch Announcement headline',
                'diff' => [
                    'before' => ['title' => 'Old Draft Title', 'state' => 'draft'],
                    'after' => ['title' => 'Launch Announcement', 'state' => 'draft'],
                ],
                'before_hash' => 'sha256_before_ent_2',
                'after_hash' => 'sha256_after_ent_2',
                'reason' => 'Polish article headline',
                'proposed_by' => 'usr_alice',
                'proposed_by_type' => ActorType::Human->value,
                'on_behalf_of' => null,
                'reviewed_by' => null,
                'review_note' => null,
                'applied_correlation_id' => null,
                'created_at' => '2026-11-25T09:30:00+00:00',
                'updated_at' => '2026-11-25T09:30:00+00:00',
                'reviewed_at' => null,
            ],
            'prop_rej_3' => [
                'id' => 'prop_rej_3',
                'operation' => 'config.set',
                'input' => ['name' => 'system.site', 'data' => ['name' => 'Bad']],
                'target' => 'system.site',
                'status' => 'rejected',
                'display_label' => 'config.set (system.site)',
                'diff' => null,
                'before_hash' => null,
                'after_hash' => null,
                'reason' => 'Rename site',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => 'usr_admin',
                'review_note' => 'Out of scope for this release.',
                'applied_correlation_id' => null,
                'created_at' => '2026-11-25T08:00:00+00:00',
                'updated_at' => '2026-11-25T08:15:00+00:00',
                'reviewed_at' => '2026-11-25T08:15:00+00:00',
            ],
            'prop_app_4' => [
                'id' => 'prop_app_4',
                'operation' => 'config.set',
                'input' => ['name' => 'admin.settings', 'data' => ['theme' => 'default', 'brand_name' => 'PhrameCMS']],
                'target' => 'admin.settings',
                'status' => 'approved',
                'display_label' => 'config.set (admin.settings)',
                'diff' => null,
                'before_hash' => null,
                'after_hash' => 'sha256_after_4',
                'reason' => 'Initial setup',
                'proposed_by' => 'tok_proposer_bot',
                'proposed_by_type' => ActorType::Agent->value,
                'on_behalf_of' => 'usr_alice',
                'reviewed_by' => 'usr_admin',
                'review_note' => 'Looks great, shipped!',
                'applied_correlation_id' => 'corr-live-applied-4',
                'created_at' => '2026-11-25T07:00:00+00:00',
                'updated_at' => '2026-11-25T07:10:00+00:00',
                'reviewed_at' => '2026-11-25T07:10:00+00:00',
            ],
        ]);
    }

    private function seedUsersRolesAndTokens(Kernel $kernel): void
    {
        $container = $kernel->container();
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $tokens = $container->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokens);

        $roles->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roles->save(new Role(id: 'role_viewer', name: 'proposal_viewer', label: 'Proposal Viewer', permissions: ['proposal.read']));
        $roles->save(new Role(id: 'role_none', name: 'none', label: 'No Permissions', permissions: []));

        $now = new DateTimeImmutable('2026-11-25T08:00:00Z', new DateTimeZone('UTC'));

        $users->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.test',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('admin-secret'),
        ));

        $users->save(new User(
            id: 'usr_alice',
            username: 'alice',
            email: 'alice@example.test',
            active: true,
            roleIds: ['role_viewer'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('alice-secret'),
        ));

        $users->save(new User(
            id: 'usr_viewer',
            username: 'proposal_viewer',
            email: 'viewer@example.test',
            active: true,
            roleIds: ['role_viewer'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('viewer-secret'),
        ));

        $users->save(new User(
            id: 'usr_noperms',
            username: 'no_perms',
            email: 'noperms@example.test',
            active: true,
            roleIds: ['role_none'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('noperms-secret'),
        ));

        $tokens->save(new AgentToken(
            id: 'tok_proposer_bot',
            name: 'editorial-proposer',
            tokenPrefix: 'phm_agent_prop',
            scopes: ['proposal.read', 'proposal.create', 'propose.config.write'],
            onBehalfOf: 'usr_alice',
            expiresAt: null,
            revokedAt: null,
            lastUsedAt: null,
            createdAt: $now,
            tokenHash: hash('sha256', 'phm_agent_dummy_proposal_token'),
        ));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(Kernel $kernel, string $username, string $password): array
    {
        $authenticator = $kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);
        $issued = $authenticator->loginWithPassword($username, $password);

        return [$issued->plaintextToken, $issued->session->csrfToken];
    }

    private function get(HttpKernel $httpKernel, string $pathAndQuery, string $sessionCookie): ResponseInterface
    {
        return $httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost' . $pathAndQuery)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(HttpKernel $httpKernel, string $path, string $sessionCookie, array $body): ResponseInterface
    {
        return $httpKernel->handle(
            $this->psr17
                ->createServerRequest('POST', 'http://localhost' . $path)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
                ->withParsedBody($body),
        );
    }

    private static function assertSecurityHeadersPresent(ResponseInterface $response): void
    {
        self::assertSame(AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY, $response->getHeaderLine('Content-Security-Policy'));
        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $response->getHeaderLine('Cache-Control'));
    }
}
