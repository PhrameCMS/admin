<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AccessAdminController;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AgentTokenAdminController;
use PhrameCms\Admin\Http\AuditAdminController;
use PhrameCms\Admin\Tests\Support\TestPasswordHasher;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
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
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;
use SensitiveParameter;

final class AccessAuditAdminIntegrationTest extends TestCase
{
    private Kernel $kernel;
    private HttpKernel $httpKernel;
    private OperationBus $operationBus;
    private TokenAuthenticatorInterface $tokenAuthenticator;
    private AgentTokenRepositoryInterface $agentTokenRepository;
    private AuditLoggerInterface $auditLogger;
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();

        $this->kernel = new Kernel(
            modules: [
                new DatabaseModule('memory'),
                new RoutingModule(),
                new ConfigModule(),
                new UserModule(),
                new EntityModule(),
                new ThemeModule(),
                new FormModule(),
                new AdminModule(secureCookie: false),
            ],
            auditReadOperations: true,
        );
        $this->kernel->boot();

        $container = $this->kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->httpKernel = $httpKernel;

        $operationBus = $container->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $operationBus);
        $this->operationBus = $operationBus;

        $tokenAuth = $container->get(TokenAuthenticatorInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $tokenAuth);
        $this->tokenAuthenticator = $tokenAuth;

        $tokenRepo = $container->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokenRepo);
        $this->agentTokenRepository = $tokenRepo;

        $auditLogger = $container->get(AuditLoggerInterface::class);
        self::assertInstanceOf(AuditLoggerInterface::class, $auditLogger);
        $this->auditLogger = $auditLogger;

        $this->seedUsersAndRoles();
    }

    public function testUsersRolesAndAgentTokensFullLifecycle(): void
    {
        // Unauthenticated requests redirect to /admin/login with security headers.
        foreach (['/admin/users', '/admin/roles', '/admin/agent-tokens', '/admin/audit'] as $protectedPath) {
            $unauthResp = $this->httpKernel->handle(
                $this->psr17->createServerRequest('GET', 'http://localhost' . $protectedPath),
            );
            self::assertSame(302, $unauthResp->getStatusCode(), $protectedPath);
            self::assertSame('/admin/login', $unauthResp->getHeaderLine('Location'));
            self::assertSecurityHeadersPresent($unauthResp);
        }

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. Create a new RBAC role via POST /admin/roles/create
        $rolesResp = $this->get('/admin/roles', $cookie);
        self::assertSame(200, $rolesResp->getStatusCode());
        self::assertSecurityHeadersPresent($rolesResp);
        self::assertStringContainsString('Administrator', (string) $rolesResp->getBody());

        $createRoleResp = $this->post('/admin/roles/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'content_editor',
            'label' => 'Content Editor',
            'permissions' => ['schema.read', 'entity.content.read'],
            'custom_permissions' => "entity.content.article.create, entity.content.article.update\nschema.read",
        ]);
        self::assertSame(302, $createRoleResp->getStatusCode());
        self::assertSame('/admin/roles?status=role_created', $createRoleResp->getHeaderLine('Location'));

        $rolesAfterResp = $this->get('/admin/roles?status=role_created', $cookie);
        self::assertSame(200, $rolesAfterResp->getStatusCode());
        $rolesHtml = (string) $rolesAfterResp->getBody();
        self::assertStringContainsString('Role created successfully.', $rolesHtml);
        self::assertStringContainsString('Content Editor', $rolesHtml);
        self::assertStringContainsString('content_editor', $rolesHtml);
        self::assertStringContainsString('entity.content.article.create', $rolesHtml);

        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        $editorRole = $roleRepo->findByName('content_editor');
        self::assertNotNull($editorRole);

        // Duplicate role returns 422 with sticky form values
        $dupRoleResp = $this->post('/admin/roles/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'content_editor',
            'label' => 'Duplicate Editor',
            'permissions' => ['schema.read'],
            'custom_permissions' => 'audit.read',
        ]);
        self::assertSame(422, $dupRoleResp->getStatusCode());
        $dupRoleHtml = (string) $dupRoleResp->getBody();
        self::assertStringContainsString('already exists', $dupRoleHtml);
        self::assertStringContainsString('Duplicate Editor', $dupRoleHtml);

        // Invalid empty role returns 422 validation error
        $invalidRoleResp = $this->post('/admin/roles/create', $cookie, [
            '_csrf' => $csrf,
            'name' => '',
            'label' => '',
        ]);
        self::assertSame(422, $invalidRoleResp->getStatusCode());

        // 2. Create human user via POST /admin/users/create (form-urlencoded stream body)
        $usersResp = $this->get('/admin/users', $cookie);
        self::assertSame(200, $usersResp->getStatusCode());
        self::assertSecurityHeadersPresent($usersResp);
        $usersBody = (string) $usersResp->getBody();
        self::assertStringContainsString('admin@example.com', $usersBody);
        self::assertStringContainsString('class="admin-table users-table"', $usersBody);
        self::assertMatchesRegularExpression(
            '/<td class="admin-time-cell"><time datetime="[^"]+" title="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC" class="admin-time">[A-Z][a-z]{2} \d{1,2}, \d{4} · \d{2}:\d{2}<\/time><\/td>/',
            $usersBody,
        );
        self::assertDoesNotMatchRegularExpression('/<td>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $usersBody);

        $createUserResp = $this->postUrlEncoded('/admin/users/create', $cookie, [
            '_csrf' => $csrf,
            'username' => 'alice',
            'email' => 'alice@example.com',
            'password' => 'super-secret-pass-99',
            'active' => '1',
        ]);
        self::assertSame(302, $createUserResp->getStatusCode());
        self::assertSame('/admin/users?status=user_created', $createUserResp->getHeaderLine('Location'));

        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);
        $alice = $userRepo->findByUsername('alice');
        self::assertNotNull($alice);
        self::assertSame([], $alice->roleIds);
        self::assertTrue($alice->active);

        // Validation failure never echoes password back in HTML
        $invalidUserResp = $this->post('/admin/users/create', $cookie, [
            '_csrf' => $csrf,
            'username' => 'baduser',
            'email' => 'not-an-email',
            'password' => 'do-not-echo-this-secret',
            'active' => '0',
        ]);
        self::assertSame(422, $invalidUserResp->getStatusCode());
        $invalidUserHtml = (string) $invalidUserResp->getBody();
        self::assertStringContainsString('baduser', $invalidUserHtml);
        self::assertStringNotContainsString('do-not-echo-this-secret', $invalidUserHtml);

        // Duplicate username returns 422
        $dupUserResp = $this->post('/admin/users/create', $cookie, [
            '_csrf' => $csrf,
            'username' => 'alice',
            'email' => 'alice2@example.com',
        ]);
        self::assertSame(422, $dupUserResp->getStatusCode());
        self::assertStringContainsString('already exists', (string) $dupUserResp->getBody());

        // 3. Assign role via POST /admin/users/assign-role
        $assignResp = $this->post('/admin/users/assign-role', $cookie, [
            '_csrf' => $csrf,
            'user_id' => $alice->id,
            'role_id' => $editorRole->id,
        ]);
        self::assertSame(302, $assignResp->getStatusCode());
        self::assertSame('/admin/users?status=role_assigned', $assignResp->getHeaderLine('Location'));

        $usersAfterAssign = $this->get('/admin/users?status=role_assigned', $cookie);
        self::assertSame(200, $usersAfterAssign->getStatusCode());
        $usersHtml = (string) $usersAfterAssign->getBody();
        self::assertStringContainsString('Role assigned to user successfully.', $usersHtml);
        self::assertStringContainsString('alice', $usersHtml);
        self::assertStringContainsString('Content Editor', $usersHtml);

        // Invalid assign-role returns 422
        $missingUserAssign = $this->post('/admin/users/assign-role', $cookie, [
            '_csrf' => $csrf,
            'user_id' => 'usr_nonexistent',
            'role_id' => $editorRole->id,
        ]);
        self::assertSame(422, $missingUserAssign->getStatusCode());
        self::assertStringContainsString('was not found', (string) $missingUserAssign->getBody());

        $emptyAssign = $this->post('/admin/users/assign-role', $cookie, [
            '_csrf' => $csrf,
            'user_id' => '',
            'role_id' => '',
        ]);
        self::assertSame(422, $emptyAssign->getStatusCode());

        // 4. Mint scoped AI Agent Token via POST /admin/agent-tokens/create
        $tokensBeforeResp = $this->get('/admin/agent-tokens', $cookie);
        self::assertSame(200, $tokensBeforeResp->getStatusCode());
        self::assertSecurityHeadersPresent($tokensBeforeResp);
        self::assertStringContainsString('No AI Agent Tokens have been minted yet.', (string) $tokensBeforeResp->getBody());

        $mintResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'editorial-bot',
            'scopes' => ['schema.read'],
            'custom_scopes' => 'entity.content.article.read, entity.content.article.create',
            'ttl_hours' => '24',
            'on_behalf_of' => '', // should default to logged-in user (usr_admin)
        ]);
        self::assertSame(201, $mintResp->getStatusCode());
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $mintResp->getHeaderLine('Cache-Control'));
        self::assertSecurityHeadersPresent($mintResp);

        $mintHtml = (string) $mintResp->getBody();
        self::assertStringContainsString('Shown Once Only', $mintHtml);
        self::assertStringContainsString('Streamable HTTP MCP', $mintHtml);
        self::assertStringContainsString('Stdio MCP', $mintHtml);
        self::assertStringContainsString('data-copy-target="minted-agent-token"', $mintHtml);
        self::assertStringContainsString('data-copy-target="mcp-http-snippet"', $mintHtml);
        self::assertStringContainsString('data-copy-target="mcp-stdio-snippet"', $mintHtml);

        if (preg_match('/id="minted-agent-token"[^>]*>(phm_agent_[a-f0-9]{64})</', $mintHtml, $matches) !== 1) {
            self::fail('Expected minted plaintext agent token in creation response.');
        }
        $plaintextToken = $matches[1];

        // Verify both MCP JSON snippets contain the plaintext token and decode to valid JSON.
        if (preg_match('/id="mcp-http-snippet"[^>]*>(.*?)<\/pre>/s', $mintHtml, $httpMatch) !== 1) {
            self::fail('Expected Streamable HTTP MCP snippet in creation response.');
        }
        $httpJson = json_decode(html_entity_decode($httpMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        self::assertIsArray($httpJson);
        $httpServers = $httpJson['mcpServers'] ?? null;
        self::assertIsArray($httpServers);
        $httpPhrame = $httpServers['phramecms'] ?? null;
        self::assertIsArray($httpPhrame);
        $httpHeaders = $httpPhrame['headers'] ?? null;
        self::assertIsArray($httpHeaders);
        self::assertSame('http://localhost/mcp', $httpPhrame['url'] ?? null);
        self::assertSame('Bearer ' . $plaintextToken, $httpHeaders['Authorization'] ?? null);

        if (preg_match('/id="mcp-stdio-snippet"[^>]*>(.*?)<\/pre>/s', $mintHtml, $stdioMatch) !== 1) {
            self::fail('Expected Stdio MCP snippet in creation response.');
        }
        $stdioJson = json_decode(html_entity_decode($stdioMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        self::assertIsArray($stdioJson);
        $stdioServers = $stdioJson['mcpServers'] ?? null;
        self::assertIsArray($stdioServers);
        $stdioPhrame = $stdioServers['phramecms'] ?? null;
        self::assertIsArray($stdioPhrame);
        $stdioEnv = $stdioPhrame['env'] ?? null;
        self::assertIsArray($stdioEnv);
        self::assertSame($plaintextToken, $stdioEnv['PHRAME_MCP_TOKEN'] ?? null);

        // Verify the minted token authenticates as ActorType::Agent with onBehalfOf = usr_admin
        $authenticatedAgent = $this->tokenAuthenticator->authenticate($plaintextToken);
        self::assertSame(ActorType::Agent, $authenticatedAgent->type());
        self::assertSame('usr_admin', $authenticatedAgent->onBehalfOf());
        self::assertSame(['schema.read', 'entity.content.article.read', 'entity.content.article.create'], $authenticatedAgent->scopes());

        // Subsequent GET /admin/agent-tokens MUST NEVER display plaintext_token or tokenHash!
        $tokensAfterResp = $this->get('/admin/agent-tokens', $cookie);
        self::assertSame(200, $tokensAfterResp->getStatusCode());
        self::assertSame(AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL, $tokensAfterResp->getHeaderLine('Cache-Control'));
        $tokensAfterHtml = (string) $tokensAfterResp->getBody();
        $tokenHash = hash('sha256', $plaintextToken);
        self::assertStringNotContainsString($plaintextToken, $tokensAfterHtml);
        self::assertStringNotContainsString($tokenHash, $tokensAfterHtml);
        self::assertStringContainsString('editorial-bot', $tokensAfterHtml);
        self::assertStringContainsString(substr($plaintextToken, 0, 12), $tokensAfterHtml);
        self::assertStringContainsString('usr_admin', $tokensAfterHtml);
        self::assertStringContainsString('entity.content.article.create', $tokensAfterHtml);

        // Audit log page MUST NEVER contain plaintext_token or tokenHash either!
        $auditCheckResp = $this->get('/admin/audit', $cookie);
        self::assertSame(200, $auditCheckResp->getStatusCode());
        $auditCheckHtml = (string) $auditCheckResp->getBody();
        self::assertStringNotContainsString($plaintextToken, $auditCheckHtml);
        self::assertStringNotContainsString($tokenHash, $auditCheckHtml);

        // Invalid TTL / invalid expires_at return 422
        $badTtlResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'bad-ttl',
            'scopes' => ['schema.read'],
            'ttl_hours' => 'abc',
        ]);
        self::assertSame(422, $badTtlResp->getStatusCode());
        self::assertStringContainsString('TTL hours must be a positive integer', (string) $badTtlResp->getBody());

        $zeroTtlResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'zero-ttl',
            'scopes' => ['schema.read'],
            'ttl_hours' => '0',
        ]);
        self::assertSame(422, $zeroTtlResp->getStatusCode());
        self::assertStringContainsString('between 1 and 87600', (string) $zeroTtlResp->getBody());

        $badExpiresResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'bad-exp',
            'scopes' => ['schema.read'],
            'expires_at' => 'not-a-date',
        ]);
        self::assertSame(422, $badExpiresResp->getStatusCode());

        // Mint an already-expired token to verify Expired badge rendering
        $expiredResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'already-expired-bot',
            'scopes' => ['schema.read'],
            'expires_at' => '2020-01-01T00:00:00Z',
            'on_behalf_of' => 'usr_custom_owner',
        ]);
        self::assertSame(201, $expiredResp->getStatusCode());
        self::assertStringContainsString('Expired', (string) $expiredResp->getBody());
        self::assertStringContainsString('usr_custom_owner', (string) $expiredResp->getBody());

        // 5. Touch lastUsedAt & verify last_used_at / active / revoked_at rendering before and after revoke
        $tokens = $this->agentTokenRepository->list(50, 0);
        $editorialTokenId = '';
        foreach ($tokens as $token) {
            if ($token->name === 'editorial-bot') {
                $editorialTokenId = $token->id;
            }
        }
        self::assertNotSame('', $editorialTokenId);

        $this->agentTokenRepository->touchLastUsed(
            $editorialTokenId,
            new DateTimeImmutable('2026-11-26T09:15:00+00:00'),
        );
        $tokensBeforeRevokeHtml = (string) $this->get('/admin/agent-tokens', $cookie)->getBody();
        self::assertStringContainsString('<span class="badge badge-success">Active</span>', $tokensBeforeRevokeHtml);
        self::assertStringContainsString('<td>2026-11-26T09:15:00+00:00</td>', $tokensBeforeRevokeHtml);
        self::assertStringContainsString('<td>Never</td>', $tokensBeforeRevokeHtml);
        self::assertStringContainsString('<td>—</td>', $tokensBeforeRevokeHtml);

        $revokeResp = $this->post('/admin/agent-tokens/revoke', $cookie, [
            '_csrf' => $csrf,
            'token_id' => $editorialTokenId,
        ]);
        self::assertSame(302, $revokeResp->getStatusCode());
        self::assertSame('/admin/agent-tokens?status=token_revoked', $revokeResp->getHeaderLine('Location'));

        $tokensAfterRevoke = $this->get('/admin/agent-tokens?status=token_revoked', $cookie);
        self::assertSame(200, $tokensAfterRevoke->getStatusCode());
        $revokedHtml = (string) $tokensAfterRevoke->getBody();
        self::assertStringContainsString('AI Agent Token revoked successfully.', $revokedHtml);
        self::assertStringContainsString('<span class="badge badge-denied">Revoked</span>', $revokedHtml);
        self::assertMatchesRegularExpression('/Revoked<\/p>\s*<p class="kpi-value">1<\/p>/', $revokedHtml);

        // Revoking nonexistent or empty token returns 422
        $missingRevoke = $this->post('/admin/agent-tokens/revoke', $cookie, [
            '_csrf' => $csrf,
            'token_id' => 'tok_missing',
        ]);
        self::assertSame(422, $missingRevoke->getStatusCode());
        self::assertStringContainsString('was not found', (string) $missingRevoke->getBody());

        $emptyRevoke = $this->post('/admin/agent-tokens/revoke', $cookie, [
            '_csrf' => $csrf,
            'token_id' => '',
        ]);
        self::assertSame(422, $emptyRevoke->getStatusCode());
    }

    public function testAuditLogRendersAllowedDeniedAgentAndHumanOperationsWithFilters(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // Mint a narrowly scoped agent token (only schema.read)
        $mintResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'readonly-agent',
            'scopes' => ['schema.read'],
        ]);
        self::assertSame(201, $mintResp->getStatusCode());
        if (preg_match('/id="minted-agent-token"[^>]*>(phm_agent_[a-f0-9]{64})</', (string) $mintResp->getBody(), $matches) !== 1) {
            self::fail('Expected minted plaintext agent token in creation response.');
        }
        $agentActor = $this->tokenAuthenticator->authenticate($matches[1]);

        // 1. Trigger a permitted AI Agent operation (entity.schema requires schema.read)
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: [],
            context: new ExecutionContext(
                actor: $agentActor,
                correlationId: 'corr-agent-allowed',
            ),
        ));

        // 2. Trigger a denied AI Agent privilege-escalation attempt (role.create requires role.admin)
        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'role.create',
                input: [
                    'name' => 'escalated',
                    'label' => 'Escalated Role',
                    'permissions' => ['*'],
                ],
                context: new ExecutionContext(
                    actor: $agentActor,
                    dryRun: true,
                    correlationId: 'corr-agent-denied',
                ),
            ));
            self::fail('Expected AuthorizationException for privilege escalation attempt.');
        } catch (AuthorizationException) {
            // Expected denial recorded in audit log.
        }

        // Default GET /admin/audit defaults to mutations_only=true (hides read-only entity.schema, keeps mutations)
        $defaultResp = $this->get('/admin/audit', $cookie);
        self::assertSame(200, $defaultResp->getStatusCode());
        self::assertSecurityHeadersPresent($defaultResp);
        $defaultHtml = (string) $defaultResp->getBody();

        self::assertStringContainsString('Append-Only', $defaultHtml);
        self::assertStringContainsString('Mutations only', $defaultHtml);
        self::assertStringContainsString('Include read operations', $defaultHtml);
        self::assertStringContainsString('<a class="btn btn-secondary btn-sm" href="/admin/audit?mutations_only=0">', $defaultHtml);
        self::assertStringNotContainsString('Reset Filters', $defaultHtml);
        self::assertStringContainsString('placeholder="Username, agent, or ID"', $defaultHtml);
        self::assertStringContainsString('list="audit-operations-list"', $defaultHtml);
        self::assertStringContainsString('<datalist id="audit-operations-list">', $defaultHtml);
        self::assertStringContainsString('<option value="entity.schema">entity.schema (read)</option>', $defaultHtml);
        self::assertStringContainsString('<option value="role.create">role.create (mutation)</option>', $defaultHtml);
        // Operation options are sorted alphabetically by operation name
        $agentTokenPos = strpos($defaultHtml, '<option value="agent_token.create">');
        $roleCreatePos = strpos($defaultHtml, '<option value="role.create">');
        self::assertIsInt($agentTokenPos);
        self::assertIsInt($roleCreatePos);
        self::assertLessThan($roleCreatePos, $agentTokenPos);
        self::assertMatchesRegularExpression('/Showing \d+ records? \(limit 50\)/', $defaultHtml);
        self::assertStringContainsString('corr-agent-denied', $defaultHtml);
        self::assertStringContainsString('agent_token.create', $defaultHtml);
        self::assertStringNotContainsString('corr-agent-allowed', $defaultHtml);
        self::assertStringNotContainsString('<code>user.list</code>', $defaultHtml);
        self::assertStringNotContainsString('<code>agent_token.list</code>', $defaultHtml);

        // 1-click toggle mutations_only=0 renders BOTH allowed reads and denied mutations with badges & clickable Correlation IDs
        $allResp = $this->get('/admin/audit?mutations_only=0', $cookie);
        self::assertSame(200, $allResp->getStatusCode());
        self::assertSecurityHeadersPresent($allResp);
        $allHtml = (string) $allResp->getBody();

        self::assertStringContainsString('All operations (incl. reads)', $allHtml);
        self::assertStringContainsString('<a class="btn btn-secondary btn-sm" href="/admin/audit?mutations_only=1">', $allHtml);
        self::assertStringContainsString('Reset Filters', $allHtml);
        self::assertStringContainsString('AI Agent', $allHtml);
        self::assertStringContainsString('Human', $allHtml);
        self::assertStringContainsString($agentActor->id(), $allHtml);
        self::assertStringContainsString('On behalf of:', $allHtml);
        self::assertStringContainsString('usr_admin', $allHtml);
        self::assertStringContainsString('corr-agent-allowed', $allHtml);
        self::assertStringContainsString('corr-agent-denied', $allHtml);
        self::assertStringContainsString('href="/admin/audit?correlation_id=corr-agent-allowed&amp;mutations_only=0"', $allHtml);
        self::assertStringContainsString('href="/admin/audit?correlation_id=corr-agent-denied&amp;mutations_only=0"', $allHtml);
        self::assertStringContainsString('Dry Run', $allHtml);
        self::assertStringContainsString('Denied (RBAC)', $allHtml);
        self::assertStringContainsString('audit-row-denied', $allHtml);
        self::assertStringContainsString('Missing permissions:', $allHtml);
        self::assertStringContainsString('role.admin', $allHtml);
        self::assertStringContainsString('Append-Only', $allHtml);

        // Clicking a Correlation ID filters strictly to operations sharing that correlation ID (including reads)
        $corrResp = $this->get('/admin/audit?correlation_id=corr-agent-allowed&mutations_only=0', $cookie);
        self::assertSame(200, $corrResp->getStatusCode());
        $corrHtml = (string) $corrResp->getBody();
        self::assertStringContainsString('Showing 1 record (limit 50)', $corrHtml);
        self::assertStringContainsString('corr-agent-allowed', $corrHtml);
        self::assertStringNotContainsString('corr-agent-denied', $corrHtml);
        self::assertStringNotContainsString('<code>agent_token.create</code>', $corrHtml);

        // Filter: actor_type=agent & outcome=denied -> ONLY the denied agent op appears (mutation visible under default)
        $deniedAgentResp = $this->get('/admin/audit?actor_type=agent&outcome=denied', $cookie);
        self::assertSame(200, $deniedAgentResp->getStatusCode());
        $deniedAgentHtml = (string) $deniedAgentResp->getBody();
        self::assertStringContainsString('corr-agent-denied', $deniedAgentHtml);
        self::assertStringContainsString('role.admin', $deniedAgentHtml);
        self::assertStringNotContainsString('corr-agent-allowed', $deniedAgentHtml);
        self::assertStringNotContainsString('<code>agent_token.create</code>', $deniedAgentHtml);
        self::assertStringContainsString('Reset Filters', $deniedAgentHtml);

        // Filter: actor_type=agent & outcome=success & mutations_only=0 -> ONLY the permitted agent read op appears
        $allowedAgentResp = $this->get('/admin/audit?actor_type=agent&outcome=success&mutations_only=0', $cookie);
        self::assertSame(200, $allowedAgentResp->getStatusCode());
        $allowedAgentHtml = (string) $allowedAgentResp->getBody();
        self::assertStringContainsString('corr-agent-allowed', $allowedAgentHtml);
        self::assertStringNotContainsString('corr-agent-denied', $allowedAgentHtml);

        // Filter: explicit read-only operation=entity.schema without mutations_only auto-includes reads
        $targetedResp = $this->get(
            sprintf('/admin/audit?actor_id=%s&operation=entity.schema&limit=1', rawurlencode($agentActor->id())),
            $cookie,
        );
        self::assertSame(200, $targetedResp->getStatusCode());
        $targetedHtml = (string) $targetedResp->getBody();
        self::assertStringContainsString('corr-agent-allowed', $targetedHtml);
        self::assertStringNotContainsString('corr-agent-denied', $targetedHtml);

        // Explicit truthy mutations_only with whitespace/uppercase preserves mutations-only mode & toggle preserves filters
        $explicitTrueResp = $this->get('/admin/audit?actor_type=agent&limit=1&mutations_only=%20TRUE%20', $cookie);
        self::assertSame(200, $explicitTrueResp->getStatusCode());
        $explicitTrueHtml = (string) $explicitTrueResp->getBody();
        self::assertStringContainsString('Showing 1 record (limit 1)', $explicitTrueHtml);
        self::assertStringContainsString('corr-agent-denied', $explicitTrueHtml);
        self::assertStringNotContainsString('corr-agent-allowed', $explicitTrueHtml);
        self::assertStringContainsString('href="/admin/audit?actor_type=agent&amp;limit=1&amp;mutations_only=0"', $explicitTrueHtml);
        self::assertStringContainsString('Reset Filters', $explicitTrueHtml);

        // Mutating operation filter keeps mutations_only=true by default; unknown operation falls back safely
        $mutatingOpResp = $this->get('/admin/audit?operation=role.create', $cookie);
        self::assertSame(200, $mutatingOpResp->getStatusCode());
        $mutatingOpHtml = (string) $mutatingOpResp->getBody();
        self::assertStringContainsString('href="/admin/audit?operation=role.create&amp;mutations_only=0"', $mutatingOpHtml);
        self::assertStringContainsString('corr-agent-denied', $mutatingOpHtml);
        self::assertStringContainsString('Reset Filters', $mutatingOpHtml);

        $unknownOpResp = $this->get('/admin/audit?operation=nonexistent.op', $cookie);
        self::assertSame(200, $unknownOpResp->getStatusCode());
        $unknownOpHtml = (string) $unknownOpResp->getBody();
        self::assertStringContainsString('No audit records match the current filters.', $unknownOpHtml);
        self::assertStringContainsString('include read operations', $unknownOpHtml);

        // Individual filter queries activate Reset Filters and over-fetch before client-side filtering even with limit=1
        $clientFilterQueries = [
            '/admin/audit?limit=1' => 'corr-agent-denied',
            '/admin/audit?correlation_id=corr-agent-allowed&mutations_only=0&limit=1' => 'corr-agent-allowed',
            '/admin/audit?actor_type=agent&mutations_only=0&limit=1' => $agentActor->id(),
            '/admin/audit?outcome=denied&mutations_only=0&limit=1' => 'corr-agent-denied',
            '/admin/audit?actor_id=admin' => 'agent_token.create',
            '/admin/audit?correlation_id=corr-agent-denied' => 'corr-agent-denied',
        ];
        foreach ($clientFilterQueries as $url => $expectedSnippet) {
            $resp = $this->get($url, $cookie);
            self::assertSame(200, $resp->getStatusCode(), 'Expected 200 for ' . $url);
            $html = (string) $resp->getBody();
            self::assertStringContainsString($expectedSnippet, $html, 'Expected match for ' . $url);
            self::assertStringContainsString('Reset Filters', $html, 'Expected Reset Filters for ' . $url);
        }

        // Non-string mutations_only (array query param) safely resolves to false (show all)
        $arrayParamResp = $this->get('/admin/audit?mutations_only[]=1', $cookie);
        self::assertSame(200, $arrayParamResp->getStatusCode());
        self::assertStringContainsString('All operations (incl. reads)', (string) $arrayParamResp->getBody());

        // Invalid enum/limit query params degrade cleanly to defaults without 500
        $bogusFilterResp = $this->get('/admin/audit?actor_type=invalid&outcome=invalid&limit=notanumber', $cookie);
        self::assertSame(200, $bogusFilterResp->getStatusCode());

        // Overlong actor_id violates audit.list schema -> 422 with error alert
        $overlongResp = $this->get('/admin/audit?actor_id=' . str_repeat('a', 200), $cookie);
        self::assertSame(422, $overlongResp->getStatusCode());
        self::assertStringContainsString('Audit query failed:', (string) $overlongResp->getBody());
    }

    public function testXssPayloadsAreStrictlyEscapedAndCsrfAndRbacAreEnforced(): void
    {
        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');

        // 1. Missing CSRF on every POST route returns 403
        $postEndpoints = [
            '/admin/users/create' => ['username' => 'csrf_user', 'email' => 'csrf@example.com'],
            '/admin/users/assign-role' => ['user_id' => 'usr_admin', 'role_id' => 'role_admin'],
            '/admin/roles/create' => ['name' => 'csrf_role', 'label' => 'CSRF Role'],
            '/admin/agent-tokens/create' => ['name' => 'csrf_tok', 'scopes' => ['schema.read']],
            '/admin/agent-tokens/revoke' => ['token_id' => 'tok_1'],
        ];
        foreach ($postEndpoints as $path => $payload) {
            $resp = $this->post($path, $adminCookie, $payload);
            self::assertSame(403, $resp->getStatusCode(), 'Expected 403 for missing CSRF on ' . $path);
            self::assertSecurityHeadersPresent($resp);
        }

        // 2. XSS payloads in username, role label, token name, and audit error are strictly escaped
        $xssPayload = '<script>alert("xss")</script>';
        $xssImg = '<img src=x onerror=alert(1)>';

        $roleXssResp = $this->post('/admin/roles/create', $adminCookie, [
            '_csrf' => $adminCsrf,
            'name' => 'xss_role',
            'label' => $xssPayload,
            'permissions' => ['schema.read'],
        ]);
        self::assertSame(302, $roleXssResp->getStatusCode());

        $userXssResp = $this->post('/admin/users/create', $adminCookie, [
            '_csrf' => $adminCsrf,
            'username' => $xssPayload,
            'email' => 'xss@example.com',
        ]);
        self::assertSame(302, $userXssResp->getStatusCode());

        $tokenXssResp = $this->post('/admin/agent-tokens/create', $adminCookie, [
            '_csrf' => $adminCsrf,
            'name' => $xssImg,
            'scopes' => ['schema.read'],
        ]);
        self::assertSame(201, $tokenXssResp->getStatusCode());
        $tokenXssHtml = (string) $tokenXssResp->getBody();
        self::assertStringNotContainsString($xssImg, $tokenXssHtml);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $tokenXssHtml);

        $usersHtml = (string) $this->get('/admin/users', $adminCookie)->getBody();
        self::assertStringNotContainsString($xssPayload, $usersHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $usersHtml);

        $rolesHtml = (string) $this->get('/admin/roles', $adminCookie)->getBody();
        self::assertStringNotContainsString($xssPayload, $rolesHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $rolesHtml);

        // Record an audit entry containing an XSS payload in error metadata & correlation ID
        $this->auditLogger->record(new AuditRecord(
            id: 'aud_xss_test',
            occurredAt: new DateTimeImmutable('2026-11-25T10:00:00Z'),
            actorId: 'tok_xss_test',
            actorType: ActorType::Agent,
            onBehalfOf: $xssImg,
            sessionId: null,
            operation: 'entity.delete',
            target: 'entity:' . $xssPayload,
            dryRun: false,
            success: false,
            beforeHash: null,
            afterHash: null,
            correlationId: $xssPayload,
            metadata: [
                'stage' => 'authorization',
                'exception' => AuthorizationException::class,
                'error' => 'Denied: ' . $xssPayload . ' Missing required permissions: entity.delete.',
            ],
        ));

        $auditXssResp = $this->get('/admin/audit', $adminCookie);
        self::assertSame(200, $auditXssResp->getStatusCode());
        $auditXssHtml = (string) $auditXssResp->getBody();
        self::assertStringNotContainsString($xssPayload, $auditXssHtml);
        self::assertStringNotContainsString($xssImg, $auditXssHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $auditXssHtml);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $auditXssHtml);

        // 3. RBAC enforcement: unprivileged user gets 403 on all Access & Audit routes
        [$viewerCookie, $viewerCsrf] = $this->login('limited', 'limited-password');

        foreach (['/admin/users', '/admin/roles', '/admin/agent-tokens', '/admin/audit'] as $path) {
            $resp = $this->get($path, $viewerCookie);
            self::assertSame(403, $resp->getStatusCode(), 'Expected 403 on GET ' . $path);
            self::assertSecurityHeadersPresent($resp);
        }

        foreach ($postEndpoints as $path => $payload) {
            $resp = $this->post($path, $viewerCookie, ['_csrf' => $viewerCsrf, ...$payload]);
            self::assertSame(403, $resp->getStatusCode(), 'Expected 403 on POST ' . $path);
            self::assertSecurityHeadersPresent($resp);
        }

        // 4. Partial-permission user: user.read without role.read still renders /admin/users,
        //    and agent_token.write without agent_token.read still receives one-time plaintext token.
        [$partialCookie, $partialCsrf] = $this->login('partial', 'partial-password');

        $partialUsersResp = $this->get('/admin/users', $partialCookie);
        self::assertSame(200, $partialUsersResp->getStatusCode());
        self::assertStringContainsString('admin@example.com', (string) $partialUsersResp->getBody());

        // Permission attenuation (phramecms/user v0.3.0): partial lacks schema.read, so minting it is denied (403).
        $escalatedMintResp = $this->post('/admin/agent-tokens/create', $partialCookie, [
            '_csrf' => $partialCsrf,
            'name' => 'partial-escalated-bot',
            'scopes' => ['schema.read'],
        ]);
        self::assertSame(403, $escalatedMintResp->getStatusCode());

        // Minting within partial's own granted permissions (user.read) succeeds even without agent_token.read.
        $partialMintResp = $this->post('/admin/agent-tokens/create', $partialCookie, [
            '_csrf' => $partialCsrf,
            'name' => 'partial-writer-bot',
            'scopes' => ['user.read'],
        ]);
        self::assertSame(201, $partialMintResp->getStatusCode());
        self::assertMatchesRegularExpression('/phm_agent_[a-f0-9]{64}/', (string) $partialMintResp->getBody());
    }

    public function testControllersRequireAuthenticatedActorAttribute(): void
    {
        $accessController = $this->kernel->container()->get(AccessAdminController::class);
        self::assertInstanceOf(AccessAdminController::class, $accessController);

        $auditController = $this->kernel->container()->get(AuditAdminController::class);
        self::assertInstanceOf(AuditAdminController::class, $auditController);

        $unauthRequest = $this->psr17->createServerRequest('GET', 'http://localhost/admin/users');

        try {
            $accessController->users($unauthRequest);
            self::fail('Expected UserException when actor attribute is missing.');
        } catch (UserException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }

        try {
            $auditController->index($unauthRequest);
            self::fail('Expected UserException when actor attribute is missing.');
        } catch (UserException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }
    }

    public function testAgentTokensUserDropdownAndDisplayLabels(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. GET /admin/agent-tokens renders <select name="on_behalf_of"> listing users with current user preselected
        $pageResp = $this->get('/admin/agent-tokens', $cookie);
        self::assertSame(200, $pageResp->getStatusCode());
        $pageHtml = (string) $pageResp->getBody();

        self::assertStringContainsString('<select class="form-select" id="token_on_behalf_of" name="on_behalf_of">', $pageHtml);
        self::assertMatchesRegularExpression(
            '/<option\s+value="usr_admin"\s+selected\s*>admin \(admin@example\.com\)<\/option>/',
            $pageHtml,
        );
        self::assertMatchesRegularExpression(
            '/<option\s+value="usr_limited"\s*>limited \(limited@example\.com\)<\/option>/',
            $pageHtml,
        );

        // 2. Submitting canonical user.id ("usr_limited") mints token with onBehalfOf = usr_limited
        //    and renders human username "limited" (with title="usr_limited") in both callout and table.
        $mintResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'delegated-bot',
            'scopes' => ['schema.read'],
            'on_behalf_of' => 'usr_limited',
        ]);
        self::assertSame(201, $mintResp->getStatusCode());
        $mintHtml = (string) $mintResp->getBody();

        self::assertStringContainsString('<span title="usr_limited">limited</span>', $mintHtml);
        self::assertStringNotContainsString('<code>usr_limited</code>', $mintHtml);

        $tokensResp = $this->get('/admin/agent-tokens', $cookie);
        self::assertSame(200, $tokensResp->getStatusCode());
        $tokensHtml = (string) $tokensResp->getBody();
        self::assertStringContainsString('<span title="usr_limited">limited</span>', $tokensHtml);
        self::assertStringNotContainsString('<code>usr_limited</code>', $tokensHtml);

        // 3. Graceful fallback when actor has agent_token.read + agent_token.write WITHOUT user.read
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $now = new DateTimeImmutable('2026-11-25T08:00:00Z', new DateTimeZone('UTC'));
        $roleRepo->save(new Role(
            id: 'role_token_only',
            name: 'token_only',
            label: 'Token Manager Only',
            permissions: ['agent_token.read', 'agent_token.write'],
        ));
        $userRepo->save(new User(
            id: 'usr_token_only',
            username: 'token_mgr',
            email: 'tokenmgr@example.com',
            active: true,
            roleIds: ['role_token_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('tokenmgr-password'),
        ));

        [$tokenMgrCookie] = $this->login('token_mgr', 'tokenmgr-password');
        $fallbackResp = $this->get('/admin/agent-tokens', $tokenMgrCookie);
        self::assertSame(200, $fallbackResp->getStatusCode());
        $fallbackHtml = (string) $fallbackResp->getBody();
        // Falls back cleanly to text input without 403 and still resolves table display labels
        self::assertStringContainsString('type="text"', $fallbackHtml);
        self::assertStringContainsString('name="on_behalf_of"', $fallbackHtml);
        self::assertStringContainsString('<span title="usr_limited">limited</span>', $fallbackHtml);
    }

    public function testAuditLogResolvesDisplayLabelsAndFiltersByLabelOrIdWithDatalist(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // Mint two agent tokens (including a distinct-name token and a duplicate-name pair)
        $mintDevResp = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'dev-agent',
            'scopes' => ['schema.read'],
            'on_behalf_of' => 'usr_admin',
        ]);
        self::assertSame(201, $mintDevResp->getStatusCode());
        if (preg_match('/id="minted-agent-token"[^>]*>(phm_agent_[a-f0-9]{64})</', (string) $mintDevResp->getBody(), $m1) !== 1) {
            self::fail('Expected minted plaintext token for dev-agent.');
        }
        $devAgent = $this->tokenAuthenticator->authenticate($m1[1]);

        $mintDup1 = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'shared-worker',
            'scopes' => ['schema.read'],
            'on_behalf_of' => 'usr_admin',
        ]);
        $mintDup2 = $this->post('/admin/agent-tokens/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'shared-worker',
            'scopes' => ['schema.read'],
            'on_behalf_of' => 'usr_admin',
        ]);
        self::assertSame(201, $mintDup1->getStatusCode());
        self::assertSame(201, $mintDup2->getStatusCode());
        preg_match('/id="minted-agent-token"[^>]*>(phm_agent_[a-f0-9]{64})</', (string) $mintDup1->getBody(), $mDup1);
        preg_match('/id="minted-agent-token"[^>]*>(phm_agent_[a-f0-9]{64})</', (string) $mintDup2->getBody(), $mDup2);
        $dupAgent1 = $this->tokenAuthenticator->authenticate($mDup1[1] ?? '');
        $dupAgent2 = $this->tokenAuthenticator->authenticate($mDup2[1] ?? '');

        $this->operationBus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: [],
            context: new ExecutionContext(actor: $devAgent, correlationId: 'corr-dev-agent-1'),
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: [],
            context: new ExecutionContext(actor: $dupAgent1, correlationId: 'corr-dup-1'),
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity.schema',
            input: [],
            context: new ExecutionContext(actor: $dupAgent2, correlationId: 'corr-dup-2'),
        ));

        // 1. Audit page with reads included renders datalist options and resolved labels (with raw IDs in title tooltips)
        $allResp = $this->get('/admin/audit?mutations_only=0', $cookie);
        self::assertSame(200, $allResp->getStatusCode());
        $allHtml = (string) $allResp->getBody();

        self::assertStringContainsString('list="audit-actors-list"', $allHtml);
        self::assertStringContainsString('<datalist id="audit-actors-list">', $allHtml);
        self::assertStringContainsString('<option value="admin">admin (Human — usr_admin)</option>', $allHtml);
        self::assertStringContainsString(sprintf('<option value="dev-agent">dev-agent (AI Agent — %s)</option>', $devAgent->id()), $allHtml);

        // Resolved actor labels in table
        self::assertStringContainsString(sprintf('<span title="%s">dev-agent</span>', $devAgent->id()), $allHtml);
        self::assertStringContainsString('<span title="usr_admin">admin</span>', $allHtml);
        self::assertStringNotContainsString('<code>usr_admin</code>', $allHtml);
        self::assertStringNotContainsString(sprintf('<code>%s</code>', $devAgent->id()), $allHtml);

        // 2. Filtering by agent display label ("dev-agent") with reads included matches cleanly
        $byAgentLabel = $this->get('/admin/audit?actor_id=dev-agent&mutations_only=0', $cookie);
        self::assertSame(200, $byAgentLabel->getStatusCode());
        $byAgentLabelHtml = (string) $byAgentLabel->getBody();
        self::assertStringContainsString('corr-dev-agent-1', $byAgentLabelHtml);
        self::assertStringNotContainsString('corr-dup-1', $byAgentLabelHtml);
        self::assertStringNotContainsString('<code>agent_token.create</code>', $byAgentLabelHtml);

        // 3. Filtering by human username ("admin") matches cleanly
        $byHumanLabel = $this->get('/admin/audit?actor_id=admin&mutations_only=0', $cookie);
        self::assertSame(200, $byHumanLabel->getStatusCode());
        $byHumanLabelHtml = (string) $byHumanLabel->getBody();
        self::assertStringContainsString('<code>agent_token.create</code>', $byHumanLabelHtml);
        self::assertStringNotContainsString('corr-dev-agent-1', $byHumanLabelHtml);

        // 4. Filtering by duplicate label ("shared-worker") matches both agent tokens (and over-fetches when limit=1)
        $byDupLabel = $this->get('/admin/audit?actor_id=shared-worker&mutations_only=0', $cookie);
        self::assertSame(200, $byDupLabel->getStatusCode());
        $byDupHtml = (string) $byDupLabel->getBody();
        self::assertStringContainsString('corr-dup-1', $byDupHtml);
        self::assertStringContainsString('corr-dup-2', $byDupHtml);
        self::assertStringNotContainsString('corr-dev-agent-1', $byDupHtml);

        $byDupLimited = $this->get('/admin/audit?actor_id=shared-worker&mutations_only=0&limit=1', $cookie);
        self::assertSame(200, $byDupLimited->getStatusCode());
        self::assertStringContainsString('Showing 1 record (limit 1)', (string) $byDupLimited->getBody());
        self::assertStringContainsString('corr-dup-', (string) $byDupLimited->getBody());

        // 5. Audit-only user (without user.read or agent_token.read) can still view resolved labels and filter by display label
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $now = new DateTimeImmutable('2026-11-25T08:00:00Z', new DateTimeZone('UTC'));
        $roleRepo->save(new Role(id: 'role_auditor', name: 'auditor', label: 'Auditor', permissions: ['audit.read']));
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

        [$auditorCookie] = $this->login('auditor', 'auditor-password');
        $auditorFilterResp = $this->get('/admin/audit?actor_id=dev-agent&mutations_only=0', $auditorCookie);
        self::assertSame(200, $auditorFilterResp->getStatusCode());
        $auditorHtml = (string) $auditorFilterResp->getBody();
        self::assertStringContainsString('corr-dev-agent-1', $auditorHtml);
        self::assertStringContainsString(sprintf('<span title="%s">dev-agent</span>', $devAgent->id()), $auditorHtml);
        self::assertStringNotContainsString('corr-dup-1', $auditorHtml);

        // 6. Partial-directory auditor (audit.read + user.read, WITHOUT agent_token.read) can still filter by agent display label
        $roleRepo->save(new Role(id: 'role_partial_auditor', name: 'partial_auditor', label: 'Partial Auditor', permissions: ['audit.read', 'user.read']));
        $userRepo->save(new User(
            id: 'usr_partial_auditor',
            username: 'partial_auditor',
            email: 'partial.auditor@example.com',
            active: true,
            roleIds: ['role_partial_auditor'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('partial-auditor-password'),
        ));

        [$partialAuditorCookie] = $this->login('partial_auditor', 'partial-auditor-password');
        $partialAuditorResp = $this->get('/admin/audit?actor_id=dev-agent&mutations_only=0', $partialAuditorCookie);
        self::assertSame(200, $partialAuditorResp->getStatusCode());
        $partialAuditorHtml = (string) $partialAuditorResp->getBody();
        self::assertStringContainsString('corr-dev-agent-1', $partialAuditorHtml);
        self::assertStringContainsString(sprintf('<span title="%s">dev-agent</span>', $devAgent->id()), $partialAuditorHtml);
        self::assertStringNotContainsString('corr-dup-1', $partialAuditorHtml);
    }

    public function testRoleAndAgentTokenPermissionPresetsFixSchemaModifyConfigImportDiscoverEntityTypesAndGroupFieldsets(): void
    {
        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');

        // 1. Seed multiple entity types (custom_block, taxonomy, content) to verify dynamic discovery & deterministic ordering
        $adminActor = new \PhrameCms\User\Security\AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );
        $adminCtx = new ExecutionContext(actor: $adminActor, correlationId: 'test-seed-entity-types');

        foreach (
            [
                ['id' => 'taxonomy', 'label' => 'Taxonomy', 'bundle' => 'tag', 'bundle_label' => 'Tag'],
                ['id' => 'custom_block', 'label' => 'Custom Block', 'bundle' => 'hero', 'bundle_label' => 'Hero'],
                ['id' => 'content', 'label' => 'Content', 'bundle' => 'article', 'bundle_label' => 'Article'],
            ] as $spec
        ) {
            $this->operationBus->execute(new OperationRequest(
                operation: 'entity_type.create',
                input: ['id' => $spec['id'], 'label' => $spec['label']],
                context: $adminCtx,
            ));
            $this->operationBus->execute(new OperationRequest(
                operation: 'bundle.create',
                input: [
                    'entity_type' => $spec['id'],
                    'id' => $spec['bundle'],
                    'label' => $spec['bundle_label'],
                ],
                context: $adminCtx,
            ));
        }

        // 2. GET /admin/roles renders corrected presets, dynamic entity types, and 6 semantic <fieldset> groups
        $rolesResp = $this->get('/admin/roles', $adminCookie);
        self::assertSame(200, $rolesResp->getStatusCode());
        $rolesHtml = (string) $rolesResp->getBody();

        // Corrected preset values (no invalid schema.write or config.rollback)
        self::assertStringContainsString('value="schema.modify"', $rolesHtml);
        self::assertStringContainsString('value="config.import"', $rolesHtml);
        self::assertStringContainsString('value="config.write"', $rolesHtml);
        self::assertStringNotContainsString('value="schema.write"', $rolesHtml);
        self::assertStringNotContainsString('value="config.rollback"', $rolesHtml);

        // Dynamic entity types discovered via entity.schema (content first, then alphabetical: custom_block, taxonomy)
        foreach (['content', 'custom_block', 'taxonomy'] as $entityType) {
            foreach (['read', 'read_published', 'create', 'update', 'delete', 'transition'] as $action) {
                self::assertStringContainsString(
                    sprintf('value="entity.%s.%s"', $entityType, $action),
                    $rolesHtml,
                );
            }
        }
        self::assertStringContainsString('value="entity.content.article.read_published"', $rolesHtml);
        self::assertStringContainsString('value="entity.custom_block.hero.read_published"', $rolesHtml);
        self::assertStringContainsString('value="entity.taxonomy.tag.read_published"', $rolesHtml);
        self::assertStringContainsString('View Custom Block items', $rolesHtml);
        self::assertStringContainsString('View Taxonomy items', $rolesHtml);

        $contentPos = strpos($rolesHtml, 'value="entity.content.read"');
        $customBlockPos = strpos($rolesHtml, 'value="entity.custom_block.read"');
        $taxonomyPos = strpos($rolesHtml, 'value="entity.taxonomy.read"');
        self::assertNotFalse($contentPos);
        self::assertNotFalse($customBlockPos);
        self::assertNotFalse($taxonomyPos);
        self::assertLessThan($customBlockPos, $contentPos);
        self::assertLessThan($taxonomyPos, $customBlockPos);

        // All 7 semantic <fieldset> groups with accessible legends & progressive select-all controls
        foreach (
            [
                'content_entities' => 'Content &amp; Entities',
                'schema_modeling' => 'Schema &amp; Modeling',
                'config_sync' => 'Configuration Sync',
                'users_roles' => 'Users &amp; Roles',
                'ai_audit' => 'AI Governance &amp; Audit',
                'logging_diagnostics' => 'Logging &amp; Diagnostics',
                'proposals' => 'Proposals',
            ] as $groupId => $legendLabel
        ) {
            self::assertStringContainsString(sprintf('data-permission-group="%s"', $groupId), $rolesHtml);
            self::assertStringContainsString(sprintf('<legend class="permission-group-legend">%s</legend>', $legendLabel), $rolesHtml);
            self::assertStringContainsString(sprintf('data-permission-select-all="%s"', $groupId), $rolesHtml);
            self::assertStringContainsString(sprintf('data-permission-item="%s"', $groupId), $rolesHtml);
        }
        self::assertStringContainsString('data-permission-select-all-wrap hidden', $rolesHtml);
        self::assertStringContainsString('autocomplete="off"', $rolesHtml);
        self::assertStringContainsString('value="log.read"', $rolesHtml);
        self::assertStringContainsString('View operational system logs', $rolesHtml);
        self::assertStringContainsString('value="log.admin"', $rolesHtml);
        self::assertStringContainsString('Prune system logs and configure logging settings', $rolesHtml);

        $createLogRole = $this->post('/admin/roles/create', $adminCookie, [
            '_csrf' => $adminCsrf,
            'name' => 'log_operator',
            'label' => 'Log Operator',
            'permissions' => ['log.read', 'log.admin'],
        ]);
        self::assertSame(302, $createLogRole->getStatusCode());

        $roleRepoForLogs = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepoForLogs);
        $logOperatorRole = $roleRepoForLogs->findByName('log_operator');
        self::assertNotNull($logOperatorRole);
        self::assertSame(['log.read', 'log.admin'], $logOperatorRole->permissions);

        $agentTokensPage = $this->get('/admin/agent-tokens', $adminCookie);
        self::assertSame(200, $agentTokensPage->getStatusCode());
        $agentTokensHtml = (string) $agentTokensPage->getBody();
        self::assertStringContainsString('data-permission-group="logging_diagnostics"', $agentTokensHtml);
        self::assertStringContainsString('value="log.read"', $agentTokensHtml);
        self::assertStringContainsString('value="log.admin"', $agentTokensHtml);

        // 3. Creating a role with schema.modify checkbox grants /admin/schema mutation access
        $createSchemaRole = $this->post('/admin/roles/create', $adminCookie, [
            '_csrf' => $adminCsrf,
            'name' => 'schema_architect',
            'label' => 'Schema Architect',
            'permissions' => ['schema.read', 'schema.modify'],
        ]);
        self::assertSame(302, $createSchemaRole->getStatusCode());

        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $architectRole = $roleRepo->findByName('schema_architect');
        self::assertNotNull($architectRole);
        self::assertSame(['schema.read', 'schema.modify'], $architectRole->permissions);

        $now = new DateTimeImmutable('2026-11-25T09:00:00Z', new DateTimeZone('UTC'));
        $userRepo->save(new User(
            id: 'usr_architect',
            username: 'architect',
            email: 'architect@example.com',
            active: true,
            roleIds: [$architectRole->id],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('architect-pass'),
        ));

        [$architectCookie, $architectCsrf] = $this->login('architect', 'architect-pass');
        $schemaMutationResp = $this->post('/admin/schema/entity-types', $architectCookie, [
            '_csrf' => $architectCsrf,
            'id' => 'media',
            'label' => 'Media',
            'revisionable' => '1',
            'translatable' => '0',
        ]);
        self::assertSame(302, $schemaMutationResp->getStatusCode());
        self::assertSame('/admin/schema?status=entity_type_created', $schemaMutationResp->getHeaderLine('Location'));

        // 4. GET /admin/agent-tokens renders dynamic entity scopes, propose.* scopes, and grouped fieldsets
        $tokensResp = $this->get('/admin/agent-tokens', $adminCookie);
        self::assertSame(200, $tokensResp->getStatusCode());
        $tokensHtml = (string) $tokensResp->getBody();

        foreach (['content', 'custom_block', 'taxonomy'] as $entityType) {
            self::assertStringContainsString(sprintf('value="entity.%s.read"', $entityType), $tokensHtml);
            self::assertStringContainsString(sprintf('value="entity.%s.create"', $entityType), $tokensHtml);
            self::assertStringContainsString(sprintf('value="entity.%s.update"', $entityType), $tokensHtml);
            self::assertStringContainsString(sprintf('value="entity.%s.transition"', $entityType), $tokensHtml);
            self::assertStringContainsString(sprintf('value="propose.entity.%s.create"', $entityType), $tokensHtml);
            self::assertStringContainsString(sprintf('value="propose.entity.%s.update"', $entityType), $tokensHtml);
        }
        self::assertStringContainsString('value="propose.schema.modify"', $tokensHtml);
        self::assertStringContainsString('value="propose.config.write"', $tokensHtml);
        self::assertStringContainsString('<legend class="permission-group-legend">Content &amp; Entities</legend>', $tokensHtml);
        self::assertStringContainsString('<legend class="permission-group-legend">Proposals</legend>', $tokensHtml);
        self::assertStringContainsString('data-permission-select-all="proposals"', $tokensHtml);
        self::assertStringContainsString('id="token_name"', $tokensHtml);
        self::assertStringContainsString('autocomplete="off"', $tokensHtml);

        // 5. Actor with role.read + agent_token.read ONLY (no schema.read) gracefully falls back to entity.content.*
        $roleRepo->save(new Role(
            id: 'role_access_reader',
            name: 'access_reader',
            label: 'Access Reader',
            permissions: ['role.read', 'agent_token.read'],
        ));
        $userRepo->save(new User(
            id: 'usr_access_reader',
            username: 'access_reader',
            email: 'access-reader@example.com',
            active: true,
            roleIds: ['role_access_reader'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('reader-pass'),
        ));

        [$readerCookie] = $this->login('access_reader', 'reader-pass');
        $readerRolesResp = $this->get('/admin/roles', $readerCookie);
        self::assertSame(200, $readerRolesResp->getStatusCode());
        $readerRolesHtml = (string) $readerRolesResp->getBody();
        self::assertStringContainsString('value="entity.content.read"', $readerRolesHtml);
        self::assertStringNotContainsString('value="entity.taxonomy.read"', $readerRolesHtml);

        $readerTokensResp = $this->get('/admin/agent-tokens', $readerCookie);
        self::assertSame(200, $readerTokensResp->getStatusCode());
        $readerTokensHtml = (string) $readerTokensResp->getBody();
        self::assertStringContainsString('value="entity.content.read"', $readerTokensHtml);
        self::assertStringContainsString('value="propose.entity.content.create"', $readerTokensHtml);
        self::assertStringNotContainsString('value="entity.taxonomy.read"', $readerTokensHtml);

        // 6. Verify autocomplete attributes on user creation inputs and progressive JS/CSS assets
        $usersResp = $this->get('/admin/users', $adminCookie);
        self::assertSame(200, $usersResp->getStatusCode());
        $usersHtml = (string) $usersResp->getBody();
        self::assertStringContainsString('autocomplete="username"', $usersHtml);
        self::assertStringContainsString('autocomplete="email"', $usersHtml);
        self::assertStringContainsString('autocomplete="new-password"', $usersHtml);

        $jsResp = $this->httpKernel->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.js'));
        self::assertStringContainsString('data-permission-select-all', (string) $jsResp->getBody());
        $cssResp = $this->httpKernel->handle($this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.css'));
        self::assertStringContainsString('.permission-group', (string) $cssResp->getBody());
    }

    private function seedUsersAndRoles(): void
    {
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);

        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $now = new DateTimeImmutable('2026-11-25T08:00:00Z', new DateTimeZone('UTC'));

        $roleRepo->save(new Role(
            id: 'role_admin',
            name: 'admin',
            label: 'Administrator',
            permissions: ['*'],
        ));
        $roleRepo->save(new Role(
            id: 'role_limited',
            name: 'limited',
            label: 'Limited Viewer',
            permissions: ['schema.read'],
        ));
        $roleRepo->save(new Role(
            id: 'role_partial',
            name: 'partial',
            label: 'Partial Access',
            permissions: ['user.read', 'agent_token.write'],
        ));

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
            id: 'usr_limited',
            username: 'limited',
            email: 'limited@example.com',
            active: true,
            roleIds: ['role_limited'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('limited-password'),
        ));
        $userRepo->save(new User(
            id: 'usr_partial',
            username: 'partial',
            email: 'partial@example.com',
            active: true,
            roleIds: ['role_partial'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('partial-password'),
        ));
    }

    public function testUsersSetPasswordRoleFilteringAccountSelfServiceAndAgentTokenDefaults(): void
    {
        // Unauthenticated GET /admin/account redirects to login
        $unauthAccount = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/account'),
        );
        self::assertSame(302, $unauthAccount->getStatusCode());
        self::assertSame('/admin/login', $unauthAccount->getHeaderLine('Location'));

        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');
        [$partialCookie] = $this->login('partial', 'partial-password');

        // 1. Topbar account popover links to /admin/account; /admin/users filters out already-assigned roles & simplifies help copy
        $usersResp = $this->get('/admin/users', $adminCookie);
        self::assertSame(200, $usersResp->getStatusCode());
        $usersHtml = (string) $usersResp->getBody();
        self::assertStringContainsString('href="/admin/account"', $usersHtml);
        self::assertStringContainsString('Account &amp; Password', $usersHtml);
        self::assertStringContainsString('Set Password', $usersHtml);
        self::assertStringNotContainsString('via <code>user.create</code>', $usersHtml);

        // Assign all remaining roles to partial so "All roles assigned" renders for partial
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        foreach ($roleRepo->list(100, 0) as $role) {
            if ($role->id !== 'role_partial') {
                self::assertSame(302, $this->post('/admin/users/assign-role', $adminCookie, [
                    '_csrf' => $adminCsrf,
                    'user_id' => 'usr_partial',
                    'role_id' => $role->id,
                ])->getStatusCode());
            }
        }
        $usersAfterAllRolesHtml = (string) $this->get('/admin/users', $adminCookie)->getBody();
        self::assertStringContainsString('All roles assigned', $usersAfterAllRolesHtml);

        // 2. Admin Set Password resets another user's password via OperationBus (user.set_password) and revokes active sessions
        $mismatchResp = $this->post('/admin/users/set-password', $adminCookie, [
            '_csrf' => $adminCsrf,
            'user_id' => 'usr_partial',
            'password' => 'SecretNewPass123!',
            'password_confirm' => 'DifferentPass999!',
            'revoke_sessions' => '1',
        ]);
        self::assertSame(422, $mismatchResp->getStatusCode());
        $mismatchHtml = (string) $mismatchResp->getBody();
        self::assertStringContainsString('do not match', $mismatchHtml);
        self::assertStringNotContainsString('SecretNewPass123!', $mismatchHtml);
        self::assertStringNotContainsString('DifferentPass999!', $mismatchHtml);

        $shortPwResp = $this->post('/admin/users/set-password', $adminCookie, [
            '_csrf' => $adminCsrf,
            'user_id' => 'usr_partial',
            'password' => 'short',
            'password_confirm' => 'short',
            'revoke_sessions' => '1',
        ]);
        self::assertSame(422, $shortPwResp->getStatusCode());

        $resetResp = $this->post('/admin/users/set-password', $adminCookie, [
            '_csrf' => $adminCsrf,
            'user_id' => 'usr_partial',
            'password' => 'NewAdminSetPass123!',
            'password_confirm' => 'NewAdminSetPass123!',
            'revoke_sessions' => '1',
        ]);
        self::assertSame(302, $resetResp->getStatusCode());
        self::assertSame('/admin/users?status=password_updated', $resetResp->getHeaderLine('Location'));

        // Partial's prior session was revoked -> redirected to /admin/login; new password works!
        self::assertSame(302, $this->get('/admin/account', $partialCookie)->getStatusCode());
        [$newPartialCookie] = $this->login('partial', 'NewAdminSetPass123!');
        self::assertSame(200, $this->get('/admin/account', $newPartialCookie)->getStatusCode());

        // Limited user without user.write receives 403 on admin set-password AND on /admin/account POST
        [$limitedCookie, $limitedCsrf] = $this->login('limited', 'limited-password');
        self::assertSame(403, $this->post('/admin/users/set-password', $limitedCookie, [
            '_csrf' => $limitedCsrf,
            'user_id' => 'usr_partial',
            'password' => 'ForbiddenPass123!',
            'password_confirm' => 'ForbiddenPass123!',
        ])->getStatusCode());
        self::assertSame(403, $this->post('/admin/account', $limitedCookie, [
            '_csrf' => $limitedCsrf,
            'new_password' => 'ForbiddenPass123!',
            'confirm_password' => 'ForbiddenPass123!',
        ])->getStatusCode());

        // Missing CSRF returns 403
        self::assertSame(403, $this->post('/admin/account', $adminCookie, [
            'new_password' => 'NoCsrfPass123!',
            'confirm_password' => 'NoCsrfPass123!',
        ])->getStatusCode());

        // 3. Self-service /admin/account updates ONLY the signed-in actor's password (ignores spoofed user_id)
        $accountGet = $this->get('/admin/account', $adminCookie);
        self::assertSame(200, $accountGet->getStatusCode());
        self::assertSecurityHeadersPresent($accountGet);
        self::assertStringContainsString('Change Password', (string) $accountGet->getBody());

        $accountMismatch = $this->post('/admin/account', $adminCookie, [
            '_csrf' => $adminCsrf,
            'new_password' => 'SelfPassOne123!',
            'confirm_password' => 'SelfPassTwo123!',
        ]);
        self::assertSame(422, $accountMismatch->getStatusCode());
        self::assertStringNotContainsString('SelfPassOne123!', (string) $accountMismatch->getBody());

        $accountUpdateKeepSession = $this->post('/admin/account', $adminCookie, [
            '_csrf' => $adminCsrf,
            'user_id' => 'usr_partial', // must be ignored in favor of actor's own ID (usr_admin)
            'new_password' => 'AdminUpdatedSelf123!',
            'confirm_password' => 'AdminUpdatedSelf123!',
            'revoke_sessions' => '0',
        ]);
        self::assertSame(302, $accountUpdateKeepSession->getStatusCode());
        self::assertSame('/admin/account?status=password_updated', $accountUpdateKeepSession->getHeaderLine('Location'));

        // Current session still works, admin's password changed, and partial's password was NOT changed
        $accountSavedResp = $this->get('/admin/account?status=password_updated', $adminCookie);
        self::assertSame(200, $accountSavedResp->getStatusCode());
        self::assertStringContainsString('Your password has been updated successfully.', (string) $accountSavedResp->getBody());
        [$reloggedAdminCookie, $reloggedAdminCsrf] = $this->login('admin', 'AdminUpdatedSelf123!');
        self::assertNotSame('', $reloggedAdminCookie);
        // Partial can still log in with their own password (proving spoofed user_id was ignored)
        self::assertNotEmpty($this->login('partial', 'NewAdminSetPass123!'));

        // Self-service with revoke_sessions=1 revokes sessions and redirects to /admin/login
        $accountUpdateRevoke = $this->post('/admin/account', $reloggedAdminCookie, [
            '_csrf' => $reloggedAdminCsrf,
            'new_password' => 'AdminUpdatedAgain123!',
            'confirm_password' => 'AdminUpdatedAgain123!',
            'revoke_sessions' => '1',
        ]);
        self::assertSame(302, $accountUpdateRevoke->getStatusCode());
        self::assertSame('/admin/login', $accountUpdateRevoke->getHeaderLine('Location'));
        self::assertSame(302, $this->get('/admin/account', $reloggedAdminCookie)->getStatusCode());

        // 4. AI Agent Tokens: Issued Tokens table appears BEFORE Mint Token form, default TTL is 720 (30 days), and 1-click Scope Presets render
        [$freshAdminCookie] = $this->login('admin', 'AdminUpdatedAgain123!');
        $tokensResp = $this->get('/admin/agent-tokens', $freshAdminCookie);
        self::assertSame(200, $tokensResp->getStatusCode());
        $tokensHtml = (string) $tokensResp->getBody();

        $issuedPos = strpos($tokensHtml, 'Issued AI Agent Tokens');
        $mintPos = strpos($tokensHtml, 'Mint Scoped AI Agent Token');
        self::assertNotFalse($issuedPos);
        self::assertNotFalse($mintPos);
        self::assertLessThan($mintPos, $issuedPos, 'Issued AI Agent Tokens table must appear above the Mint Token form.');

        self::assertStringContainsString('href="#mint-agent-token"', $tokensHtml);
        self::assertStringContainsString('+ Mint Agent Token', $tokensHtml);
        self::assertMatchesRegularExpression('/<option[^>]*value="720"[^>]*selected[^>]*>30 days<\/option>/s', $tokensHtml);
        self::assertStringContainsString('data-scope-preset="editorial_drafter"', $tokensHtml);
        self::assertStringContainsString('Editorial Drafter', $tokensHtml);
        self::assertStringContainsString('data-scope-preset="proposal_only"', $tokensHtml);
        self::assertStringContainsString('Proposal-Only Agent', $tokensHtml);
        self::assertStringContainsString('data-scope-preset="read_only_auditor"', $tokensHtml);
        self::assertStringContainsString('Read-Only Auditor', $tokensHtml);
    }

    public function testUpstreamUserAndRoleLifecycleWiringWhenOperationsRegistered(): void
    {
        [$cookie, $csrf] = $this->login('admin', 'admin-password');
        $registry = $this->kernel->container()->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);

        self::assertTrue($registry->has('user.update'));
        self::assertTrue($registry->has('user.revoke_role'));
        self::assertTrue($registry->has('role.update'));
        self::assertTrue($registry->has('role.delete'));

        // UI controls light up automatically
        $usersWithOps = (string) $this->get('/admin/users', $cookie)->getBody();
        self::assertStringContainsString('/admin/users/update', $usersWithOps);
        self::assertStringContainsString('/admin/users/revoke-role', $usersWithOps);

        $rolesWithOps = (string) $this->get('/admin/roles?edit_role=role_partial', $cookie)->getBody();
        self::assertStringContainsString('/admin/roles/update', $rolesWithOps);
        self::assertStringContainsString('/admin/roles/delete', $rolesWithOps);
        self::assertStringContainsString('Edit RBAC Role', $rolesWithOps);

        // Dry-run previews + live updates + lockout conflict 422
        $userPreview = $this->post('/admin/users/update', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'user_id' => 'usr_partial',
            'email' => 'updated@example.com',
            'active' => '0',
        ]);
        self::assertSame(200, $userPreview->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Update User Account', (string) $userPreview->getBody());

        $selfDeactivate = $this->post('/admin/users/update', $cookie, [
            '_csrf' => $csrf,
            'user_id' => 'usr_admin',
            'email' => 'admin@example.com',
            'active' => '0',
        ]);
        self::assertSame(422, $selfDeactivate->getStatusCode());
        self::assertStringContainsString('cannot deactivate their own user account', (string) $selfDeactivate->getBody());

        $userLive = $this->post('/admin/users/update', $cookie, [
            '_csrf' => $csrf,
            'user_id' => 'usr_partial',
            'email' => 'updated@example.com',
            'active' => '0',
        ]);
        self::assertSame(302, $userLive->getStatusCode());
        self::assertSame('/admin/users?status=user_updated', $userLive->getHeaderLine('Location'));

        $revokePreview = $this->post('/admin/users/revoke-role', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'user_id' => 'usr_partial',
            'role_id' => 'role_partial',
        ]);
        self::assertSame(200, $revokePreview->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Revoke Role', (string) $revokePreview->getBody());

        $revokeLive = $this->post('/admin/users/revoke-role', $cookie, [
            '_csrf' => $csrf,
            'user_id' => 'usr_partial',
            'role_id' => 'role_partial',
        ]);
        self::assertSame(302, $revokeLive->getStatusCode());
        self::assertSame('/admin/users?status=role_revoked', $revokeLive->getHeaderLine('Location'));

        $roleUpdatePreview = $this->post('/admin/roles/update', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'role_id' => 'role_partial',
            'label' => 'Updated Partial Role',
            'permissions' => ['user.read', 'role.read'],
        ]);
        self::assertSame(200, $roleUpdatePreview->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Update RBAC Role', (string) $roleUpdatePreview->getBody());

        $roleUpdateLive = $this->post('/admin/roles/update', $cookie, [
            '_csrf' => $csrf,
            'role_id' => 'role_partial',
            'label' => 'Updated Partial Role',
            'permissions' => ['user.read', 'role.read'],
        ]);
        self::assertSame(302, $roleUpdateLive->getStatusCode());
        self::assertSame('/admin/roles?status=role_updated', $roleUpdateLive->getHeaderLine('Location'));

        $roleDeletePreview = $this->post('/admin/roles/delete', $cookie, [
            '_csrf' => $csrf,
            'dry_run' => '1',
            'role_id' => 'role_partial',
        ]);
        self::assertSame(200, $roleDeletePreview->getStatusCode());
        self::assertStringContainsString('Dry-Run Preview — Delete RBAC Role', (string) $roleDeletePreview->getBody());

        $roleDeleteLive = $this->post('/admin/roles/delete', $cookie, [
            '_csrf' => $csrf,
            'role_id' => 'role_partial',
        ]);
        self::assertSame(302, $roleDeleteLive->getStatusCode());
        self::assertSame('/admin/roles?status=role_deleted', $roleDeleteLive->getHeaderLine('Location'));

        // RBAC: limited user gets 403 on all 4 upstream operations
        [$limitedCookie, $limitedCsrf] = $this->login('limited', 'limited-password');
        self::assertSame(403, $this->post('/admin/users/update', $limitedCookie, ['_csrf' => $limitedCsrf, 'user_id' => 'usr_partial', 'email' => 'x@example.com'])->getStatusCode());
        self::assertSame(403, $this->post('/admin/users/revoke-role', $limitedCookie, ['_csrf' => $limitedCsrf, 'user_id' => 'usr_partial', 'role_id' => 'role_partial'])->getStatusCode());
        self::assertSame(403, $this->post('/admin/roles/update', $limitedCookie, ['_csrf' => $limitedCsrf, 'role_id' => 'role_partial', 'label' => 'Nope', 'permissions' => ['user.read']])->getStatusCode());
        self::assertSame(403, $this->post('/admin/roles/delete', $limitedCookie, ['_csrf' => $limitedCsrf, 'role_id' => 'role_partial'])->getStatusCode());
    }

    public function testSystemRoleGuardrailsOnRolesAndUsersAndReadPublishedPermissionBuilder(): void
    {
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);

        // Seed built-in Anonymous Visitor system role with a bundle-scoped read_published permission
        $roleRepo->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: 'anonymous',
            label: 'Anonymous Visitor',
            permissions: ['entity.content.article.read_published'],
        ));

        // Seed entity types and bundles for read_published permission discovery
        $adminActor = new AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );
        $adminCtx = new ExecutionContext(actor: $adminActor, correlationId: 'test-seed-read-published-schema');
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'page', 'label' => 'Page'],
            context: $adminCtx,
        ));

        [$cookie, $csrf] = $this->login('admin', 'admin-password');

        // 1. /admin/roles: role_admin and role_anonymous display System badge and omit Delete / Preview Delete buttons
        $rolesResp = $this->get('/admin/roles', $cookie);
        self::assertSame(200, $rolesResp->getStatusCode());
        $rolesHtml = (string) $rolesResp->getBody();

        foreach (['role_admin', AuthenticatedActor::ANONYMOUS_ROLE_ID] as $systemRoleId) {
            $pattern = '/<tr>(?:(?!<\/tr>).)*<code>' . preg_quote($systemRoleId, '/') . '<\/code>(?:(?!<\/tr>).)*<\/tr>/s';
            if (preg_match($pattern, $rolesHtml, $matches) !== 1) {
                self::fail("Expected table row for {$systemRoleId}");
            }
            $rowHtml = $matches[0];

            self::assertStringContainsString('<span class="badge badge-actor-system">System</span>', $rowHtml, $systemRoleId);
            self::assertStringContainsString('edit_role=' . $systemRoleId, $rowHtml, $systemRoleId);
            self::assertStringNotContainsString('/admin/roles/delete', $rowHtml, $systemRoleId);
            self::assertStringNotContainsString('Preview Delete', $rowHtml, $systemRoleId);
            self::assertStringNotContainsString('>Delete<', $rowHtml, $systemRoleId);
        }

        // Custom role (role_limited) has NO System badge and retains Preview Delete + Delete buttons
        $customPattern = '/<tr>(?:(?!<\/tr>).)*<code>role_limited<\/code>(?:(?!<\/tr>).)*<\/tr>/s';
        if (preg_match($customPattern, $rolesHtml, $customMatches) !== 1) {
            self::fail('Expected table row for role_limited');
        }
        $customRowHtml = $customMatches[0];
        self::assertStringNotContainsString('badge-actor-system', $customRowHtml);
        self::assertStringContainsString('/admin/roles/delete', $customRowHtml);
        self::assertStringContainsString('Preview Delete', $customRowHtml);
        self::assertStringContainsString('>Delete</button>', $customRowHtml);

        // 2. /admin/users: role_anonymous is excluded from Initial Roles checkboxes, Assign Role dropdowns, and Available Roles count
        $usersResp = $this->get('/admin/users', $cookie);
        self::assertSame(200, $usersResp->getStatusCode());
        $usersHtml = (string) $usersResp->getBody();

        self::assertStringNotContainsString('value="role_anonymous"', $usersHtml);
        self::assertStringNotContainsString('Anonymous Visitor (anonymous)', $usersHtml);
        // 3 assignable roles (role_admin, role_limited, role_partial), excluding role_anonymous
        self::assertMatchesRegularExpression('/Available Roles<\/p>\s*<p class="kpi-value">3<\/p>/', $usersHtml);
        self::assertStringContainsString('value="role_admin"', $usersHtml);
        self::assertStringContainsString('value="role_limited"', $usersHtml);

        // Assigning all non-anonymous roles to usr_partial shows "All roles assigned" even though role_anonymous exists
        foreach (['role_admin', 'role_limited'] as $assignableRoleId) {
            self::assertSame(302, $this->post('/admin/users/assign-role', $cookie, [
                '_csrf' => $csrf,
                'user_id' => 'usr_partial',
                'role_id' => $assignableRoleId,
            ])->getStatusCode());
        }
        $usersAfterAllAssigned = (string) $this->get('/admin/users', $cookie)->getBody();
        self::assertStringContainsString('All roles assigned', $usersAfterAllAssigned);

        // 3. Edit role_anonymous: bundle-scoped read_published checkbox is pre-checked (not dumped into Additional Permissions)
        $editAnonResp = $this->get('/admin/roles?edit_role=' . AuthenticatedActor::ANONYMOUS_ROLE_ID, $cookie);
        self::assertSame(200, $editAnonResp->getStatusCode());
        $editAnonHtml = (string) $editAnonResp->getBody();

        self::assertMatchesRegularExpression(
            '/value="entity\.content\.article\.read_published"[^>]*checked/s',
            $editAnonHtml,
        );
        self::assertStringContainsString('value="entity.content.page.read_published"', $editAnonHtml);
        self::assertStringContainsString('value="entity.content.read_published"', $editAnonHtml);
        self::assertMatchesRegularExpression(
            '/<textarea[^>]*id="edit_role_custom_permissions"[^>]*><\/textarea>/',
            $editAnonHtml,
        );

        // Updating role_anonymous via read_published checkboxes persists cleanly
        $updateAnonResp = $this->post('/admin/roles/update', $cookie, [
            '_csrf' => $csrf,
            'role_id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'label' => 'Anonymous Visitor',
            'permissions' => ['entity.content.article.read_published', 'entity.content.page.read_published'],
        ]);
        self::assertSame(302, $updateAnonResp->getStatusCode());
        self::assertSame('/admin/roles?status=role_updated', $updateAnonResp->getHeaderLine('Location'));

        $updatedAnon = $roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($updatedAnon);
        self::assertSame(
            ['entity.content.article.read_published', 'entity.content.page.read_published'],
            $updatedAnon->permissions,
        );

        // Creating a new role with entity-level + bundle-scoped read_published checkboxes persists cleanly
        $createReaderResp = $this->post('/admin/roles/create', $cookie, [
            '_csrf' => $csrf,
            'name' => 'public_reader',
            'label' => 'Public Reader',
            'permissions' => ['entity.content.read_published', 'entity.content.article.read_published'],
        ]);
        self::assertSame(302, $createReaderResp->getStatusCode());

        $publicReader = $roleRepo->findByName('public_reader');
        self::assertNotNull($publicReader);
        self::assertSame(
            ['entity.content.read_published', 'entity.content.article.read_published'],
            $publicReader->permissions,
        );
    }

    public function testInitializeAnonymousRoleAndSafeReadPublishedEditingGuardrails(): void
    {
        $roleRepo = $this->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roleRepo);
        $userRepo = $this->kernel->container()->get(UserRepositoryInterface::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $userRepo);

        $now = new DateTimeImmutable('2026-12-22T06:00:00Z', new DateTimeZone('UTC'));

        // Seed role_read_only (role.read without role.admin) and role_admin_only (role.admin without role.read)
        $roleRepo->save(new Role(
            id: 'role_read_only',
            name: 'role_read_only',
            label: 'Role Reader',
            permissions: ['role.read'],
        ));
        $userRepo->save(new User(
            id: 'usr_role_reader',
            username: 'role_reader',
            email: 'role-reader@example.com',
            active: true,
            roleIds: ['role_read_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('reader-password'),
        ));

        $roleRepo->save(new Role(
            id: 'role_admin_only',
            name: 'role_admin_only',
            label: 'Role Admin Only',
            permissions: ['role.admin'],
        ));
        $userRepo->save(new User(
            id: 'usr_role_admin_only',
            username: 'role_admin_only',
            email: 'role-admin-only@example.com',
            active: true,
            roleIds: ['role_admin_only'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: TestPasswordHasher::hash('admin-only-password'),
        ));

        // Seed entity types and bundles for read_published permission discovery
        $adminActor = new AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );
        $adminCtx = new ExecutionContext(actor: $adminActor, correlationId: 'test-seed-anon-guardrails');
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'page', 'label' => 'Page'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'taxonomy', 'label' => 'Taxonomy'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag'],
            context: $adminCtx,
        ));

        self::assertNull($roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID));

        // 1. Unauthenticated POST redirects to /admin/login
        $unauthInit = $this->httpKernel->handle(
            $this->psr17->createServerRequest('POST', 'http://localhost/admin/roles/initialize-anonymous'),
        );
        self::assertSame(302, $unauthInit->getStatusCode());
        self::assertSame('/admin/login', $unauthInit->getHeaderLine('Location'));

        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');
        [$readerCookie, $readerCsrf] = $this->login('role_reader', 'reader-password');
        [$adminOnlyCookie, $adminOnlyCsrf] = $this->login('role_admin_only', 'admin-only-password');

        // 2. When role_anonymous is absent, admin with role.admin sees the Initialize action button; role.read-only user does not
        $adminRolesHtml = (string) $this->get('/admin/roles', $adminCookie)->getBody();
        self::assertStringContainsString('action="/admin/roles/initialize-anonymous"', $adminRolesHtml);
        self::assertStringContainsString('Initialize Anonymous Role (role_anonymous)', $adminRolesHtml);

        $readerRolesResp = $this->get('/admin/roles', $readerCookie);
        self::assertSame(200, $readerRolesResp->getStatusCode());
        $readerRolesHtml = (string) $readerRolesResp->getBody();
        self::assertStringNotContainsString('/admin/roles/initialize-anonymous', $readerRolesHtml);
        self::assertStringNotContainsString('Initialize Anonymous Role (role_anonymous)', $readerRolesHtml);

        // 3. CSRF and RBAC checks on POST /admin/roles/initialize-anonymous
        $missingCsrfResp = $this->post('/admin/roles/initialize-anonymous', $adminCookie, []);
        self::assertSame(403, $missingCsrfResp->getStatusCode());
        self::assertSecurityHeadersPresent($missingCsrfResp);
        self::assertNull($roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID));

        $readerInitResp = $this->post('/admin/roles/initialize-anonymous', $readerCookie, [
            '_csrf' => $readerCsrf,
        ]);
        self::assertSame(403, $readerInitResp->getStatusCode());
        self::assertSecurityHeadersPresent($readerInitResp);
        self::assertNull($roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID));

        // 4. Name collision with a different role ID returns 422 (does NOT falsely report role_anonymous as initialized)
        $roleRepo->save(new Role(
            id: 'role_custom_anon_collision',
            name: 'anonymous',
            label: 'Colliding Custom Role',
            permissions: [],
        ));
        $collisionResp = $this->post('/admin/roles/initialize-anonymous', $adminCookie, [
            '_csrf' => $adminCsrf,
        ]);
        self::assertSame(422, $collisionResp->getStatusCode());
        self::assertStringContainsString('A role with name &quot;anonymous&quot; already exists.', (string) $collisionResp->getBody());
        self::assertNull($roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID));
        $roleRepo->delete('role_custom_anon_collision');

        // 5. Admin initializes role_anonymous with zero permissions
        $initResp = $this->post('/admin/roles/initialize-anonymous', $adminCookie, [
            '_csrf' => $adminCsrf,
        ]);
        self::assertSame(302, $initResp->getStatusCode());
        self::assertSame('/admin/roles?status=anonymous_role_initialized', $initResp->getHeaderLine('Location'));

        $createdAnon = $roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($createdAnon);
        self::assertSame('anonymous', $createdAnon->name);
        self::assertSame('Anonymous Visitor', $createdAnon->label);
        self::assertSame([], $createdAnon->permissions);

        $afterInitResp = $this->get('/admin/roles?status=anonymous_role_initialized', $adminCookie);
        self::assertSame(200, $afterInitResp->getStatusCode());
        $afterInitHtml = (string) $afterInitResp->getBody();
        self::assertStringContainsString(
            'Anonymous role (role_anonymous) initialized with zero permissions (deny-all).',
            $afterInitHtml,
        );
        self::assertStringNotContainsString('/admin/roles/initialize-anonymous', $afterInitHtml);
        self::assertStringContainsString('None (deny-all)', $afterInitHtml);

        // 6. Idempotency when already present: preserves existing label and permissions untouched, and still enforces RBAC
        $roleRepo->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: 'anonymous',
            label: 'Public Guests',
            permissions: ['entity.content.article.read_published', 'schema.read', 'custom.public.search'],
        ));

        $idempotentResp = $this->post('/admin/roles/initialize-anonymous', $adminCookie, [
            '_csrf' => $adminCsrf,
        ]);
        self::assertSame(302, $idempotentResp->getStatusCode());
        self::assertSame('/admin/roles?status=anonymous_role_exists', $idempotentResp->getHeaderLine('Location'));

        $existsPageHtml = (string) $this->get('/admin/roles?status=anonymous_role_exists', $adminCookie)->getBody();
        self::assertStringContainsString('Anonymous role (role_anonymous) is already initialized.', $existsPageHtml);

        // Actor with role.admin only (no role.read) also succeeds idempotently via exception fallback
        $adminOnlyIdempotentResp = $this->post('/admin/roles/initialize-anonymous', $adminOnlyCookie, [
            '_csrf' => $adminOnlyCsrf,
        ]);
        self::assertSame(302, $adminOnlyIdempotentResp->getStatusCode());
        self::assertSame('/admin/roles?status=anonymous_role_exists', $adminOnlyIdempotentResp->getHeaderLine('Location'));

        // Actor without role.admin STILL gets 403 even when role_anonymous already exists
        $readerRetryResp = $this->post('/admin/roles/initialize-anonymous', $readerCookie, [
            '_csrf' => $readerCsrf,
        ]);
        self::assertSame(403, $readerRetryResp->getStatusCode());

        // Existing role_anonymous label and permissions remain untouched
        $preservedAnon = $roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($preservedAnon);
        self::assertSame('Public Guests', $preservedAnon->label);
        self::assertSame(
            ['entity.content.article.read_published', 'schema.read', 'custom.public.search'],
            $preservedAnon->permissions,
        );

        // 7. Editing role_anonymous displays prominent warning banner, filters checkboxes to *.read_published,
        //    and cleanly surfaces pre-existing custom permissions granted via CLI/MCP
        $editAnonResp = $this->get('/admin/roles?edit_role=' . AuthenticatedActor::ANONYMOUS_ROLE_ID, $adminCookie);
        self::assertSame(200, $editAnonResp->getStatusCode());
        $editAnonHtml = (string) $editAnonResp->getBody();

        if (preg_match('/<section class="card" id="edit-role-card".*?<\/section>/s', $editAnonHtml, $editCardMatch) !== 1) {
            self::fail('Expected #edit-role-card section when editing role_anonymous.');
        }
        $editCardHtml = $editCardMatch[0];

        self::assertStringContainsString('alert alert-warning', $editCardHtml);
        self::assertStringContainsString('Public Anonymous Access Warning:', $editCardHtml);
        self::assertStringContainsString('all unauthenticated public visitors', $editCardHtml);
        self::assertStringContainsString('*.read_published', $editCardHtml);

        // Every checkbox inside #edit-role-card must be a *.read_published permission
        self::assertMatchesRegularExpression('/value="entity\.content\.article\.read_published"[^>]*checked/s', $editCardHtml);
        self::assertStringContainsString('value="entity.content.read_published"', $editCardHtml);
        self::assertStringContainsString('value="entity.content.page.read_published"', $editCardHtml);
        self::assertStringContainsString('value="entity.taxonomy.read_published"', $editCardHtml);
        self::assertStringContainsString('value="entity.taxonomy.tag.read_published"', $editCardHtml);

        foreach ([
            'entity.content.read',
            'entity.content.create',
            'entity.content.update',
            'entity.content.delete',
            'entity.content.transition',
            'schema.read',
            'schema.modify',
            'config.read',
            'config.write',
            'user.admin',
            'role.admin',
            'agent_token.write',
            'audit.read',
            'log.admin',
            'proposal.review',
        ] as $excludedCheckbox) {
            self::assertStringNotContainsString(
                sprintf('value="%s"', $excludedCheckbox),
                $editCardHtml,
                "Unexpected non-read_published checkbox {$excludedCheckbox} inside #edit-role-card",
            );
        }

        // Pre-existing custom permissions are surfaced both in warning callout and textarea
        self::assertStringContainsString('Pre-existing custom permissions detected:', $editCardHtml);
        self::assertStringContainsString('<code>schema.read</code>', $editCardHtml);
        self::assertStringContainsString('<code>custom.public.search</code>', $editCardHtml);
        self::assertMatchesRegularExpression(
            '/<textarea[^>]*id="edit_role_custom_permissions"[^>]*>schema\.read\ncustom\.public\.search<\/textarea>/s',
            $editCardHtml,
        );

        // Create RBAC Role form on the same page retains the full permission matrix
        if (preg_match('/<section class="card" aria-labelledby="create-role-heading".*?<\/section>/s', $editAnonHtml, $createCardMatch) !== 1) {
            self::fail('Expected Create RBAC Role card on /admin/roles.');
        }
        $createCardHtml = $createCardMatch[0];
        self::assertStringContainsString('value="entity.content.create"', $createCardHtml);
        self::assertStringContainsString('value="role.admin"', $createCardHtml);

        // 8. Dry-run preview while editing role_anonymous keeps guardrails and partitions any non-safe permissions into custom_permissions
        $dryRunResp = $this->post('/admin/roles/update', $adminCookie, [
            '_csrf' => $adminCsrf,
            'dry_run' => '1',
            'role_id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'label' => 'Public Guests',
            'permissions' => ['entity.content.article.read_published', 'entity.content.page.read_published', 'schema.read'],
            'custom_permissions' => 'custom.public.search',
        ]);
        self::assertSame(200, $dryRunResp->getStatusCode());
        $dryRunHtml = (string) $dryRunResp->getBody();
        self::assertStringContainsString('Dry-Run Preview — Update RBAC Role', $dryRunHtml);
        if (preg_match('/<section class="card" id="edit-role-card".*?<\/section>/s', $dryRunHtml, $dryRunEditCardMatch) !== 1) {
            self::fail('Expected #edit-role-card in dry-run response.');
        }
        self::assertStringContainsString('Public Anonymous Access Warning:', $dryRunEditCardMatch[0]);
        self::assertStringNotContainsString('value="schema.read"', $dryRunEditCardMatch[0]);
        self::assertMatchesRegularExpression(
            '/<textarea[^>]*id="edit_role_custom_permissions"[^>]*>schema\.read\ncustom\.public\.search<\/textarea>/s',
            $dryRunEditCardMatch[0],
        );

        // 9. Saving role_anonymous update preserves pre-existing custom permissions alongside newly checked read_published items
        $liveUpdateResp = $this->post('/admin/roles/update', $adminCookie, [
            '_csrf' => $adminCsrf,
            'role_id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'label' => 'Public Guests',
            'permissions' => ['entity.content.article.read_published', 'entity.content.page.read_published'],
            'custom_permissions' => "schema.read\ncustom.public.search",
        ]);
        self::assertSame(302, $liveUpdateResp->getStatusCode());
        self::assertSame('/admin/roles?status=role_updated', $liveUpdateResp->getHeaderLine('Location'));

        $updatedAnon = $roleRepo->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($updatedAnon);
        self::assertSame(
            [
                'entity.content.article.read_published',
                'entity.content.page.read_published',
                'schema.read',
                'custom.public.search',
            ],
            $updatedAnon->permissions,
        );

        // 10. Editing a regular role does NOT display anonymous warning and keeps full checkbox matrix
        $editPartialResp = $this->get('/admin/roles?edit_role=role_partial', $adminCookie);
        self::assertSame(200, $editPartialResp->getStatusCode());
        $editPartialHtml = (string) $editPartialResp->getBody();
        if (preg_match('/<section class="card" id="edit-role-card".*?<\/section>/s', $editPartialHtml, $partialCardMatch) !== 1) {
            self::fail('Expected #edit-role-card when editing role_partial.');
        }
        self::assertStringNotContainsString('Public Anonymous Access Warning:', $partialCardMatch[0]);
        self::assertStringContainsString('value="role.admin"', $partialCardMatch[0]);
        self::assertStringContainsString('value="entity.content.create"', $partialCardMatch[0]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username, string $password): array
    {
        $authenticator = $this->kernel->container()->get(SessionAuthenticatorInterface::class);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $authenticator);

        $issued = $authenticator->loginWithPassword($username, $password);

        return [$issued->plaintextToken, $issued->session->csrfToken];
    }

    private function get(string $path, string $sessionCookie): ResponseInterface
    {
        $request = $this->psr17
            ->createServerRequest('GET', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]);

        return $this->httpKernel->handle($request);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, string $sessionCookie, array $body): ResponseInterface
    {
        $request = $this->psr17
            ->createServerRequest('POST', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
            ->withParsedBody($body);

        return $this->httpKernel->handle($request);
    }

    public function testMcpSnippetHelpersStripUriUserInfoAndMarkPlaintextTokenSensitive(): void
    {
        // 1. Both MCP snippet helpers carry #[SensitiveParameter] on $plaintextToken
        foreach (['buildStreamableHttpMcpSnippet', 'buildStdioMcpSnippet'] as $methodName) {
            $method = new ReflectionMethod(AgentTokenAdminController::class, $methodName);
            $tokenParam = null;
            foreach ($method->getParameters() as $param) {
                if ($param->getName() === 'plaintextToken') {
                    $tokenParam = $param;
                    break;
                }
            }
            self::assertNotNull($tokenParam, sprintf('Expected $plaintextToken parameter on %s().', $methodName));
            self::assertNotEmpty(
                $tokenParam->getAttributes(SensitiveParameter::class),
                sprintf('Expected #[SensitiveParameter] on %s($plaintextToken).', $methodName),
            );
        }

        // 2. Streamable HTTP MCP snippet excludes URI userinfo and preserves host + non-standard port
        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');
        $request = $this->psr17
            ->createServerRequest('POST', 'https://secret_user:top_secret@cms.example.test:8443/admin/agent-tokens/create')
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $adminCookie])
            ->withHeader('X-CSRF-Token', $adminCsrf)
            ->withParsedBody([
                '_csrf' => $adminCsrf,
                'name' => 'userinfo-hardening-bot',
                'scopes' => ['schema.read'],
                'ttl_hours' => '24',
            ]);

        $response = $this->httpKernel->handle($request);
        self::assertSame(201, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('https://cms.example.test:8443/mcp', $html);
        self::assertStringNotContainsString('secret_user', $html);
        self::assertStringNotContainsString('top_secret', $html);
    }

    public function testAccessAdminControllerFacadeDelegatesToSubDomainControllers(): void
    {
        $facade = $this->kernel->container()->get(AccessAdminController::class);
        self::assertInstanceOf(AccessAdminController::class, $facade);

        $adminActor = new AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );

        $withActor = fn(string $method, string $path, array $body = []): ServerRequestInterface => $this->psr17
            ->createServerRequest($method, 'http://localhost' . $path)
            ->withAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE, $adminActor)
            ->withParsedBody($body);

        self::assertSame(200, $facade->users($withActor('GET', '/admin/users'))->getStatusCode());
        self::assertSame(200, $facade->account($withActor('GET', '/admin/account'))->getStatusCode());
        self::assertSame(200, $facade->roles($withActor('GET', '/admin/roles'))->getStatusCode());
        self::assertSame(302, $facade->initializeAnonymousRole($withActor('POST', '/admin/roles/initialize-anonymous'))->getStatusCode());
        self::assertSame(200, $facade->agentTokens($withActor('GET', '/admin/agent-tokens'))->getStatusCode());
    }

    public function testRolesPermissionGridAndUsersEmailResponsiveLayoutRegression(): void
    {
        // 1. Verify CSS containment rules for /admin/roles permission checkbox grid and /admin/users email column
        $cssResponse = $this->httpKernel->handle(
            $this->psr17->createServerRequest('GET', 'http://localhost/admin/assets/admin.css'),
        );
        self::assertSame(200, $cssResponse->getStatusCode());
        $css = (string) $cssResponse->getBody();

        self::assertMatchesRegularExpression(
            '/\.checkbox-grid\s*\{[^}]*grid-template-columns:\s*repeat\(auto-fill,\s*minmax\(min\(100%,\s*280px\),\s*1fr\)\);/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.checkbox-grid\s*>\s*\*\s*\{[^}]*min-width:\s*0;[^}]*max-width:\s*100%;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.checkbox-grid\s*>\s*\.form-checkbox\s*>\s*span\s*\{[^}]*min-width:\s*0;[^}]*overflow-wrap:\s*anywhere;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.permission-group\s*\{[^}]*min-width:\s*0;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.permission-option\s*\{[^}]*min-width:\s*0;[^}]*max-width:\s*100%;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.permission-option-text\s*\{[^}]*min-width:\s*0;[^}]*flex:\s*1 1 auto;[^}]*overflow-wrap:\s*anywhere;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.permission-option-text\s+code\s*\{[^}]*overflow-wrap:\s*anywhere;/s',
            $css,
        );
        self::assertMatchesRegularExpression(
            '/\.table-wrap\s*\{[^}]*overflow-x:\s*auto;/s',
            $css,
        );

        if (preg_match('/\.users-table-email\s*\{([^}]*)\}/s', $css, $emailRule) !== 1) {
            self::fail('Expected .users-table-email CSS rule in assets/admin.css.');
        }
        self::assertStringContainsString('white-space: nowrap;', $emailRule[1]);
        self::assertStringNotContainsString('overflow-wrap: anywhere', $emailRule[1]);

        // 2. Verify /admin/roles renders long bundle-scoped read_published permissions inside .checkbox-grid > .permission-option
        $adminActor = new AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            roleIds: ['role_admin'],
        );
        $adminCtx = new ExecutionContext(actor: $adminActor, correlationId: 'test-seed-responsive-roles-schema');
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'care_guide', 'label' => 'Care Guide'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'taxonomy', 'label' => 'Taxonomy'],
            context: $adminCtx,
        ));
        $this->operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'taxonomy', 'id' => 'bird_group', 'label' => 'Bird Group'],
            context: $adminCtx,
        ));

        [$adminCookie, $adminCsrf] = $this->login('admin', 'admin-password');
        $rolesResp = $this->get('/admin/roles?edit_role=role_admin', $adminCookie);
        self::assertSame(200, $rolesResp->getStatusCode());
        $rolesHtml = (string) $rolesResp->getBody();

        foreach ([
            'entity.content.care_guide.read_published',
            'entity.taxonomy.bird_group.read_published',
        ] as $permission) {
            self::assertMatchesRegularExpression(
                '/<label class="form-checkbox permission-option">\s*<input[^>]*value="' . preg_quote($permission, '/') . '"[^>]*>\s*<span class="permission-option-text">\s*<code>' . preg_quote($permission, '/') . '<\/code>/s',
                $rolesHtml,
            );
        }

        // 3. Verify /admin/users renders long email in .users-table-email inside .table-wrap alongside Set Password / Edit actions
        $createResp = $this->postUrlEncoded('/admin/users/create', $adminCookie, [
            '_csrf' => $adminCsrf,
            'username' => 'clara',
            'email' => 'clara@domesticbirds.local',
            'password' => 'clara-secret-pass-99',
            'active' => '1',
        ]);
        self::assertSame(302, $createResp->getStatusCode());

        $usersResp = $this->get('/admin/users', $adminCookie);
        self::assertSame(200, $usersResp->getStatusCode());
        $usersHtml = (string) $usersResp->getBody();
        self::assertStringContainsString('<div class="table-wrap">', $usersHtml);
        self::assertStringContainsString('<td class="users-table-email">clara@domesticbirds.local</td>', $usersHtml);
        self::assertStringContainsString('<div class="user-row-actions">', $usersHtml);
        self::assertStringContainsString('<summary class="btn btn-secondary btn-sm">Set Password</summary>', $usersHtml);
        self::assertStringContainsString('<summary class="btn btn-secondary btn-sm">Edit</summary>', $usersHtml);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postUrlEncoded(string $path, string $sessionCookie, array $body): ResponseInterface
    {
        $encoded = http_build_query($body);
        $request = $this->psr17
            ->createServerRequest('POST', 'http://localhost' . $path)
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->psr17->createStream($encoded));

        if (is_string($body['_csrf'] ?? null) && $body['_csrf'] !== '') {
            $request = $request->withHeader('X-CSRF-Token', $body['_csrf']);
        }

        return $this->httpKernel->handle($request);
    }

    private static function assertSecurityHeadersPresent(ResponseInterface $response): void
    {
        self::assertSame(
            AdminSecurityHeadersMiddleware::CONTENT_SECURITY_POLICY,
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
        self::assertSame(
            AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL,
            $response->getHeaderLine('Cache-Control'),
        );
    }
}
