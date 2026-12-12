<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\ContentBulkActionHelper;
use PhrameCms\Entity\Workflow\WorkflowState;

final class ContentBulkActionHelperTest extends TestCase
{
    public function testParsesBulkActionsAndExtractsDeduplicatedIds(): void
    {
        self::assertSame(['type' => 'delete'], ContentBulkActionHelper::parseBulkAction('  delete  '));
        self::assertSame(
            ['type' => 'transition', 'state' => WorkflowState::Published],
            ContentBulkActionHelper::parseBulkAction(' transition:published '),
        );
        self::assertNull(ContentBulkActionHelper::parseBulkAction('transition:nonexistent'));
        self::assertNull(ContentBulkActionHelper::parseBulkAction('archive'));
        self::assertNull(ContentBulkActionHelper::parseBulkAction(123));

        self::assertSame([], ContentBulkActionHelper::extractBulkIds('not-an-array'));
        self::assertSame(
            ['ent_1', 'ent_2'],
            ContentBulkActionHelper::extractBulkIds([' ent_1 ', '', '   ', 42, 'ent_1', 'ent_2']),
        );
    }

    public function testExtractsReturnQueryAndFormatsBulkSummaries(): void
    {
        $query = ContentBulkActionHelper::extractBulkReturnQuery([
            'return_state' => ' draft ',
            'return_q' => ' hello ',
            'return_filter' => ['category' => 'news'],
            'return_limit' => '50',
            'return_offset' => '20',
            'return_sort' => ' title ',
            'return_dir' => ' asc ',
        ]);
        self::assertSame([
            'state' => 'draft',
            'q' => 'hello',
            'filter' => ['category' => 'news'],
            'limit' => '50',
            'offset' => '20',
            'sort' => 'title',
            'dir' => 'asc',
        ], $query);

        self::assertSame([], ContentBulkActionHelper::extractBulkReturnQuery([
            'return_state' => '   ',
            'return_q' => '',
            'return_filter' => 'invalid',
            'return_sort' => '  ',
            'return_dir' => '',
        ]));

        self::assertSame(
            'Deleted 3 item(s) permanently.',
            ContentBulkActionHelper::formatBulkSummary(['type' => 'delete'], 3, 0),
        );
        self::assertNull(ContentBulkActionHelper::formatBulkSummary(['type' => 'delete'], 0, 0));

        $publishAction = ['type' => 'transition', 'state' => WorkflowState::Published];
        self::assertSame(
            'Transitioned 2 item(s) to Published (1 already in Published, skipped).',
            ContentBulkActionHelper::formatBulkSummary($publishAction, 2, 1),
        );
        self::assertSame(
            'Transitioned 2 item(s) to Published.',
            ContentBulkActionHelper::formatBulkSummary($publishAction, 2, 0),
        );
        self::assertSame(
            'All 3 selected item(s) were already in Published (0 changed).',
            ContentBulkActionHelper::formatBulkSummary($publishAction, 0, 3),
        );
        self::assertNull(ContentBulkActionHelper::formatBulkSummary($publishAction, 0, 0));
    }
}
