<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Form\EntityReferenceOptionResolver;
use PhrameCms\Admin\Form\EntityReferenceOptions;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Http\ContentListFilterResolver;
use PhrameCms\Admin\Http\ContentListFilterState;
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
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\User\Security\AuthenticatedActor;

final class ContentListFilterResolverTest extends TestCase
{
    public function testResolvesPrimarySearchFieldFromLabelTemplatePreferredNamesAndFallbacks(): void
    {
        $resolver = new ContentListFilterResolver();
        $refResolver = $this->createReferenceResolver([]);
        $context = $this->actorContext();

        // 1. x-phrame-label-template skips built-in {id} and resolves first searchable field token {first_name}
        $personDescriptors = [
            new FormFieldDescriptor(name: 'last_name', label: 'Last Name', fieldType: 'string', inputType: 'text'),
            new FormFieldDescriptor(name: 'first_name', label: 'First Name', fieldType: 'string', inputType: 'text'),
        ];
        $personState = $resolver->resolve(
            bundleSchema: ['x-phrame-label-template' => '{id}: {first_name} {last_name}'],
            descriptors: $personDescriptors,
            query: ['q' => '  Ada  '],
            context: $context,
            referenceOptionResolver: $refResolver,
        );

        self::assertSame('first_name', $personState->searchFieldName);
        self::assertSame('First Name', $personState->searchFieldLabel);
        self::assertSame('Ada', $personState->searchQuery);
        self::assertSame(['first_name' => ['contains' => 'Ada']], $personState->entityListFilters);
        self::assertTrue($personState->hasFilterControls());
        self::assertTrue($personState->hasActiveFilters(null));

        // 2. Without template, prefers 'title' over earlier non-preferred string/enum fields
        $articleDescriptors = [
            new FormFieldDescriptor(name: 'size', label: 'Size', fieldType: 'string', inputType: 'text', enumOptions: ['small', 'large']),
            new FormFieldDescriptor(name: 'subtitle', label: 'Subtitle', fieldType: 'string', inputType: 'text'),
            new FormFieldDescriptor(name: 'title', label: 'Title', fieldType: 'string', inputType: 'text'),
        ];
        $articleState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $articleDescriptors,
            query: ['q' => 'Retriever'],
            context: $context,
            referenceOptionResolver: $refResolver,
        );
        self::assertSame('title', $articleState->searchFieldName);
        self::assertSame(['title' => ['contains' => 'Retriever']], $articleState->entityListFilters);

        // 3. Falls back to first scalar non-enum string field when no preferred name exists
        $customStringDescriptors = [
            new FormFieldDescriptor(name: 'status_code', label: 'Status', fieldType: 'string', inputType: 'text', enumOptions: ['open', 'closed']),
            new FormFieldDescriptor(name: 'tags', label: 'Tags', fieldType: 'string', inputType: 'text', multiple: true, cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY),
            new FormFieldDescriptor(name: 'headline', label: 'Headline', fieldType: 'string', inputType: 'text'),
        ];
        $customStringState = $resolver->resolve(
            bundleSchema: ['x-phrame-label-template' => '   '],
            descriptors: $customStringDescriptors,
            query: ['q' => 'News'],
            context: $context,
            referenceOptionResolver: $refResolver,
        );
        self::assertSame('headline', $customStringState->searchFieldName);
        self::assertSame(['headline' => ['contains' => 'News']], $customStringState->entityListFilters);

        // 4. Falls back to first scalar text field when no non-enum string field exists
        $textOnlyDescriptors = [
            new FormFieldDescriptor(name: 'count', label: 'Count', fieldType: 'integer', inputType: 'number'),
            new FormFieldDescriptor(name: 'notes', label: 'Notes', fieldType: 'text', inputType: 'textarea'),
        ];
        $textOnlyState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $textOnlyDescriptors,
            query: ['q' => 'important'],
            context: $context,
            referenceOptionResolver: $refResolver,
        );
        self::assertSame('notes', $textOnlyState->searchFieldName);
        self::assertSame(['notes' => ['contains' => 'important']], $textOnlyState->entityListFilters);

        // 5. No searchable string/text field -> searchFieldName is null and q is ignored
        $numericDescriptors = [
            new FormFieldDescriptor(name: 'score', label: 'Score', fieldType: 'integer', inputType: 'number'),
        ];
        $numericState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $numericDescriptors,
            query: ['q' => 'ignored'],
            context: $context,
            referenceOptionResolver: $refResolver,
        );
        self::assertNull($numericState->searchFieldName);
        self::assertNull($numericState->searchFieldLabel);
        self::assertSame('', $numericState->searchQuery);
        self::assertSame([], $numericState->entityListFilters);
        self::assertFalse($numericState->hasFilterControls());
        self::assertFalse($numericState->hasActiveFilters(null));
        self::assertTrue($numericState->hasActiveFilters(WorkflowState::Draft));
    }

    public function testResolvesEnumEntityReferenceAndBooleanFiltersAndIgnoresUnknownKeys(): void
    {
        $resolver = new ContentListFilterResolver();
        $refResolver = $this->createReferenceResolver([
            'taxonomy.category' => [
                'total' => 2,
                'items' => [
                    ['id' => 'cat_breeds', 'displayLabel' => 'Dog Breeds', 'fields' => ['name' => 'Dog Breeds']],
                    ['id' => 'cat_care', 'displayLabel' => 'Dog Care', 'fields' => ['name' => 'Dog Care']],
                ],
            ],
        ]);
        $context = $this->actorContext();

        $descriptors = [
            new FormFieldDescriptor(name: 'title', label: 'Title', fieldType: 'string', inputType: 'text'),
            new FormFieldDescriptor(name: 'breed_size', label: 'Breed Size', fieldType: 'string', inputType: 'text', enumOptions: ['small', 'medium', 'large']),
            new FormFieldDescriptor(
                name: 'category',
                label: 'Category',
                fieldType: 'entity_reference',
                inputType: 'text',
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
            new FormFieldDescriptor(name: 'featured', label: 'Featured', fieldType: 'boolean', inputType: 'checkbox'),
            new FormFieldDescriptor(
                name: 'related_categories',
                label: 'Related Categories',
                fieldType: 'entity_reference',
                inputType: 'text',
                multiple: true,
                cardinality: FieldStorageDefinition::UNLIMITED_CARDINALITY,
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
            new FormFieldDescriptor(name: 'body', label: 'Body', fieldType: 'text', inputType: 'textarea'),
        ];

        $state = $resolver->resolve(
            bundleSchema: [],
            descriptors: $descriptors,
            query: [
                'q' => 'Retriever',
                'filter' => [
                    'breed_size' => 'large',
                    'category' => 'cat_custom_unlisted',
                    'featured' => 'true',
                    'unknown_field' => 'hack',
                    'body' => 'not-filterable',
                    'related_categories' => 'cat_breeds',
                ],
            ],
            context: $context,
            referenceOptionResolver: $refResolver,
        );

        self::assertCount(3, $state->fieldFilters);
        self::assertSame('breed_size', $state->fieldFilters[0]['name']);
        self::assertSame('enum', $state->fieldFilters[0]['kind']);
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $state->fieldFilters[0]['mode']);
        self::assertSame('large', $state->fieldFilters[0]['value']);
        self::assertSame([
            ['value' => 'small', 'label' => 'Small'],
            ['value' => 'medium', 'label' => 'Medium'],
            ['value' => 'large', 'label' => 'Large'],
        ], $state->fieldFilters[0]['options']);

        self::assertSame('category', $state->fieldFilters[1]['name']);
        self::assertSame('entity_reference', $state->fieldFilters[1]['kind']);
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $state->fieldFilters[1]['mode']);
        self::assertSame('cat_custom_unlisted', $state->fieldFilters[1]['value']);
        // Active unlisted value is preserved as an option in select mode
        self::assertCount(3, $state->fieldFilters[1]['options']);
        self::assertSame(['value' => 'cat_custom_unlisted', 'label' => 'cat_custom_unlisted'], $state->fieldFilters[1]['options'][2]);

        self::assertSame('featured', $state->fieldFilters[2]['name']);
        self::assertSame('boolean', $state->fieldFilters[2]['kind']);
        self::assertSame('1', $state->fieldFilters[2]['value']);

        self::assertSame([
            'breed_size' => 'large',
            'category' => 'cat_custom_unlisted',
            'featured' => '1',
        ], $state->activeQueryFilters);

        self::assertSame([
            'title' => ['contains' => 'Retriever'],
            'breed_size' => 'large',
            'category' => 'cat_custom_unlisted',
            'featured' => true,
        ], $state->entityListFilters);

        // Verify boolean false and invalid enum/boolean values are handled cleanly
        $falseState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $descriptors,
            query: [
                'filter' => [
                    'breed_size' => 'invalid_option',
                    'featured' => '0',
                    'category' => ['nested_invalid'],
                ],
            ],
            context: $context,
            referenceOptionResolver: $refResolver,
        );
        self::assertSame(['featured' => '0'], $falseState->activeQueryFilters);
        self::assertSame(['featured' => false], $falseState->entityListFilters);

        // Non-array filter param is ignored cleanly
        $malformedState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $descriptors,
            query: ['filter' => 'not-an-array'],
            context: $context,
            referenceOptionResolver: $refResolver,
        );
        self::assertSame([], $malformedState->activeQueryFilters);
        self::assertSame([], $malformedState->entityListFilters);
    }

    public function testEntityReferenceFilterDegradesToTextOnRbacDenialAndBuildsUrlsCorrectly(): void
    {
        $resolver = new ContentListFilterResolver();
        $denyingPolicy = new class implements PolicyEnforcerInterface {
            /**
             * @param list<string> $requiredPermissions
             * @param array<string, mixed> $context
             */
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                throw new AuthorizationException('Access denied to taxonomy.category');
            }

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
                return false;
            }
        };
        $refResolver = $this->createReferenceResolver([], $denyingPolicy);

        $state = $resolver->resolve(
            bundleSchema: [],
            descriptors: [
                new FormFieldDescriptor(
                    name: 'category',
                    label: 'Category',
                    fieldType: 'entity_reference',
                    inputType: 'text',
                    targetEntityType: 'taxonomy',
                    targetBundles: ['category'],
                ),
            ],
            query: ['filter' => ['category' => 'cat_123']],
            context: $this->actorContext(),
            referenceOptionResolver: $refResolver,
        );

        self::assertCount(1, $state->fieldFilters);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $state->fieldFilters[0]['mode']);
        self::assertSame('cat_123', $state->fieldFilters[0]['value']);
        self::assertNotNull($state->fieldFilters[0]['help_text']);
        self::assertSame(['category' => 'cat_123'], $state->entityListFilters);

        $filterState = new ContentListFilterState(
            searchFieldName: 'title',
            searchFieldLabel: 'Title',
            searchQuery: 'Golden Retriever',
            fieldFilters: [],
            activeQueryFilters: ['category' => 'cat_123'],
            entityListFilters: [],
        );

        self::assertSame(
            '/admin/content/content/article?state=published&q=Golden%20Retriever&filter%5Bcategory%5D=cat_123&limit=20&offset=40',
            $filterState->buildListUrl('/admin/content/content/article', 'published', 20, 40),
        );
        self::assertSame(
            '/admin/content/content/article?q=Golden%20Retriever&filter%5Bcategory%5D=cat_123&limit=10&status=bulk_deleted&bulk_ok=2',
            $filterState->buildListUrl('/admin/content/content/article', null, 10, null, ['status' => 'bulk_deleted', 'bulk_ok' => 2]),
        );
        self::assertSame(
            '/admin/content/content/article?state=published&q=Golden%20Retriever&filter%5Bcategory%5D=cat_123&sort=title&dir=asc&limit=20&offset=40',
            $filterState->buildListUrl('/admin/content/content/article', 'published', 20, 40, [], 'title', 'asc'),
        );
        // Default sort (updated desc) is omitted to keep URLs clean
        self::assertSame(
            '/admin/content/content/article?state=published&q=Golden%20Retriever&filter%5Bcategory%5D=cat_123&limit=20',
            $filterState->buildListUrl('/admin/content/content/article', 'published', 20, null, [], 'updated', 'desc'),
        );
    }

    public function testResolveSkipsReferenceOptionResolutionWhenDisabledWhilePreservingNormalizedFilters(): void
    {
        $resolver = new ContentListFilterResolver();
        $entityListCalls = 0;
        $refResolver = $this->createReferenceResolver(
            pagesByKey: [
                'taxonomy.category' => [
                    'total' => 2,
                    'items' => [
                        ['id' => 'cat_breeds', 'displayLabel' => 'Dog Breeds', 'fields' => ['name' => 'Dog Breeds']],
                        ['id' => 'cat_care', 'displayLabel' => 'Dog Care', 'fields' => ['name' => 'Dog Care']],
                    ],
                ],
            ],
            onEntityList: static function () use (&$entityListCalls): void {
                $entityListCalls++;
            },
        );
        $context = $this->actorContext();

        $descriptors = [
            new FormFieldDescriptor(name: 'title', label: 'Title', fieldType: 'string', inputType: 'text'),
            new FormFieldDescriptor(name: 'breed_size', label: 'Breed Size', fieldType: 'string', inputType: 'text', enumOptions: ['small', 'medium', 'large']),
            new FormFieldDescriptor(
                name: 'category',
                label: 'Category',
                fieldType: 'entity_reference',
                inputType: 'text',
                targetEntityType: 'taxonomy',
                targetBundles: ['category'],
            ),
            new FormFieldDescriptor(name: 'featured', label: 'Featured', fieldType: 'boolean', inputType: 'checkbox'),
        ];

        $query = [
            'q' => '  Retriever  ',
            'filter' => [
                'breed_size' => 'large',
                'category' => 'cat_breeds',
                'featured' => 'true',
                'unknown_field' => 'ignored',
            ],
        ];

        $skippedState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $descriptors,
            query: $query,
            context: $context,
            referenceOptionResolver: $refResolver,
            resolveReferenceOptions: false,
        );

        self::assertSame(0, $entityListCalls);
        self::assertSame('title', $skippedState->searchFieldName);
        self::assertSame('Retriever', $skippedState->searchQuery);
        self::assertSame([
            'breed_size' => 'large',
            'category' => 'cat_breeds',
            'featured' => '1',
        ], $skippedState->activeQueryFilters);
        self::assertSame([
            'title' => ['contains' => 'Retriever'],
            'breed_size' => 'large',
            'category' => 'cat_breeds',
            'featured' => true,
        ], $skippedState->entityListFilters);
        self::assertCount(3, $skippedState->fieldFilters);
        self::assertSame('category', $skippedState->fieldFilters[1]['name']);
        self::assertSame(EntityReferenceOptions::MODE_TEXT, $skippedState->fieldFilters[1]['mode']);
        self::assertSame([], $skippedState->fieldFilters[1]['options']);
        self::assertSame('cat_breeds', $skippedState->fieldFilters[1]['value']);
        self::assertNull($skippedState->fieldFilters[1]['help_text']);
        self::assertSame(
            '/admin/content/content/article?state=draft&q=Retriever&filter%5Bbreed_size%5D=large&filter%5Bcategory%5D=cat_breeds&filter%5Bfeatured%5D=1&limit=10',
            $skippedState->buildListUrl('/admin/content/content/article', 'draft', 10),
        );

        // Sanity check: default resolveReferenceOptions=true resolves reference options via entity.list
        $defaultState = $resolver->resolve(
            bundleSchema: [],
            descriptors: $descriptors,
            query: $query,
            context: $context,
            referenceOptionResolver: $refResolver,
        );

        self::assertSame(1, $entityListCalls);
        self::assertSame(EntityReferenceOptions::MODE_SELECT, $defaultState->fieldFilters[1]['mode']);
        self::assertCount(2, $defaultState->fieldFilters[1]['options']);
        self::assertSame($skippedState->activeQueryFilters, $defaultState->activeQueryFilters);
    }

    /**
     * @param array<string, array{total: int, items: list<array<string, mixed>>}> $pagesByKey
     * @param (callable(): void)|null $onEntityList
     */
    private function createReferenceResolver(
        array $pagesByKey,
        ?PolicyEnforcerInterface $policyEnforcer = null,
        ?callable $onEntityList = null,
    ): EntityReferenceOptionResolver {
        $registry = new OperationRegistry();
        $policy = $policyEnforcer ?? new AllowAllPolicyEnforcer();

        $registry->register(new class ($pagesByKey, $policy, $onEntityList) implements OperationInterface {
            /**
             * @param array<string, array{total: int, items: list<array<string, mixed>>}> $pagesByKey
             * @param (callable(): void)|null $onEntityList
             */
            public function __construct(
                private readonly array $pagesByKey,
                private readonly PolicyEnforcerInterface $policy,
                private readonly mixed $onEntityList,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.list',
                    description: 'Stub list',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                if (is_callable($this->onEntityList)) {
                    ($this->onEntityList)();
                }

                $entityType = is_string($input['entity_type'] ?? null) ? $input['entity_type'] : '';
                $bundle = is_string($input['bundle'] ?? null) ? $input['bundle'] : '';

                $this->policy->assertAllowed(
                    actor: $context->actor,
                    operation: 'entity.list',
                    requiredPermissions: [sprintf('entity.%s.%s.read', $entityType, $bundle)],
                );

                $page = $this->pagesByKey[$entityType . '.' . $bundle] ?? ['total' => 0, 'items' => []];

                return new OperationResult(data: [
                    'items' => $page['items'],
                    'total' => $page['total'],
                    'limit' => 100,
                    'offset' => 0,
                ]);
            }
        });

        return new EntityReferenceOptionResolver(
            new OperationBus($registry, $policy, new JsonSchemaValidator(), new NullAuditLogger()),
        );
    }

    private function actorContext(): ExecutionContext
    {
        return new ExecutionContext(
            actor: new AuthenticatedActor(id: 'user_admin', type: ActorType::Human, roleIds: ['role_admin']),
            correlationId: 'test-filter-resolver',
        );
    }
}
