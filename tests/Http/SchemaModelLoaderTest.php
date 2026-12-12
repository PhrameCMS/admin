<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\SchemaModelLoader;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use Throwable;

final class SchemaModelLoaderTest extends TestCase
{
    public function testResolveStorageFieldTypeReturnsEmptyStringWhenConfigGetIsMissingOrFails(): void
    {
        $context = self::createContext();

        // 1. OperationNotFoundException (config.get not registered)
        $emptyBus = new OperationBus(
            registry: new OperationRegistry(),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        self::assertSame('', (new SchemaModelLoader($emptyBus))->resolveStorageFieldType($context, 'content', 'title'));

        // 2. AuthorizationException, ValidationException, ConfigException
        $exceptions = [
            AuthorizationException::denied('human-1', 'config.get', ['config.read']),
            ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError('/name', 'Invalid config name.', 'pattern'),
            ])),
            new ConfigException('Corrupt config storage entry.'),
        ];

        foreach ($exceptions as $exception) {
            $loader = new SchemaModelLoader(self::busWithConfigGet(static function () use ($exception): never {
                throw $exception;
            }));

            self::assertSame(
                '',
                $loader->resolveStorageFieldType($context, 'content', 'title'),
                sprintf('Expected empty string when config.get throws %s.', $exception::class),
            );
        }
    }

    public function testResolveStorageFieldTypeReturnsResolvedTypeAndSkipsBlankInputs(): void
    {
        $context = self::createContext();
        $calls = 0;

        $loader = new SchemaModelLoader(self::busWithConfigGet(static function (array $input) use (&$calls): OperationResult {
            $calls++;

            return new OperationResult([
                'exists' => true,
                'name' => $input['name'] ?? '',
                'data' => ['type' => 'integer'],
            ]);
        }));

        self::assertSame('', $loader->resolveStorageFieldType($context, '', 'priority'));
        self::assertSame('', $loader->resolveStorageFieldType($context, 'content', ''));
        self::assertSame(0, $calls);
        self::assertSame('integer', $loader->resolveStorageFieldType($context, 'content', 'priority'));
        self::assertSame(1, $calls);
    }

    /**
     * @param callable(array<string, mixed>): OperationResult $handler
     */
    private static function busWithConfigGet(callable $handler): OperationBus
    {
        $registry = new OperationRegistry();
        $registry->register(new class ($handler) implements OperationInterface {
            /**
             * @param callable(array<string, mixed>): OperationResult $handler
             */
            public function __construct(private readonly mixed $handler) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'config.get',
                    description: 'Test stub for config.get.',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                );
            }

            /**
             * @throws Throwable
             */
            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return ($this->handler)($input);
            }
        });

        return new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
    }

    private static function createContext(): ExecutionContext
    {
        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'human-1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return [];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): string
            {
                return 'sess-1';
            }
        };

        return new ExecutionContext(
            actor: $actor,
            correlationId: 'corr-schema-model-loader-test',
        );
    }
}
