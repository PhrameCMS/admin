<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AccessAdminController;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AuditAdminController;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;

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

        $this->kernel = new Kernel(modules: [
            new DatabaseModule('memory'),
            new RoutingModule(),
            new ConfigModule(),
            new UserModule(),
            new EntityModule(),
            new AdminModule(secureCookie: false),
        ]);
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
        self::assertStringContainsString('admin@example.com', (string) $usersResp->getBody());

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

        // 5. Revoke AI Agent Token via POST /admin/agent-tokens/revoke
        $tokens = $this->agentTokenRepository->list(50, 0);
        $editorialTokenId = '';
        foreach ($tokens as $token) {
            if ($token->name === 'editorial-bot') {
                $editorialTokenId = $token->id;
            }
        }
        self::assertNotSame('', $editorialTokenId);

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
        self::assertStringContainsString('Revoked', $revokedHtml);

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

        // Unfiltered GET /admin/audit renders both allowed and denied operations with badges & metadata
        $allResp = $this->get('/admin/audit', $cookie);
        self::assertSame(200, $allResp->getStatusCode());
        self::assertSecurityHeadersPresent($allResp);
        $allHtml = (string) $allResp->getBody();

        self::assertStringContainsString('AI Agent', $allHtml);
        self::assertStringContainsString('Human', $allHtml);
        self::assertStringContainsString($agentActor->id(), $allHtml);
        self::assertStringContainsString('On behalf of:', $allHtml);
        self::assertStringContainsString('usr_admin', $allHtml);
        self::assertStringContainsString('corr-agent-allowed', $allHtml);
        self::assertStringContainsString('corr-agent-denied', $allHtml);
        self::assertStringContainsString('Dry Run', $allHtml);
        self::assertStringContainsString('Denied (RBAC)', $allHtml);
        self::assertStringContainsString('audit-row-denied', $allHtml);
        self::assertStringContainsString('Missing permissions:', $allHtml);
        self::assertStringContainsString('role.admin', $allHtml);
        self::assertStringContainsString('Append-Only', $allHtml);

        // Filter: actor_type=agent & outcome=denied -> ONLY the denied agent op appears
        $deniedAgentResp = $this->get('/admin/audit?actor_type=agent&outcome=denied', $cookie);
        self::assertSame(200, $deniedAgentResp->getStatusCode());
        $deniedAgentHtml = (string) $deniedAgentResp->getBody();
        self::assertStringContainsString('corr-agent-denied', $deniedAgentHtml);
        self::assertStringContainsString('role.admin', $deniedAgentHtml);
        self::assertStringNotContainsString('corr-agent-allowed', $deniedAgentHtml);
        self::assertStringNotContainsString('agent_token.create', $deniedAgentHtml);
        self::assertStringContainsString('Reset Filters', $deniedAgentHtml);

        // Filter: actor_type=agent & outcome=success -> ONLY the permitted agent op appears
        $allowedAgentResp = $this->get('/admin/audit?actor_type=agent&outcome=success', $cookie);
        self::assertSame(200, $allowedAgentResp->getStatusCode());
        $allowedAgentHtml = (string) $allowedAgentResp->getBody();
        self::assertStringContainsString('corr-agent-allowed', $allowedAgentHtml);
        self::assertStringNotContainsString('corr-agent-denied', $allowedAgentHtml);

        // Filter: actor_id + operation + limit=1
        $targetedResp = $this->get(
            sprintf('/admin/audit?actor_id=%s&operation=entity.schema&limit=1', rawurlencode($agentActor->id())),
            $cookie,
        );
        self::assertSame(200, $targetedResp->getStatusCode());
        $targetedHtml = (string) $targetedResp->getBody();
        self::assertStringContainsString('corr-agent-allowed', $targetedHtml);
        self::assertStringNotContainsString('corr-agent-denied', $targetedHtml);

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

        $partialMintResp = $this->post('/admin/agent-tokens/create', $partialCookie, [
            '_csrf' => $partialCsrf,
            'name' => 'partial-writer-bot',
            'scopes' => ['schema.read'],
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
            self::fail('Expected AdminException when actor attribute is missing.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }

        try {
            $auditController->index($unauthRequest);
            self::fail('Expected AdminException when actor attribute is missing.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('Authenticated actor is required', $exception->getMessage());
        }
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
            passwordHash: password_hash('admin-password', PASSWORD_ARGON2ID),
        ));
        $userRepo->save(new User(
            id: 'usr_limited',
            username: 'limited',
            email: 'limited@example.com',
            active: true,
            roleIds: ['role_limited'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: password_hash('limited-password', PASSWORD_ARGON2ID),
        ));
        $userRepo->save(new User(
            id: 'usr_partial',
            username: 'partial',
            email: 'partial@example.com',
            active: true,
            roleIds: ['role_partial'],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: password_hash('partial-password', PASSWORD_ARGON2ID),
        ));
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
