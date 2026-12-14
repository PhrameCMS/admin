<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\ContentQueryHelper;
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
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\User\Security\AuthenticatedActor;

final class ContentQueryHelperTest extends TestCase
{
    public function testParsesPositiveAndNonNegativeIntsWithBounds(): void
    {
        self::assertSame(1, ContentQueryHelper::parsePositiveInt(0, 20, 1, 500));
        self::assertSame(1, ContentQueryHelper::parsePositiveInt(-5, 20, 1, 500));
        self::assertSame(500, ContentQueryHelper::parsePositiveInt(999, 20, 1, 500));
        self::assertSame(50, ContentQueryHelper::parsePositiveInt(50, 20, 1, 500));
        self::assertSame(1, ContentQueryHelper::parsePositiveInt('0', 20, 1, 500));
        self::assertSame(500, ContentQueryHelper::parsePositiveInt(' 750 ', 20, 1, 500));
        self::assertSame(25, ContentQueryHelper::parsePositiveInt(' 25 ', 20, 1, 500));
        self::assertSame(20, ContentQueryHelper::parsePositiveInt('abc', 20, 1, 500));
        self::assertSame(20, ContentQueryHelper::parsePositiveInt('-10', 20, 1, 500));
        self::assertSame(20, ContentQueryHelper::parsePositiveInt(null, 20, 1, 500));

        self::assertSame(0, ContentQueryHelper::parseNonNegativeInt(-3, 5));
        self::assertSame(12, ContentQueryHelper::parseNonNegativeInt(12, 5));
        self::assertSame(0, ContentQueryHelper::parseNonNegativeInt('0', 5));
        self::assertSame(40, ContentQueryHelper::parseNonNegativeInt(' 40 ', 5));
        self::assertSame(5, ContentQueryHelper::parseNonNegativeInt('-1', 5));
        self::assertSame(5, ContentQueryHelper::parseNonNegativeInt('bad', 5));
        self::assertSame(5, ContentQueryHelper::parseNonNegativeInt(null, 5));
    }

    public function testParsesSortParamsAndBuildsEntitySortClauses(): void
    {
        self::assertSame(['key' => 'updated', 'dir' => 'desc'], ContentQueryHelper::parseSortParams([]));
        self::assertSame(['key' => 'updated', 'dir' => 'asc'], ContentQueryHelper::parseSortParams(['sort' => 'updated', 'dir' => 'ASC']));
        self::assertSame(['key' => 'title', 'dir' => 'asc'], ContentQueryHelper::parseSortParams(['sort' => ' TITLE ']));
        self::assertSame(['key' => 'title', 'dir' => 'desc'], ContentQueryHelper::parseSortParams(['sort' => 'title', 'dir' => ' DESC ']));
        self::assertSame(['key' => 'state', 'dir' => 'asc'], ContentQueryHelper::parseSortParams(['sort' => 'state', 'dir' => 'invalid']));
        self::assertSame(['key' => 'updated', 'dir' => 'desc'], ContentQueryHelper::parseSortParams(['sort' => 'unknown']));

        self::assertSame(
            [
                ['field' => 'headline', 'direction' => 'asc'],
                ['field' => 'updated_at', 'direction' => 'desc'],
            ],
            ContentQueryHelper::buildEntitySortClauses('title', 'asc', 'headline'),
        );
        self::assertSame(
            [
                ['field' => 'id', 'direction' => 'desc'],
                ['field' => 'updated_at', 'direction' => 'desc'],
            ],
            ContentQueryHelper::buildEntitySortClauses('title', 'desc', null),
        );
        self::assertSame(
            [
                ['field' => 'state', 'direction' => 'asc'],
                ['field' => 'updated_at', 'direction' => 'desc'],
            ],
            ContentQueryHelper::buildEntitySortClauses('state', 'asc', 'title'),
        );
        self::assertSame(
            [['field' => 'updated_at', 'direction' => 'asc']],
            ContentQueryHelper::buildEntitySortClauses('updated', 'asc', 'title'),
        );
    }

    public function testBuildRestoreFieldsPayloadFiltersDetachedFieldsAndClearsAbsentOptionalFields(): void
    {
        $descriptors = [
            new FormFieldDescriptor(
                name: 'title',
                label: 'Title',
                fieldType: 'string',
                inputType: 'text',
                required: true,
                multiple: false,
            ),
            new FormFieldDescriptor(
                name: 'subtitle',
                label: 'Subtitle',
                fieldType: 'string',
                inputType: 'text',
                required: false,
                multiple: false,
            ),
            new FormFieldDescriptor(
                name: 'body',
                label: 'Body',
                fieldType: 'text',
                inputType: 'textarea',
                required: false,
                multiple: false,
            ),
        ];

        $payload = ContentQueryHelper::buildRestoreFieldsPayload(
            targetFields: [
                'title' => 'Rev 1 Title',
                'body' => 'Rev 1 Body',
                'detached_legacy' => 'Must be stripped',
            ],
            currentFields: [
                'title' => 'Rev 2 Title',
                'subtitle' => 'Added in Rev 2',
                'detached_legacy' => 'Also ignored',
            ],
            descriptors: $descriptors,
        );

        self::assertSame([
            'title' => 'Rev 1 Title',
            'body' => 'Rev 1 Body',
            'subtitle' => null,
        ], $payload);
    }

    public function testLoadIncomingReferencesAndResolveCurrentRevisionNumberConsumeSnakeCasePayloads(): void
    {
        $registry = new OperationRegistry([
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'entity.references',
                        description: 'Stub references',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        mutatesState: false,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult(data: [
                        'count' => 2,
                        'references' => [
                            [
                                'source_id' => 'ent_post_1',
                                'source_entity_type' => 'content',
                                'source_bundle' => 'article',
                                'source_display_label' => 'Launch Post',
                                'source_state' => 'published',
                                'field_name' => 'author',
                            ],
                            [
                                'source_id' => 'ent_post_2',
                                'source_entity_type' => 'content',
                                'source_bundle' => 'article',
                                'source_display_label' => '   ',
                                'source_state' => 'in_review',
                                'field_name' => 'co_author',
                            ],
                        ],
                    ]);
                }
            },
            new class implements OperationInterface {
                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: 'entity.revisions',
                        description: 'Stub revisions',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        mutatesState: false,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult(data: [
                        'count' => 3,
                        'revisions' => [
                            ['revision_id' => 'rev_3'],
                            ['revision_id' => 'rev_2'],
                            ['revision_id' => 'rev_1'],
                        ],
                    ]);
                }
            },
        ]);

        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );
        $helper = new ContentQueryHelper($bus);
        $context = new ExecutionContext(
            actor: new AuthenticatedActor(id: 'usr_admin', type: ActorType::Human),
            correlationId: 'test-query-helper',
        );

        $refs = $helper->loadIncomingReferences('ent_author_1', $context);
        self::assertTrue($refs['permitted']);
        self::assertSame(2, $refs['count']);
        self::assertCount(2, $refs['items']);
        self::assertSame('Launch Post', $refs['items'][0]['source_label']);
        self::assertSame('published', $refs['items'][0]['source_state']);
        self::assertSame('author', $refs['items'][0]['field_name']);
        self::assertSame('ent_post_2', $refs['items'][1]['source_label']);
        self::assertSame('in_review', $refs['items'][1]['source_state']);
        self::assertSame('co_author', $refs['items'][1]['field_name']);

        // Intermediate revision (index 1 of 3) resolves to revision #2, distinct from total count 3
        self::assertSame(2, $helper->resolveCurrentRevisionNumber('ent_post_1', 'rev_2', $context));
        self::assertSame(1, $helper->resolveCurrentRevisionNumber('ent_post_1', 'rev_1', $context));
        self::assertSame(3, $helper->resolveCurrentRevisionNumber('ent_post_1', 'rev_unknown', $context));
    }
}
