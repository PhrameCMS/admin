<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\ContentQueryHelper;
use PhrameCms\Form\FormFieldDescriptor;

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
}
