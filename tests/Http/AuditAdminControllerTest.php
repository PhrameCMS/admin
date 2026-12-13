<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Http\AuditAdminController;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Model\AgentToken;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\ActorLabelResolver;
use PhrameCms\User\Security\AuthenticatedActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AuditAdminControllerTest extends TestCase
{
    public function testIndexPreloadsTypedUserAndAgentLabelsWithoutRepositoryLookupsAndPreservesCrossTypeIsolation(): void
    {
        $now = new DateTimeImmutable('2026-12-13T10:00:00Z', new DateTimeZone('UTC'));
        /** @var array<string, int> $userCalls */
        $userCalls = [];
        /** @var array<string, int> $tokenCalls */
        $tokenCalls = [];

        $resolver = new ActorLabelResolver(
            $this->createSpyUserRepository([
                new User('usr_alice', 'repo.alice', 'alice@example.test', true, [], $now, $now),
                new User('shared_id', 'repo.shared.human', 'shared@example.test', true, [], $now, $now),
            ], $userCalls),
            $this->createSpyAgentTokenRepository([
                new AgentToken('tok_bot', 'repo.bot', 'phm_agent_11', ['user.read'], null, null, null, null, $now),
                new AgentToken('shared_id', 'repo.shared.agent', 'phm_agent_22', ['user.read'], null, null, null, null, $now),
            ], $tokenCalls),
        );

        $registry = new OperationRegistry([
            self::stubOperation('user.list', false, [
                'users' => [
                    ['id' => 'usr_alice', 'username' => 'alice.from.list'],
                    ['id' => 'shared_id', 'username' => 'human.from.list'],
                ],
            ]),
            self::stubOperation('agent_token.list', false, [
                'tokens' => [
                    ['id' => 'tok_bot', 'name' => 'bot.from.list'],
                    ['id' => 'shared_id', 'name' => 'agent.from.list'],
                ],
            ]),
            self::stubOperation('audit.list', false, [
                'records' => [
                    [
                        'id' => 'aud_1',
                        'occurred_at' => '2026-12-13T10:00:01Z',
                        'actor_id' => 'usr_alice',
                        'actor_type' => ActorType::Human->value,
                        'on_behalf_of' => null,
                        'operation' => 'entity.update',
                        'success' => true,
                        'correlation_id' => 'corr-1',
                    ],
                    [
                        'id' => 'aud_2',
                        'occurred_at' => '2026-12-13T10:00:02Z',
                        'actor_id' => 'tok_bot',
                        'actor_type' => ActorType::Agent->value,
                        'on_behalf_of' => 'usr_alice',
                        'operation' => 'entity.create',
                        'success' => true,
                        'correlation_id' => 'corr-2',
                    ],
                    [
                        'id' => 'aud_3',
                        'occurred_at' => '2026-12-13T10:00:03Z',
                        'actor_id' => 'shared_id',
                        'actor_type' => ActorType::Human->value,
                        'on_behalf_of' => null,
                        'operation' => 'entity.update',
                        'success' => true,
                        'correlation_id' => 'corr-3',
                    ],
                    [
                        'id' => 'aud_4',
                        'occurred_at' => '2026-12-13T10:00:04Z',
                        'actor_id' => 'shared_id',
                        'actor_type' => ActorType::Agent->value,
                        'on_behalf_of' => 'shared_id',
                        'operation' => 'entity.update',
                        'success' => true,
                        'correlation_id' => 'corr-4',
                    ],
                ],
                'total' => 4,
            ]),
            self::stubOperation('entity.update', true, []),
            self::stubOperation('entity.create', true, []),
        ]);

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        /** @var array<string, mixed> $capturedContext */
        $capturedContext = [];
        $responder = $this->createSpyResponder($capturedContext);
        $controller = new AuditAdminController($bus, $responder, $resolver, $registry);

        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('GET', '/admin/audit')
            ->withAttribute(
                BearerAuthMiddleware::ACTOR_ATTRIBUTE,
                new AuthenticatedActor(id: 'usr_alice', type: ActorType::Human),
            );

        $response = $controller->index($request);
        self::assertSame(200, $response->getStatusCode());

        $records = $capturedContext['records'] ?? null;
        self::assertIsArray($records);
        self::assertCount(4, $records);

        self::assertIsArray($records[0]);
        self::assertSame('alice.from.list', $records[0]['actor_display_name']);

        self::assertIsArray($records[1]);
        self::assertSame('bot.from.list', $records[1]['actor_display_name']);
        self::assertSame('alice.from.list', $records[1]['on_behalf_of_label']);

        // Colliding human and agent IDs stay completely isolated after split typed preloads
        self::assertIsArray($records[2]);
        self::assertSame('human.from.list', $records[2]['actor_display_name']);

        self::assertIsArray($records[3]);
        self::assertSame('agent.from.list', $records[3]['actor_display_name']);
        self::assertSame('human.from.list', $records[3]['on_behalf_of_label']);

        // Zero fallback lookups against either repository
        self::assertSame([], $userCalls);
        self::assertSame([], $tokenCalls);
    }

    public function testIndexFallsBackToRepositoriesWhenDirectoriesAreEmpty(): void
    {
        $now = new DateTimeImmutable('2026-12-13T10:00:00Z', new DateTimeZone('UTC'));
        /** @var array<string, int> $userCalls */
        $userCalls = [];
        /** @var array<string, int> $tokenCalls */
        $tokenCalls = [];

        $resolver = new ActorLabelResolver(
            $this->createSpyUserRepository([
                new User('usr_fallback', 'repo.fallback.user', 'fallback@example.test', true, [], $now, $now),
            ], $userCalls),
            $this->createSpyAgentTokenRepository([
                new AgentToken('tok_fallback', 'repo.fallback.bot', 'phm_agent_fb', ['user.read'], null, null, null, null, $now),
            ], $tokenCalls),
        );

        $registry = new OperationRegistry([
            self::stubOperation('user.list', false, ['users' => []]),
            self::stubOperation('agent_token.list', false, ['tokens' => []]),
            self::stubOperation('audit.list', false, [
                'records' => [
                    [
                        'id' => 'aud_fb_1',
                        'occurred_at' => '2026-12-13T10:00:01Z',
                        'actor_id' => 'usr_fallback',
                        'actor_type' => ActorType::Human->value,
                        'on_behalf_of' => null,
                        'operation' => 'entity.update',
                        'success' => true,
                        'correlation_id' => 'corr-fb-1',
                    ],
                    [
                        'id' => 'aud_fb_2',
                        'occurred_at' => '2026-12-13T10:00:02Z',
                        'actor_id' => 'tok_fallback',
                        'actor_type' => ActorType::Agent->value,
                        'on_behalf_of' => null,
                        'operation' => 'entity.update',
                        'success' => true,
                        'correlation_id' => 'corr-fb-2',
                    ],
                ],
                'total' => 2,
            ]),
            self::stubOperation('entity.update', true, []),
        ]);

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        /** @var array<string, mixed> $capturedContext */
        $capturedContext = [];
        $responder = $this->createSpyResponder($capturedContext);
        $controller = new AuditAdminController($bus, $responder, $resolver, $registry);

        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('GET', '/admin/audit')
            ->withAttribute(
                BearerAuthMiddleware::ACTOR_ATTRIBUTE,
                new AuthenticatedActor(id: 'usr_fallback', type: ActorType::Human),
            );

        $response = $controller->index($request);
        self::assertSame(200, $response->getStatusCode());

        $records = $capturedContext['records'] ?? null;
        self::assertIsArray($records);
        self::assertCount(2, $records);

        self::assertIsArray($records[0]);
        self::assertSame('repo.fallback.user', $records[0]['actor_display_name']);
        self::assertIsArray($records[1]);
        self::assertSame('repo.fallback.bot', $records[1]['actor_display_name']);

        self::assertSame(['usr_fallback' => 1], $userCalls);
        self::assertSame(['tok_fallback' => 1], $tokenCalls);
    }

    /**
     * @param array<string, mixed> $responseData
     */
    private static function stubOperation(string $name, bool $mutatesState, array $responseData): OperationInterface
    {
        return new class ($name, $mutatesState, $responseData) implements OperationInterface {
            /**
             * @param array<string, mixed> $responseData
             */
            public function __construct(
                private readonly string $name,
                private readonly bool $mutatesState,
                private readonly array $responseData,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: $this->name,
                    description: 'Test stub operation',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    mutatesState: $this->mutatesState,
                );
            }

            /**
             * @param array<string, mixed> $input
             */
            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: $this->responseData);
            }
        };
    }

    /**
     * @param array<string, mixed> $capturedContext
     */
    private function createSpyResponder(array &$capturedContext): AdminResponderInterface
    {
        $psr17 = new Psr17Factory();

        return new class ($psr17, $capturedContext) implements AdminResponderInterface {
            /** @var array<string, mixed> */
            private array $capturedContext;

            /**
             * @param array<string, mixed> $capturedContext
             */
            public function __construct(
                private readonly Psr17Factory $psr17,
                array &$capturedContext,
            ) {
                $this->capturedContext = &$capturedContext;
            }

            public function html(string $template, array $context = [], int $status = 200): ResponseInterface
            {
                $this->capturedContext = $context;

                return $this->psr17->createResponse($status);
            }

            public function renderPage(
                ServerRequestInterface $request,
                string $template,
                string $pageTitle,
                array $context = [],
                int $status = 200,
                array $breadcrumbs = [],
                array $pageActions = [],
            ): ResponseInterface {
                $this->capturedContext = $context;

                return $this->psr17->createResponse($status);
            }

            public function error(
                ServerRequestInterface $request,
                int $status,
                string $title,
                string $message,
            ): ResponseInterface {
                return $this->psr17->createResponse($status);
            }

            public function forbidden(
                ServerRequestInterface $request,
                string $message = 'You do not have permission to perform this action.',
                string $title = 'Permission Denied',
            ): ResponseInterface {
                return $this->psr17->createResponse(403);
            }

            public function redirect(string $location, int $status = 302): ResponseInterface
            {
                return $this->psr17->createResponse($status)->withHeader('Location', $location);
            }
        };
    }

    /**
     * @param list<User> $users
     * @param array<string, int> $calls
     */
    private function createSpyUserRepository(array $users, array &$calls): UserRepositoryInterface
    {
        return new class ($users, $calls) implements UserRepositoryInterface {
            /** @var array<string, User> */
            private array $byId = [];

            /** @var array<string, int> */
            private array $calls;

            /**
             * @param list<User> $users
             * @param array<string, int> $calls
             */
            public function __construct(array $users, array &$calls)
            {
                $this->calls = &$calls;
                foreach ($users as $user) {
                    $this->byId[$user->id] = $user;
                }
            }

            public function findById(string $id): ?User
            {
                $this->calls[$id] = ($this->calls[$id] ?? 0) + 1;

                return $this->byId[$id] ?? null;
            }

            public function findByUsername(string $username): ?User
            {
                return null;
            }

            public function findByEmail(string $email): ?User
            {
                return null;
            }

            public function save(User $user): void {}

            public function list(int $limit = 50, int $offset = 0): array
            {
                return array_slice(array_values($this->byId), $offset, $limit);
            }

            public function assignRole(string $userId, string $roleId): void {}

            public function revokeRole(string $userId, string $roleId): void {}
        };
    }

    /**
     * @param list<AgentToken> $tokens
     * @param array<string, int> $calls
     */
    private function createSpyAgentTokenRepository(array $tokens, array &$calls): AgentTokenRepositoryInterface
    {
        return new class ($tokens, $calls) implements AgentTokenRepositoryInterface {
            /** @var array<string, AgentToken> */
            private array $byId = [];

            /** @var array<string, int> */
            private array $calls;

            /**
             * @param list<AgentToken> $tokens
             * @param array<string, int> $calls
             */
            public function __construct(array $tokens, array &$calls)
            {
                $this->calls = &$calls;
                foreach ($tokens as $token) {
                    $this->byId[$token->id] = $token;
                }
            }

            public function findByTokenHash(string $tokenHash): ?AgentToken
            {
                return null;
            }

            public function findById(string $id): ?AgentToken
            {
                $this->calls[$id] = ($this->calls[$id] ?? 0) + 1;

                return $this->byId[$id] ?? null;
            }

            public function save(AgentToken $token): void {}

            public function revoke(string $id, DateTimeImmutable $revokedAt): void {}

            public function touchLastUsed(string $id, DateTimeImmutable $lastUsedAt): void {}

            public function list(int $limit = 50, int $offset = 0): array
            {
                return array_slice(array_values($this->byId), $offset, $limit);
            }
        };
    }
}
