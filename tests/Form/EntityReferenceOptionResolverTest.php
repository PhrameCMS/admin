<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Form;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Form\EntityReferenceOptionResolver;
use PhrameCms\Admin\Form\EntityReferenceOptions;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\User\Security\AuthenticatedActor;

final class EntityReferenceOptionResolverTest extends TestCase
{
    public function testValidatesMaxInlineOptionsBounds(): void
    {
        $bus = $this->createBus([]);

        // Exact boundary values 1 and 500 succeed
        $minResolver = new EntityReferenceOptionResolver($bus, 1);
        $maxResolver = new EntityReferenceOptionResolver($bus, EntityReferenceOptionResolver::MAX_ALLOWED_INLINE_OPTIONS);
        self::assertSame([], $minResolver->resolveForDescriptors([], $this->context()));
        self::assertSame([], $maxResolver->resolveForDescriptors([], $this->context()));

        try {
            new EntityReferenceOptionResolver($bus, 0);
            self::fail('Expected AdminException for maxInlineOptions < 1.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('between 1 and 500', $exception->getMessage());
        }

        try {
            new EntityReferenceOptionResolver($bus, 501);
            self::fail('Expected AdminException for maxInlineOptions > 500.');
        } catch (AdminException $exception) {
            self::assertStringContainsString('between 1 and 500', $exception->getMessage());
        }
    }

    public function testResolvesSelectOptionsSortsFormatsDeduplicatesAndCachesPerTargetSet(): void
    {
        $listCalls = [];
        $listOp = $this->createStubOperation('entity.list', function (array $input) use (&$listCalls): OperationResult {
            $listCalls[] = $input;

            return new OperationResult(data: [
                'items' => [
                    ['id' => 'ent_2', 'displayLabel' => 'Dog Care', 'fields' => ['title' => 'Dog Care']],
                    ['id' => 'ent_1', 'displayLabel' => 'dog breeds', 'fields' => ['title' => 'dog breeds']],
                    ['id' => 'ent_3', 'displayLabel' => 'ent_3', 'fields' => []],
                    ['id' => 'ent_4', 'displayLabel' => '   ', 'fields' => ['name' => 'Fallback Name']],
                    ['id' => 'ent_5', 'fields' => ['slug' => 'slug-fallback']],
                    ['id' => 'ent_6', 'fields' => []],
                    // Duplicate ID and malformed items must be skipped safely
                    ['id' => 'ent_2', 'displayLabel' => 'Duplicate Ignored', 'fields' => []],
                    ['id' => '   ', 'displayLabel' => 'Blank ID Ignored', 'fields' => []],
                    'not-an-array',
                ],
                'total' => 6,
                'limit' => $input['limit'],
                'offset' => 0,
            ]);
        });

        $resolver = new EntityReferenceOptionResolver($this->createBus([$listOp]), maxInlineOptions: 10);

        $descriptors = [
            new FormFieldDescriptor('title', 'Title', 'string', 'text'),
            new FormFieldDescriptor('no_target', 'No Target', 'entity_reference', 'text'),
            new FormFieldDescriptor('primary_cat', 'Primary', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['category']),
            new FormFieldDescriptor('secondary_cats', 'Secondary', 'entity_reference', 'text', multiple: true, cardinality: -1, targetEntityType: 'taxonomy', targetBundles: ['category']),
        ];

        $resolved = $resolver->resolveForDescriptors($descriptors, $this->context());

        self::assertArrayNotHasKey('title', $resolved);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $resolved['no_target']->mode);
        self::assertSame([], $resolved['no_target']->options);
        self::assertNull($resolved['no_target']->helpText);

        // Both fields share the same target set -> only ONE entity.list call executed
        self::assertCount(1, $listCalls);
        self::assertSame('taxonomy', $listCalls[0]['entity_type']);
        self::assertSame('category', $listCalls[0]['bundle']);
        self::assertSame(10, $listCalls[0]['limit']);
        self::assertSame(0, $listCalls[0]['offset']);
        self::assertSame([['field' => 'updated_at', 'direction' => 'desc']], $listCalls[0]['sort']);

        $primary = $resolved['primary_cat'];
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $primary->mode);
        self::assertNull($primary->helpText);
        self::assertSame([
            ['value' => 'ent_1', 'label' => 'dog breeds'],
            ['value' => 'ent_2', 'label' => 'Dog Care'],
            ['value' => 'ent_3', 'label' => 'ent_3'],
            ['value' => 'ent_6', 'label' => 'ent_6'],
            ['value' => 'ent_4', 'label' => 'Fallback Name'],
            ['value' => 'ent_5', 'label' => 'slug-fallback'],
        ], $primary->options);
        self::assertSame($primary, $resolved['secondary_cats']);
    }

    public function testDisambiguatesDuplicateEntityReferenceLabelsWithEntityIds(): void
    {
        $listOp = $this->createStubOperation('entity.list', static fn(array $input): OperationResult => new OperationResult(data: [
            'items' => [
                ['id' => 'ent_a', 'displayLabel' => 'Dog Breeds', 'fields' => []],
                ['id' => 'ent_b', 'displayLabel' => 'dog breeds', 'fields' => []],
                ['id' => 'ent_c', 'displayLabel' => 'Unique Category', 'fields' => []],
            ],
            'total' => 3,
            'limit' => $input['limit'],
            'offset' => 0,
        ]));

        $resolver = new EntityReferenceOptionResolver($this->createBus([$listOp]), maxInlineOptions: 10);
        $descriptor = new FormFieldDescriptor('category', 'Category', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['category']);
        $resolved = $resolver->resolveForDescriptors([$descriptor], $this->context())['category'];

        self::assertSame(EntityReferenceOptions::MODE_SELECT, $resolved->mode);
        self::assertSame([
            ['value' => 'ent_a', 'label' => 'Dog Breeds (ent_a)'],
            ['value' => 'ent_b', 'label' => 'dog breeds (ent_b)'],
            ['value' => 'ent_c', 'label' => 'Unique Category'],
        ], $resolved->options);
    }

    public function testDiscoversBundlesViaEntitySchemaWhenTargetBundlesOmittedAndHandlesErrors(): void
    {
        $state = new class {
            public string $schemaMode = 'ok';
        };
        $listCalls = [];

        $schemaOp = $this->createStubOperation('entity.schema', function (array $input) use ($state): OperationResult {
            $entityType = is_string($input['entity_type'] ?? null) ? $input['entity_type'] : '';

            return match ($state->schemaMode) {
                'auth' => throw new AuthorizationException('schema.read denied.'),
                'not_found' => throw EntityNotFoundException::forId($entityType, 'entity_type'),
                'empty' => new OperationResult(data: ['schemas' => ['taxonomy' => []]]),
                default => new OperationResult(data: [
                    'schemas' => [
                        'taxonomy' => [
                            'tag' => ['type' => 'object'],
                            'category' => ['type' => 'object'],
                        ],
                    ],
                ]),
            };
        });

        $listOp = $this->createStubOperation('entity.list', function (array $input) use (&$listCalls): OperationResult {
            $bundle = is_string($input['bundle'] ?? null) ? $input['bundle'] : '';
            $listCalls[] = $bundle;

            return new OperationResult(data: [
                'items' => [
                    ['id' => 'ent_' . $bundle, 'displayLabel' => ucfirst($bundle) . ' One', 'fields' => []],
                ],
                'total' => 1,
            ]);
        });

        $resolver = new EntityReferenceOptionResolver($this->createBus([$schemaOp, $listOp]), maxInlineOptions: 10);
        $descriptor = new FormFieldDescriptor('term', 'Term', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: []);

        // 1. Discovers bundles sorted alphabetically (category, tag) and aggregates options
        $ok = $resolver->resolveForDescriptors([$descriptor], $this->context())['term'];
        self::assertSame(['category', 'tag'], $listCalls);
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $ok->mode);
        self::assertSame([
            ['value' => 'ent_category', 'label' => 'Category One'],
            ['value' => 'ent_tag', 'label' => 'Tag One'],
        ], $ok->options);

        // 2. Empty bundle list -> text fallback with target help text
        $state->schemaMode = 'empty';
        $empty = $resolver->resolveForDescriptors([$descriptor], $this->context())['term'];
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $empty->mode);
        self::assertSame('Target: taxonomy.', $empty->helpText);

        // 3. AuthorizationException on entity.schema -> text fallback with RBAC help text
        $state->schemaMode = 'auth';
        $auth = $resolver->resolveForDescriptors([$descriptor], $this->context())['term'];
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $auth->mode);
        self::assertSame('Enter target taxonomy entity ID manually (read permission required for dropdown options).', $auth->helpText);

        // 4. EntityNotFoundException on entity.schema -> text fallback with target help text
        $state->schemaMode = 'not_found';
        $notFound = $resolver->resolveForDescriptors([$descriptor], $this->context())['term'];
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $notFound->mode);
        self::assertSame('Target: taxonomy.', $notFound->helpText);
    }

    public function testHandlesExactCapMultiBundleOverflowAndEarlyBreakCorrectly(): void
    {
        $bundleData = [
            'a' => [
                'total' => 2,
                'items' => [
                    ['id' => 'ent_a1', 'displayLabel' => 'A1', 'fields' => []],
                    ['id' => 'ent_a2', 'displayLabel' => 'A2', 'fields' => []],
                ],
            ],
            'b' => [
                'total' => 0,
                'items' => [],
            ],
            'c' => [
                'total' => 1,
                'items' => [
                    ['id' => 'ent_c1', 'displayLabel' => 'C1', 'fields' => []],
                ],
            ],
        ];

        $queries = [];
        $listOp = $this->createStubOperation('entity.list', function (array $input) use (&$bundleData, &$queries): OperationResult {
            $bundle = is_string($input['bundle'] ?? null) ? $input['bundle'] : '';
            $limit = is_int($input['limit'] ?? null) ? $input['limit'] : 1;
            $queries[] = [$bundle, $limit];

            $data = $bundleData[$bundle];

            return new OperationResult(data: [
                'items' => array_slice($data['items'], 0, $limit),
                'total' => $data['total'],
            ]);
        });

        $resolver = new EntityReferenceOptionResolver($this->createBus([$listOp]), maxInlineOptions: 2);

        // 1. Exact cap across bundles a (2) + b (0) = 2 <= 2 -> select mode (queries b with limit=1 to verify total & RBAC)
        $exactDesc = new FormFieldDescriptor('ref', 'Ref', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['a', 'b']);
        $exact = $resolver->resolveForDescriptors([$exactDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $exact->mode);
        self::assertCount(2, $exact->options);
        self::assertSame([['a', 2], ['b', 1]], $queries);

        // 2. Cap exceeded on the last bundle (all bundles inspected): a (2) + c (1) = 3 > 2 -> exact count (no +)
        $queries = [];
        $lastBundleOverflowDesc = new FormFieldDescriptor('ref', 'Ref', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['a', 'c']);
        $lastBundleOverflow = $resolver->resolveForDescriptors([$lastBundleOverflowDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $lastBundleOverflow->mode);
        self::assertCount(2, $lastBundleOverflow->options);
        self::assertSame(
            'Showing 2 of 3 taxonomy (a, c) targets. Enter an entity ID directly or select a suggestion.',
            $lastBundleOverflow->helpText,
        );
        self::assertSame([['a', 2], ['c', 1]], $queries);

        // 3. Cap exceeded on second bundle with remaining bundle b skipped: a (2) + c (1) = 3+ > 2 -> lower-bound '+'
        $queries = [];
        $overflowDesc = new FormFieldDescriptor('ref', 'Ref', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['a', 'c', 'b']);
        $overflow = $resolver->resolveForDescriptors([$overflowDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $overflow->mode);
        self::assertCount(2, $overflow->options);
        self::assertSame(
            'Showing 2 of 3+ taxonomy (a, c, b) targets. Enter an entity ID directly or select a suggestion.',
            $overflow->helpText,
        );
        // Stops after c because exceedsCap && remaining === 0 (never queries b)
        self::assertSame([['a', 2], ['c', 1]], $queries);

        // 4. First bundle already exceeds cap (total 5, limit 2) with remaining bundles skipped -> lower-bound '+'
        $queries = [];
        $bundleData['a']['total'] = 5;
        $firstOverflow = $resolver->resolveForDescriptors([$overflowDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $firstOverflow->mode);
        self::assertCount(2, $firstOverflow->options);
        self::assertSame(
            'Showing 2 of 5+ taxonomy (a, c, b) targets. Enter an entity ID directly or select a suggestion.',
            $firstOverflow->helpText,
        );
        self::assertSame([['a', 2]], $queries);

        // 5. Single target bundle exceeds cap (total 5, limit 2) -> all bundles inspected -> exact count (no +)
        $queries = [];
        $singleOverflowDesc = new FormFieldDescriptor('ref', 'Ref', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['a']);
        $singleOverflow = $resolver->resolveForDescriptors([$singleOverflowDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $singleOverflow->mode);
        self::assertCount(2, $singleOverflow->options);
        self::assertSame(
            'Showing 2 of 5 taxonomy (a) targets. Enter an entity ID directly or select a suggestion.',
            $singleOverflow->helpText,
        );
        self::assertSame([['a', 2]], $queries);

        // 6. Earlier bundle exceeds total cap (total 5) but returns fewer items than cap -> continues to last bundle -> exact count (no +)
        $queries = [];
        $bundleData['a']['items'] = [
            ['id' => 'ent_a1', 'displayLabel' => 'A1', 'fields' => []],
        ];
        $partialFillOverflow = $resolver->resolveForDescriptors([$lastBundleOverflowDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $partialFillOverflow->mode);
        self::assertCount(2, $partialFillOverflow->options);
        self::assertSame(
            'Showing 2 of 6 taxonomy (a, c) targets. Enter an entity ID directly or select a suggestion.',
            $partialFillOverflow->helpText,
        );
        self::assertSame([['a', 2], ['c', 1]], $queries);
    }

    public function testDiscoveredMultiBundleOverflowIndicatesLowerBoundOnlyWhenBundlesSkipped(): void
    {
        $schemaOp = $this->createStubOperation('entity.schema', static fn(): OperationResult => new OperationResult(data: [
            'schemas' => [
                'taxonomy' => [
                    'category' => ['type' => 'object'],
                    'tag' => ['type' => 'object'],
                ],
            ],
        ]));

        $queries = [];
        $listOp = $this->createStubOperation('entity.list', static function (array $input) use (&$queries): OperationResult {
            $bundle = is_string($input['bundle'] ?? null) ? $input['bundle'] : '';
            $queries[] = $bundle;

            if ($bundle === 'category') {
                return new OperationResult(data: [
                    'items' => [
                        ['id' => 'ent_cat_1', 'displayLabel' => 'Cat 1', 'fields' => []],
                        ['id' => 'ent_cat_2', 'displayLabel' => 'Cat 2', 'fields' => []],
                    ],
                    'total' => 5,
                ]);
            }

            return new OperationResult(data: [
                'items' => [
                    ['id' => 'ent_tag_1', 'displayLabel' => 'Tag 1', 'fields' => []],
                ],
                'total' => 3,
            ]);
        });

        $resolver = new EntityReferenceOptionResolver($this->createBus([$schemaOp, $listOp]), maxInlineOptions: 2);
        $descriptor = new FormFieldDescriptor('term', 'Term', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: []);

        $result = $resolver->resolveForDescriptors([$descriptor], $this->context())['term'];
        self::assertSame(EntityReferenceOptions::MODE_DATALIST, $result->mode);
        self::assertCount(2, $result->options);
        self::assertSame(['category'], $queries);
        self::assertSame(
            'Showing 2 of 5+ taxonomy targets. Enter an entity ID directly or select a suggestion.',
            $result->helpText,
        );
    }

    public function testRbacAndEntityErrorsOnTargetBundleFallBackCleanlyToTextInput(): void
    {
        $listOp = $this->createStubOperation('entity.list', function (array $input): OperationResult {
            $bundle = is_string($input['bundle'] ?? null) ? $input['bundle'] : '';
            if ($bundle === 'secret') {
                throw new AuthorizationException('Missing entity.taxonomy.secret.read.');
            }
            if ($bundle === 'broken') {
                throw new EntityException('Corrupted bundle.');
            }

            return new OperationResult(data: [
                'items' => [
                    ['id' => 'ent_pub_1', 'displayLabel' => 'Public', 'fields' => []],
                ],
                'total' => 1,
            ]);
        });

        $resolver = new EntityReferenceOptionResolver($this->createBus([$listOp]), maxInlineOptions: 10);

        // Partial RBAC failure across multi-bundle target must fall back completely to text (no partial select)
        $partialRbacDesc = new FormFieldDescriptor('ref', 'Ref', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['public', 'secret']);
        $rbacResult = $resolver->resolveForDescriptors([$partialRbacDesc], $this->context())['ref'];
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $rbacResult->mode);
        self::assertSame([], $rbacResult->options);
        self::assertSame(
            'Enter target taxonomy (public, secret) entity ID manually (read permission required for dropdown options).',
            $rbacResult->helpText,
        );

        // EntityException falls back to text with target help text
        $brokenDesc = new FormFieldDescriptor('broken_ref', 'Broken', 'entity_reference', 'text', targetEntityType: 'taxonomy', targetBundles: ['broken']);
        $brokenResult = $resolver->resolveForDescriptors([$brokenDesc], $this->context())['broken_ref'];
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $brokenResult->mode);
        self::assertSame([], $brokenResult->options);
        self::assertSame('Target: taxonomy (broken).', $brokenResult->helpText);
    }

    /**
     * @param list<OperationInterface> $operations
     */
    private function createBus(array $operations): OperationBus
    {
        $registry = new OperationRegistry();
        foreach ($operations as $operation) {
            $registry->register($operation);
        }

        $policy = new class implements PolicyEnforcerInterface {
            /**
             * @param list<string> $requiredPermissions
             * @param array<string, mixed> $context
             */
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {}

            /**
             * @param list<string> $requiredPermissions
             * @param array<string, mixed> $context
             */
            public function isAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): bool {
                return true;
            }
        };

        return new OperationBus(
            registry: $registry,
            schemaValidator: new JsonSchemaValidator(),
            policyEnforcer: $policy,
            auditLogger: new NullAuditLogger(),
        );
    }

    /**
     * @param callable(array<string, mixed>): OperationResult $handler
     */
    private function createStubOperation(string $name, callable $handler): OperationInterface
    {
        return new class ($name, $handler) implements OperationInterface {
            /** @var callable(array<string, mixed>): OperationResult */
            private $handler;

            /**
             * @param callable(array<string, mixed>): OperationResult $handler
             */
            public function __construct(
                private readonly string $name,
                callable $handler,
            ) {
                $this->handler = $handler;
            }

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: $this->name,
                    description: 'Test stub operation.',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: [],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return ($this->handler)($input);
            }
        };
    }

    private function context(): ExecutionContext
    {
        return new ExecutionContext(
            actor: new AuthenticatedActor(
                id: 'user_editor',
                type: ActorType::Human,
                roleIds: ['role_editor'],
            ),
            correlationId: 'test-ref-resolver',
        );
    }
}
