<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\AuditListQueryHelper;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;

final class AuditListQueryHelperTest extends TestCase
{
    public function testInspectCapabilitiesReturnsAllFalseWhenRegistryOrOperationMissing(): void
    {
        $nullCaps = AuditListQueryHelper::inspectCapabilities(null);
        self::assertFalse($nullCaps->actorType);
        self::assertFalse($nullCaps->success);
        self::assertFalse($nullCaps->correlationId);
        self::assertFalse($nullCaps->excludeOperations);
        self::assertFalse($nullCaps->offset);

        $emptyRegistry = new OperationRegistry();
        $missingCaps = AuditListQueryHelper::inspectCapabilities($emptyRegistry);
        self::assertFalse($missingCaps->actorType);
        self::assertFalse($missingCaps->success);
        self::assertFalse($missingCaps->correlationId);
        self::assertFalse($missingCaps->excludeOperations);
        self::assertFalse($missingCaps->offset);
    }

    public function testInspectCapabilitiesDetectsLegacyPartialAndFullAuditListSchemas(): void
    {
        $legacyRegistry = new OperationRegistry([
            self::stubOperation('audit.list', false, [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer'],
                    'actor_id' => ['type' => ['string', 'null']],
                    'operation' => ['type' => ['string', 'null']],
                ],
            ]),
        ]);
        $legacyCaps = AuditListQueryHelper::inspectCapabilities($legacyRegistry);
        self::assertFalse($legacyCaps->actorType);
        self::assertFalse($legacyCaps->success);
        self::assertFalse($legacyCaps->correlationId);
        self::assertFalse($legacyCaps->excludeOperations);
        self::assertFalse($legacyCaps->offset);

        $malformedRegistry = new OperationRegistry([
            self::stubOperation('audit.list', false, [
                'type' => 'object',
                'properties' => 'not-an-array',
            ]),
        ]);
        $malformedCaps = AuditListQueryHelper::inspectCapabilities($malformedRegistry);
        self::assertFalse($malformedCaps->actorType);
        self::assertFalse($malformedCaps->excludeOperations);

        $partialRegistry = new OperationRegistry([
            self::stubOperation('audit.list', false, [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer'],
                    'actor_type' => ['type' => ['string', 'null']],
                    'offset' => ['type' => 'integer'],
                ],
            ]),
        ]);
        $partialCaps = AuditListQueryHelper::inspectCapabilities($partialRegistry);
        self::assertTrue($partialCaps->actorType);
        self::assertFalse($partialCaps->success);
        self::assertFalse($partialCaps->correlationId);
        self::assertFalse($partialCaps->excludeOperations);
        self::assertTrue($partialCaps->offset);

        $fullRegistry = new OperationRegistry([
            self::stubOperation('audit.list', false, [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer'],
                    'offset' => ['type' => 'integer'],
                    'actor_id' => ['type' => ['string', 'null']],
                    'actor_type' => ['type' => ['string', 'null']],
                    'operation' => ['type' => ['string', 'null']],
                    'success' => ['type' => ['boolean', 'null']],
                    'correlation_id' => ['type' => ['string', 'null']],
                    'exclude_operations' => ['type' => ['array', 'null']],
                ],
            ]),
        ]);
        $fullCaps = AuditListQueryHelper::inspectCapabilities($fullRegistry);
        self::assertTrue($fullCaps->actorType);
        self::assertTrue($fullCaps->success);
        self::assertTrue($fullCaps->correlationId);
        self::assertTrue($fullCaps->excludeOperations);
        self::assertTrue($fullCaps->offset);
    }

    public function testReadOnlyOperationsCombinesFallbackWithRegistryAndRespectsMutatingOverrides(): void
    {
        $expectedFallback = AuditListQueryHelper::FALLBACK_READ_OPERATIONS;
        sort($expectedFallback, SORT_STRING);
        self::assertSame($expectedFallback, AuditListQueryHelper::readOnlyOperations(null));

        $registry = new OperationRegistry([
            self::stubOperation('custom.inspect', false),
            self::stubOperation('custom.publish', true),
            self::stubOperation('config.get', true),
        ]);

        $readOps = AuditListQueryHelper::readOnlyOperations($registry);
        self::assertContains('custom.inspect', $readOps);
        self::assertContains('proposal.list', $readOps);
        self::assertContains('entity.schema', $readOps);
        self::assertNotContains('custom.publish', $readOps);
        self::assertNotContains('config.get', $readOps);

        $sorted = $readOps;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $readOps);
        self::assertSame(array_values(array_unique($readOps)), $readOps);
    }

    public function testIsMutatingOperationChecksRegistryThenFallback(): void
    {
        $registry = new OperationRegistry([
            self::stubOperation('custom.inspect', false),
            self::stubOperation('custom.publish', true),
            self::stubOperation('config.get', true),
        ]);

        self::assertFalse(AuditListQueryHelper::isMutatingOperation('custom.inspect', $registry));
        self::assertTrue(AuditListQueryHelper::isMutatingOperation('custom.publish', $registry));
        self::assertTrue(AuditListQueryHelper::isMutatingOperation('config.get', $registry));
        self::assertFalse(AuditListQueryHelper::isMutatingOperation('proposal.list', $registry));
        self::assertTrue(AuditListQueryHelper::isMutatingOperation('nonexistent.op', $registry));

        self::assertFalse(AuditListQueryHelper::isMutatingOperation('config.get', null));
        self::assertTrue(AuditListQueryHelper::isMutatingOperation('entity.update', null));
    }

    /**
     * @param array<string, mixed> $inputSchema
     */
    private static function stubOperation(string $name, bool $mutatesState, array $inputSchema = ['type' => 'object']): OperationInterface
    {
        return new class ($name, $mutatesState, $inputSchema) implements OperationInterface {
            /**
             * @param array<string, mixed> $inputSchema
             */
            public function __construct(
                private readonly string $name,
                private readonly bool $mutatesState,
                private readonly array $inputSchema,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: $this->name,
                    description: 'Stub ' . $this->name,
                    inputSchema: $this->inputSchema,
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: [],
                    mutatesState: $this->mutatesState,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: []);
            }
        };
    }
}
