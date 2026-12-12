<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Operation\AuditListOperation;
use PhrameCms\User\Schema\UserSchemaInstaller;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;

final class AuditServerSideFilterIntegrationTest extends TestCase
{
    private Psr17Factory $psr17;

    /** @var list<array<string, mixed>> */
    private array $recordedInputs = [];

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->recordedInputs = [];
    }

    public function testMutationsOnlyWith260PrecedingReadsReturnsOlderMutationsAndExactTotals(): void
    {
        $kernel = $this->bootKernelWithAuditList(serverSideCapable: true);
        $this->seedUsersAndAgent($kernel);

        $auditLogger = $this->getAuditLogger($kernel);
        $base = new DateTimeImmutable('2026-12-01T10:00:00Z', new DateTimeZone('UTC'));

        // Seed 5 older mutations + 1 historical unregistered read (proposal.list)
        $auditLogger->record(new AuditRecord(
            id: 'aud_mut_1',
            occurredAt: $base->modify('+1 second'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'entity.update',
            target: 'entity:content:article:a1',
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-mut-1',
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_mut_2',
            occurredAt: $base->modify('+2 seconds'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'entity.update',
            target: 'entity:content:article:a2',
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-mut-2',
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_mut_3',
            occurredAt: $base->modify('+3 seconds'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'entity.update',
            target: 'entity:content:article:a3',
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-mut-3',
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_mut_4',
            occurredAt: $base->modify('+4 seconds'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'config.set',
            target: 'admin.settings',
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-appearance-1',
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_mut_5',
            occurredAt: $base->modify('+5 seconds'),
            actorId: 'tok_dev_agent',
            actorType: ActorType::Agent,
            onBehalfOf: 'usr_admin',
            sessionId: null,
            operation: 'role.create',
            target: 'role:escalated',
            dryRun: true,
            success: false,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-agent-denied-1',
            metadata: [
                'stage' => 'authorization',
                'exception' => AuthorizationException::class,
                'error' => 'Missing required permissions: role.admin.',
            ],
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_hist_read',
            occurredAt: $base->modify('+6 seconds'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'proposal.list',
            target: null,
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-hist-read',
        ));

        // Seed 260 newer read-only audit records (would completely push mutations out of a 200-row client-filtered batch)
        $readOps = ['config.get', 'config.list', 'entity.schema'];
        for ($i = 1; $i <= 260; ++$i) {
            $auditLogger->record(new AuditRecord(
                id: sprintf('aud_read_%03d', $i),
                occurredAt: $base->modify(sprintf('+%d seconds', 10 + $i)),
                actorId: 'usr_admin',
                actorType: ActorType::Human,
                onBehalfOf: null,
                sessionId: 'sess_1',
                operation: $readOps[$i % count($readOps)],
                target: null,
                dryRun: false,
                success: true,
                beforeHash: null,
                afterHash: null,
                correlationId: sprintf('corr-read-%03d', $i),
            ));
        }

        $cookie = $this->loginCookie($kernel, 'admin', 'admin-password');
        $this->recordedInputs = [];

        $response = $this->get($kernel, '/admin/audit?mutations_only=1', $cookie);
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();

        self::assertCount(1, $this->recordedInputs);
        $firstInput = $this->recordedInput(0);
        self::assertSame(50, $firstInput['limit'] ?? null);
        self::assertArrayNotHasKey('offset', $firstInput);
        $excludedOps = $firstInput['exclude_operations'] ?? null;
        self::assertIsArray($excludedOps);
        self::assertContains('config.get', $excludedOps);
        self::assertContains('config.list', $excludedOps);
        self::assertContains('entity.schema', $excludedOps);
        self::assertContains('proposal.list', $excludedOps);
        self::assertNotContains('entity.update', $excludedOps);
        self::assertNotContains('config.set', $excludedOps);
        self::assertNotContains('role.create', $excludedOps);

        // All 5 older mutations are visible despite 260 newer read rows
        self::assertStringContainsString('corr-mut-1', $html);
        self::assertStringContainsString('corr-mut-2', $html);
        self::assertStringContainsString('corr-mut-3', $html);
        self::assertStringContainsString('corr-appearance-1', $html);
        self::assertStringContainsString('corr-agent-denied-1', $html);
        self::assertStringNotContainsString('corr-read-260', $html);
        self::assertStringNotContainsString('corr-hist-read', $html);

        // Accurate server-side total and KPI counts
        self::assertStringContainsString('Showing 5 records (limit 50)', $html);
        self::assertStringContainsString('of 5 total · Limit 50', $html);
        self::assertStringContainsString('1–5 of 5 total', $html);
        self::assertMatchesRegularExpression('/Shown Records<\/p>\s*<p class="kpi-value">5<\/p>/', $html);
        self::assertMatchesRegularExpression('/AI Agent Actions<\/p>\s*<p class="kpi-value">1<\/p>/', $html);
        self::assertMatchesRegularExpression('/Denied \/ Failed<\/p>\s*<p class="kpi-value">1<\/p>/', $html);
        self::assertMatchesRegularExpression('/Dry-Run Executions<\/p>\s*<p class="kpi-value">1<\/p>/', $html);
        self::assertStringNotContainsString('On this page', $html);
    }

    public function testServerSideFiltersPaginationAndEdgeCases(): void
    {
        $kernel = $this->bootKernelWithAuditList(serverSideCapable: true);
        $this->seedUsersAndAgent($kernel);

        $auditLogger = $this->getAuditLogger($kernel);
        $base = new DateTimeImmutable('2026-12-01T11:00:00Z', new DateTimeZone('UTC'));

        for ($i = 1; $i <= 5; ++$i) {
            $auditLogger->record(new AuditRecord(
                id: sprintf('aud_h_%d', $i),
                occurredAt: $base->modify(sprintf('+%d seconds', $i)),
                actorId: 'usr_admin',
                actorType: ActorType::Human,
                onBehalfOf: null,
                sessionId: 'sess_1',
                operation: 'entity.update',
                target: 'entity:content:article:' . $i,
                dryRun: false,
                success: true,
                beforeHash: null,
                afterHash: null,
                correlationId: 'corr-human-' . $i,
            ));
        }

        $auditLogger->record(new AuditRecord(
            id: 'aud_agent_denied',
            occurredAt: $base->modify('+6 seconds'),
            actorId: 'tok_dev_agent',
            actorType: ActorType::Agent,
            onBehalfOf: 'usr_admin',
            sessionId: null,
            operation: 'role.create',
            target: 'role:bad',
            dryRun: true,
            success: false,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-agent-target',
            metadata: [
                'stage' => 'authorization',
                'exception' => AuthorizationException::class,
                'error' => 'Missing required permissions: role.admin.',
            ],
        ));

        for ($i = 1; $i <= 250; ++$i) {
            $auditLogger->record(new AuditRecord(
                id: sprintf('aud_noise_%03d', $i),
                occurredAt: $base->modify(sprintf('+%d seconds', 20 + $i)),
                actorId: 'usr_admin',
                actorType: ActorType::Human,
                onBehalfOf: null,
                sessionId: 'sess_1',
                operation: 'config.get',
                target: null,
                dryRun: false,
                success: true,
                beforeHash: null,
                afterHash: null,
                correlationId: sprintf('corr-noise-%03d', $i),
            ));
        }

        $adminCookie = $this->loginCookie($kernel, 'admin', 'admin-password');

        // 1. Push actor_type, success=false, correlation_id, and exclude_operations directly to audit.list
        $this->recordedInputs = [];
        $filteredResp = $this->get(
            $kernel,
            '/admin/audit?actor_type=agent&outcome=denied&correlation_id=corr-agent-target&mutations_only=1',
            $adminCookie,
        );
        self::assertSame(200, $filteredResp->getStatusCode());
        $filteredHtml = (string) $filteredResp->getBody();

        self::assertCount(1, $this->recordedInputs);
        $filteredInput = $this->recordedInput(0);
        self::assertSame('agent', $filteredInput['actor_type'] ?? null);
        self::assertFalse($filteredInput['success'] ?? null);
        self::assertSame('corr-agent-target', $filteredInput['correlation_id'] ?? null);
        self::assertArrayHasKey('exclude_operations', $filteredInput);
        self::assertSame(50, $filteredInput['limit'] ?? null);
        self::assertStringContainsString('corr-agent-target', $filteredHtml);
        self::assertStringContainsString('of 1 total · Limit 50', $filteredHtml);

        // 2. outcome=success pushes success=true
        $this->recordedInputs = [];
        $successResp = $this->get($kernel, '/admin/audit?outcome=success&mutations_only=1', $adminCookie);
        self::assertSame(200, $successResp->getStatusCode());
        self::assertTrue($this->recordedInput(0)['success'] ?? null);
        self::assertStringContainsString('of 5 total · Limit 50', (string) $successResp->getBody());
        self::assertStringNotContainsString('corr-agent-target', (string) $successResp->getBody());

        // 3. Explicit mutating operation omits exclude_operations and uses server-side total
        $this->recordedInputs = [];
        $opResp = $this->get($kernel, '/admin/audit?operation=entity.update&mutations_only=1', $adminCookie);
        self::assertSame(200, $opResp->getStatusCode());
        $opInput = $this->recordedInput(0);
        self::assertSame('entity.update', $opInput['operation'] ?? null);
        self::assertArrayNotHasKey('exclude_operations', $opInput);
        self::assertStringContainsString('of 5 total · Limit 50', (string) $opResp->getBody());

        // 4. Explicit read-only operation with forced mutations_only=1 falls back to client filter and omits misleading total
        $this->recordedInputs = [];
        $forcedReadResp = $this->get($kernel, '/admin/audit?operation=config.get&mutations_only=1', $adminCookie);
        self::assertSame(200, $forcedReadResp->getStatusCode());
        $forcedReadHtml = (string) $forcedReadResp->getBody();
        $forcedReadInput = $this->recordedInput(0);
        self::assertSame('config.get', $forcedReadInput['operation'] ?? null);
        self::assertSame(200, $forcedReadInput['limit'] ?? null);
        self::assertArrayNotHasKey('exclude_operations', $forcedReadInput);
        self::assertStringContainsString('No audit records match the current filters.', $forcedReadHtml);
        self::assertStringNotContainsString('of 250 total', $forcedReadHtml);

        // 5. Multi-page server-side offset pagination preserves filters and renders accurate ranges
        $this->recordedInputs = [];
        $page1Resp = $this->get($kernel, '/admin/audit?mutations_only=1&limit=2', $adminCookie);
        self::assertSame(200, $page1Resp->getStatusCode());
        $page1Html = (string) $page1Resp->getBody();
        $page1Input = $this->recordedInput(0);
        self::assertSame(2, $page1Input['limit'] ?? null);
        self::assertArrayNotHasKey('offset', $page1Input);
        self::assertStringContainsString('Showing 2 records (limit 2)', $page1Html);
        self::assertStringContainsString('1–2 of 6 total', $page1Html);
        self::assertStringContainsString('of 6 total · Limit 2', $page1Html);
        self::assertStringContainsString('On this page', $page1Html);
        self::assertStringContainsString('Page 1 of 3', $page1Html);
        self::assertStringContainsString('href="/admin/audit?limit=2&amp;mutations_only=1&amp;offset=2"', $page1Html);
        self::assertStringNotContainsString('>Previous</a>', $page1Html);

        $this->recordedInputs = [];
        $page2Resp = $this->get($kernel, '/admin/audit?mutations_only=1&limit=2&offset=2', $adminCookie);
        self::assertSame(200, $page2Resp->getStatusCode());
        $page2Html = (string) $page2Resp->getBody();
        $page2Input = $this->recordedInput(0);
        self::assertSame(2, $page2Input['limit'] ?? null);
        self::assertSame(2, $page2Input['offset'] ?? null);
        self::assertStringContainsString('3–4 of 6 total', $page2Html);
        self::assertStringContainsString('Page 2 of 3', $page2Html);
        self::assertStringContainsString('href="/admin/audit?limit=2&amp;mutations_only=1">Previous</a>', $page2Html);
        self::assertStringContainsString('href="/admin/audit?limit=2&amp;mutations_only=1&amp;offset=4">Next</a>', $page2Html);

        $this->recordedInputs = [];
        $page3Resp = $this->get($kernel, '/admin/audit?mutations_only=1&limit=2&offset=4', $adminCookie);
        self::assertSame(200, $page3Resp->getStatusCode());
        $page3Html = (string) $page3Resp->getBody();
        self::assertSame(4, $this->recordedInput(0)['offset'] ?? null);
        self::assertStringContainsString('5–6 of 6 total', $page3Html);
        self::assertStringContainsString('Page 3 of 3', $page3Html);
        self::assertStringContainsString('href="/admin/audit?limit=2&amp;mutations_only=1&amp;offset=2">Previous</a>', $page3Html);
        self::assertStringNotContainsString('>Next</a>', $page3Html);

        // Out-of-range offset renders 0 rows with total and Previous link
        $outOfRangeResp = $this->get($kernel, '/admin/audit?mutations_only=1&limit=2&offset=20', $adminCookie);
        self::assertSame(200, $outOfRangeResp->getStatusCode());
        $outOfRangeHtml = (string) $outOfRangeResp->getBody();
        self::assertStringContainsString('6 total', $outOfRangeHtml);
        self::assertStringContainsString('No audit records match the current filters.', $outOfRangeHtml);
        self::assertStringContainsString('>Previous</a>', $outOfRangeHtml);

        // Zero matching records with server-side total renders 0 total and hides pagination
        $zeroMatchResp = $this->get($kernel, '/admin/audit?actor_type=system&mutations_only=1', $adminCookie);
        self::assertSame(200, $zeroMatchResp->getStatusCode());
        $zeroMatchHtml = (string) $zeroMatchResp->getBody();
        self::assertStringContainsString('0 total', $zeroMatchHtml);
        self::assertStringNotContainsString('aria-label="Pagination"', $zeroMatchHtml);

        // Whitespace-padded offset parses cleanly; invalid offset degrades cleanly to 0
        $this->recordedInputs = [];
        $paddedOffsetResp = $this->get($kernel, '/admin/audit?mutations_only=1&limit=2&offset=%202%20', $adminCookie);
        self::assertSame(200, $paddedOffsetResp->getStatusCode());
        self::assertSame(2, $this->recordedInput(0)['offset'] ?? null);

        $this->recordedInputs = [];
        $invalidOffsetResp = $this->get($kernel, '/admin/audit?mutations_only=1&limit=2&offset=-5', $adminCookie);
        self::assertSame(200, $invalidOffsetResp->getStatusCode());
        self::assertArrayNotHasKey('offset', $this->recordedInput(0));

        // 6. Auditor without user.read/agent_token.read filtering by display label ("dev-agent")
        //    pushes exclude_operations into fallback query so 250+ reads do not hide the agent mutation
        $auditorCookie = $this->loginCookie($kernel, 'auditor', 'auditor-password');
        $this->recordedInputs = [];
        $fallbackResp = $this->get($kernel, '/admin/audit?actor_id=dev-agent&mutations_only=1', $auditorCookie);
        self::assertSame(200, $fallbackResp->getStatusCode());
        $fallbackHtml = (string) $fallbackResp->getBody();
        self::assertCount(2, $this->recordedInputs);
        $fallbackInput = $this->recordedInput(1);
        self::assertArrayHasKey('exclude_operations', $fallbackInput);
        self::assertArrayNotHasKey('actor_id', $fallbackInput);
        self::assertStringContainsString('corr-agent-target', $fallbackHtml);
        self::assertStringNotContainsString('of 6 total', $fallbackHtml);

        // 7. ValidationException (overlong correlation_id) renders 422 cleanly
        $overlongCorrResp = $this->get($kernel, '/admin/audit?correlation_id=' . str_repeat('c', 200), $adminCookie);
        self::assertSame(422, $overlongCorrResp->getStatusCode());
        self::assertStringContainsString('Audit query failed:', (string) $overlongCorrResp->getBody());
    }

    public function testDashboardPushesServerSideFiltersSo260ReadRecordsDoNotHideAgentMutationsOrDenials(): void
    {
        $kernel = $this->bootKernelWithAuditList(serverSideCapable: true);
        $this->seedUsersAndAgent($kernel);

        $auditLogger = $this->getAuditLogger($kernel);
        $base = new DateTimeImmutable('2026-12-01T12:00:00Z', new DateTimeZone('UTC'));

        // Seed 2 older allowed agent mutations + 1 older denied RBAC agent mutation + 1 non-RBAC validation failure
        $auditLogger->record(new AuditRecord(
            id: 'aud_dash_a1',
            occurredAt: $base->modify('+1 second'),
            actorId: 'tok_dev_agent',
            actorType: ActorType::Agent,
            onBehalfOf: 'usr_admin',
            sessionId: null,
            operation: 'entity.update',
            target: 'entity:content:article:dash-1',
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-dash-a1',
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_dash_a2',
            occurredAt: $base->modify('+2 seconds'),
            actorId: 'tok_dev_agent',
            actorType: ActorType::Agent,
            onBehalfOf: 'usr_admin',
            sessionId: null,
            operation: 'config.set',
            target: 'site.name',
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-dash-a2',
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_dash_denied',
            occurredAt: $base->modify('+3 seconds'),
            actorId: 'tok_dev_agent',
            actorType: ActorType::Agent,
            onBehalfOf: 'usr_admin',
            sessionId: null,
            operation: 'role.create',
            target: 'role:forbidden',
            dryRun: false,
            success: false,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-dash-denied',
            metadata: [
                'stage' => 'authorization',
                'exception' => AuthorizationException::class,
                'error' => 'Missing required permissions: role.admin.',
            ],
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_dash_val_err',
            occurredAt: $base->modify('+4 seconds'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'user.create',
            target: null,
            dryRun: false,
            success: false,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-dash-val',
            metadata: [
                'stage' => 'validation',
                'error' => 'Invalid email format.',
            ],
        ));

        // Seed 260 newer read-only audit rows (including agent reads)
        for ($i = 1; $i <= 260; ++$i) {
            $auditLogger->record(new AuditRecord(
                id: sprintf('aud_dash_read_%03d', $i),
                occurredAt: $base->modify(sprintf('+%d seconds', 10 + $i)),
                actorId: $i % 2 === 0 ? 'tok_dev_agent' : 'usr_admin',
                actorType: $i % 2 === 0 ? ActorType::Agent : ActorType::Human,
                onBehalfOf: $i % 2 === 0 ? 'usr_admin' : null,
                sessionId: null,
                operation: $i % 2 === 0 ? 'entity.schema' : 'config.get',
                target: null,
                dryRun: false,
                success: true,
                beforeHash: null,
                afterHash: null,
                correlationId: sprintf('corr-dash-read-%03d', $i),
            ));
        }

        $cookie = $this->loginCookie($kernel, 'admin', 'admin-password');
        $this->recordedInputs = [];

        $resp = $this->get($kernel, '/admin', $cookie);
        self::assertSame(200, $resp->getStatusCode());
        $html = (string) $resp->getBody();

        self::assertCount(2, $this->recordedInputs);
        $agentInput = $this->recordedInput(0);
        $deniedInput = $this->recordedInput(1);
        self::assertSame('agent', $agentInput['actor_type'] ?? null);
        self::assertSame(10, $agentInput['limit'] ?? null);
        self::assertArrayHasKey('exclude_operations', $agentInput);
        self::assertFalse($deniedInput['success'] ?? null);
        self::assertSame(200, $deniedInput['limit'] ?? null);

        self::assertMatchesRegularExpression('/AI Agent Mutations<\/p>\s*<p class="kpi-value">3<\/p>/', $html);
        self::assertMatchesRegularExpression('/Denied RBAC Attempts<\/p>\s*<p class="kpi-value">1<\/p>/', $html);
        self::assertStringContainsString('entity:content:article:dash-1', $html);
        self::assertStringContainsString('role.create', $html);
        self::assertStringNotContainsString('Invalid email format.', $html);

        // Unprivileged user without audit.read gracefully degrades even with server-side audit.list
        $limitedCookie = $this->loginCookie($kernel, 'limited', 'limited-password');
        $limitedResp = $this->get($kernel, '/admin', $limitedCookie);
        self::assertSame(200, $limitedResp->getStatusCode());
        self::assertStringContainsString('Audit activity is unavailable', (string) $limitedResp->getBody());
    }

    public function testLegacyAuditListSchemaFallsBackToClientSideFilteringWithoutUnsupportedParams(): void
    {
        $kernel = $this->bootKernelWithAuditList(serverSideCapable: false);
        $this->seedUsersAndAgent($kernel);

        $auditLogger = $this->getAuditLogger($kernel);
        $base = new DateTimeImmutable('2026-12-01T13:00:00Z', new DateTimeZone('UTC'));

        $auditLogger->record(new AuditRecord(
            id: 'aud_leg_1',
            occurredAt: $base->modify('+1 second'),
            actorId: 'tok_dev_agent',
            actorType: ActorType::Agent,
            onBehalfOf: 'usr_admin',
            sessionId: null,
            operation: 'role.create',
            target: 'role:legacy',
            dryRun: false,
            success: false,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-legacy-hit',
            metadata: [
                'stage' => 'authorization',
                'exception' => AuthorizationException::class,
                'error' => 'Missing required permissions: role.admin.',
            ],
        ));
        $auditLogger->record(new AuditRecord(
            id: 'aud_leg_read',
            occurredAt: $base->modify('+2 seconds'),
            actorId: 'usr_admin',
            actorType: ActorType::Human,
            onBehalfOf: null,
            sessionId: 'sess_1',
            operation: 'config.get',
            target: null,
            dryRun: false,
            success: true,
            beforeHash: null,
            afterHash: null,
            correlationId: 'corr-legacy-read',
        ));

        $cookie = $this->loginCookie($kernel, 'admin', 'admin-password');
        $this->recordedInputs = [];

        $auditResp = $this->get(
            $kernel,
            '/admin/audit?actor_type=agent&outcome=denied&correlation_id=corr-legacy-hit&mutations_only=1&offset=2',
            $cookie,
        );
        self::assertSame(200, $auditResp->getStatusCode());
        $auditHtml = (string) $auditResp->getBody();

        self::assertCount(1, $this->recordedInputs);
        self::assertSame(['limit' => 200], $this->recordedInput(0));
        self::assertStringContainsString('corr-legacy-hit', $auditHtml);
        self::assertStringNotContainsString('corr-legacy-read', $auditHtml);
        self::assertStringContainsString('Showing 1 record (limit 50)', $auditHtml);
        self::assertStringNotContainsString('Page 1 of', $auditHtml);

        $this->recordedInputs = [];
        $dashResp = $this->get($kernel, '/admin', $cookie);
        self::assertSame(200, $dashResp->getStatusCode());
        $dashHtml = (string) $dashResp->getBody();

        self::assertCount(1, $this->recordedInputs);
        self::assertSame(['limit' => 200], $this->recordedInput(0));
        self::assertMatchesRegularExpression('/AI Agent Mutations<\/p>\s*<p class="kpi-value">1<\/p>/', $dashHtml);
        self::assertMatchesRegularExpression('/Denied RBAC Attempts<\/p>\s*<p class="kpi-value">1<\/p>/', $dashHtml);
    }

    /**
     * @return array<string, mixed>
     */
    private function recordedInput(int $index): array
    {
        self::assertArrayHasKey($index, $this->recordedInputs);

        return $this->recordedInputs[$index];
    }

    private function bootKernelWithAuditList(bool $serverSideCapable): Kernel
    {
        $onExecute = function (array $input): void {
            /** @var array<string, mixed> $input */
            $this->recordedInputs[] = $input;
        };

        $overrideModule = new class ($serverSideCapable, $onExecute) implements ModuleInterface {
            /**
             * @param Closure(array<string, mixed>): void $onExecute
             */
            public function __construct(
                private readonly bool $serverSideCapable,
                private readonly Closure $onExecute,
            ) {}

            public function name(): string
            {
                return 'test.audit_list_override';
            }

            public function dependencies(): array
            {
                return [UserModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $serverSideCapable = $this->serverSideCapable;
                $onExecute = $this->onExecute;

                $builder->singleton(
                    AuditListOperation::class,
                    static function (ContainerInterface $container) use ($serverSideCapable, $onExecute): OperationInterface {
                        $connection = $container->get(ConnectionInterface::class);
                        assert($connection instanceof ConnectionInterface);

                        return new class ($connection, $serverSideCapable, $onExecute) implements OperationInterface {
                            /**
                             * @param Closure(array<string, mixed>): void $onExecute
                             */
                            public function __construct(
                                private readonly ConnectionInterface $connection,
                                private readonly bool $serverSideCapable,
                                private readonly Closure $onExecute,
                            ) {}

                            public function metadata(): OperationMetadata
                            {
                                $properties = [
                                    'limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 200],
                                    'actor_id' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                                    'operation' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
                                ];

                                if ($this->serverSideCapable) {
                                    $properties['offset'] = ['type' => 'integer', 'minimum' => 0];
                                    $properties['actor_type'] = [
                                        'type' => ['string', 'null'],
                                        'enum' => [ActorType::Human->value, ActorType::Agent->value, ActorType::System->value, null],
                                    ];
                                    $properties['success'] = ['type' => ['boolean', 'null']];
                                    $properties['correlation_id'] = ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191];
                                    $properties['exclude_operations'] = [
                                        'type' => ['array', 'null'],
                                        'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
                                    ];
                                }

                                return new OperationMetadata(
                                    name: AuditListOperation::NAME,
                                    description: 'Test audit.list operation.',
                                    inputSchema: [
                                        'type' => 'object',
                                        'properties' => $properties,
                                        'additionalProperties' => false,
                                    ],
                                    outputSchema: ['type' => 'object'],
                                    requiredPermissions: ['audit.read'],
                                    mutatesState: false,
                                    supportsDryRun: false,
                                );
                            }

                            public function execute(array $input, ExecutionContext $context): OperationResult
                            {
                                ($this->onExecute)($input);

                                $limit = is_int($input['limit'] ?? null) ? $input['limit'] : 50;
                                $offset = $this->serverSideCapable && is_int($input['offset'] ?? null) ? $input['offset'] : 0;

                                $buildQuery = function () use ($input): QueryBuilderInterface {
                                    $builder = $this->connection->query()->table(UserSchemaInstaller::TABLE_AUDIT_LOG);

                                    if (is_string($input['actor_id'] ?? null) && $input['actor_id'] !== '') {
                                        $builder->andWhere('actor_id', '=', $input['actor_id']);
                                    }
                                    if (is_string($input['operation'] ?? null) && $input['operation'] !== '') {
                                        $builder->andWhere('operation', '=', $input['operation']);
                                    }

                                    if ($this->serverSideCapable) {
                                        if (is_string($input['actor_type'] ?? null) && $input['actor_type'] !== '') {
                                            $builder->andWhere('actor_type', '=', $input['actor_type']);
                                        }
                                        if (is_bool($input['success'] ?? null)) {
                                            $builder->andWhere('success', '=', $input['success']);
                                        }
                                        if (is_string($input['correlation_id'] ?? null) && $input['correlation_id'] !== '') {
                                            $builder->andWhere('correlation_id', '=', $input['correlation_id']);
                                        }
                                        if (is_array($input['exclude_operations'] ?? null)) {
                                            foreach ($input['exclude_operations'] as $excluded) {
                                                if (is_string($excluded) && $excluded !== '') {
                                                    $builder->andWhere('operation', '!=', $excluded);
                                                }
                                            }
                                        }
                                    }

                                    return $builder;
                                };

                                $total = $buildQuery()->count();
                                $rows = $buildQuery()
                                    ->orderBy('occurred_at', 'DESC')
                                    ->orderBy('seq', 'DESC')
                                    ->limit($limit)
                                    ->offset($offset)
                                    ->get();

                                $items = [];
                                foreach ($rows as $row) {
                                    $rawMeta = is_string($row['metadata'] ?? null) ? $row['metadata'] : '{}';
                                    $decodedMeta = json_decode($rawMeta, true);
                                    $occurredAt = is_string($row['occurred_at'] ?? null) ? $row['occurred_at'] : '';
                                    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $occurredAt, new DateTimeZone('UTC'));

                                    $items[] = [
                                        'id' => is_string($row['id'] ?? null) ? $row['id'] : '',
                                        'occurred_at' => $parsedDate !== false ? $parsedDate->format(DateTimeInterface::ATOM) : $occurredAt,
                                        'actor_id' => is_string($row['actor_id'] ?? null) ? $row['actor_id'] : '',
                                        'actor_type' => is_string($row['actor_type'] ?? null) ? $row['actor_type'] : '',
                                        'on_behalf_of' => is_string($row['on_behalf_of'] ?? null) ? $row['on_behalf_of'] : null,
                                        'session_id' => is_string($row['session_id'] ?? null) ? $row['session_id'] : null,
                                        'operation' => is_string($row['operation'] ?? null) ? $row['operation'] : '',
                                        'target' => is_string($row['target'] ?? null) ? $row['target'] : null,
                                        'dry_run' => (bool) ($row['dry_run'] ?? false),
                                        'success' => (bool) ($row['success'] ?? false),
                                        'before_hash' => is_string($row['before_hash'] ?? null) ? $row['before_hash'] : null,
                                        'after_hash' => is_string($row['after_hash'] ?? null) ? $row['after_hash'] : null,
                                        'correlation_id' => is_string($row['correlation_id'] ?? null) ? $row['correlation_id'] : null,
                                        'metadata' => is_array($decodedMeta) ? $decodedMeta : [],
                                    ];
                                }

                                $data = [
                                    'records' => $items,
                                    'count' => count($items),
                                    'limit' => $limit,
                                ];
                                if ($this->serverSideCapable) {
                                    $data['total'] = $total;
                                    $data['offset'] = $offset;
                                }

                                return new OperationResult(data: $data, dryRun: false);
                            }
                        };
                    },
                    [OperationRegistry::OPERATION_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new RoutingModule(),
            new ConfigModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(secureCookie: false),
            $overrideModule,
        ]);
        $kernel->boot();

        return $kernel;
    }

    private function seedUsersAndAgent(Kernel $kernel): void
    {
        $container = $kernel->container();
        $roleRepo = $container->get(RoleRepositoryInterface::class);
        $userRepo = $container->get(UserRepositoryInterface::class);
        $tokenRepo = $container->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokenRepo);

        $now = new DateTimeImmutable('2026-12-01T09:00:00Z', new DateTimeZone('UTC'));

        $roleRepo->save(new Role(id: 'role_admin', name: 'admin', label: 'Administrator', permissions: ['*']));
        $roleRepo->save(new Role(id: 'role_auditor', name: 'auditor', label: 'Auditor', permissions: ['audit.read']));
        $roleRepo->save(new Role(id: 'role_limited', name: 'limited', label: 'Limited', permissions: ['schema.read']));

        $userRepo->save(new User(
            id: 'usr_admin',
            username: 'admin',
            email: 'admin@example.com',
            active: true,
            roleIds: ['role_admin'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('admin-password'),
        ));
        $userRepo->save(new User(
            id: 'usr_auditor',
            username: 'auditor',
            email: 'auditor@example.com',
            active: true,
            roleIds: ['role_auditor'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('auditor-password'),
        ));
        $userRepo->save(new User(
            id: 'usr_limited',
            username: 'limited',
            email: 'limited@example.com',
            active: true,
            roleIds: ['role_limited'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('limited-password'),
        ));

        $tokenRepo->save(new AgentToken(
            id: 'tok_dev_agent',
            name: 'dev-agent',
            tokenPrefix: 'phm_agent_1234',
            scopes: ['schema.read'],
            onBehalfOf: 'usr_admin',
            expiresAt: null,
            revokedAt: null,
            lastUsedAt: null,
            createdAt: $now,
            tokenHash: hash('sha256', 'phm_agent_dummy_secret_for_audit_filter_test'),
        ));
    }

    private function getAuditLogger(Kernel $kernel): AuditLoggerInterface
    {
        $logger = $kernel->container()->get(AuditLoggerInterface::class);
        self::assertInstanceOf(AuditLoggerInterface::class, $logger);

        return $logger;
    }

    private function loginCookie(Kernel $kernel, string $username, string $password): string
    {
        $authenticator = $kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        return $authenticator->loginWithPassword($username, $password)->plaintextToken;
    }

    private function get(Kernel $kernel, string $pathAndQuery, string $cookie): ResponseInterface
    {
        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        return $httpKernel->handle(
            $this->psr17
                ->createServerRequest('GET', 'http://localhost' . $pathAndQuery)
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $cookie]),
        );
    }
}
