<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Http;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Http\DiffViewBuilder;

final class DiffViewBuilderTest extends TestCase
{
    public function testBuildConfigDiffNormalizesCreatedUpdatedDeletedAndConfirmForm(): void
    {
        $builder = new DiffViewBuilder();

        $diff = $builder->buildConfigDiff(
            rawDiff: [
                'created' => [
                    ['name' => 'site.new', 'before' => null, 'after' => ['z' => 1, 'a' => 2]],
                    ['name' => '', 'before' => null, 'after' => []],
                    'invalid-entry',
                ],
                'updated' => [
                    [
                        'name' => 'site.settings',
                        'before' => ['title' => 'Old'],
                        'after' => ['title' => 'New'],
                    ],
                ],
                'deleted' => [
                    [
                        'name' => 'site.legacy',
                        'before' => ['enabled' => false],
                        'after' => null,
                    ],
                ],
            ],
            title: 'Preview Import',
            isDryRun: true,
            summary: '3 changes pending.',
            confirmAction: '/admin/config/import',
            confirmLabel: 'Apply Import',
            confirmFields: [['name' => 'delete_missing', 'value' => '1']],
        );

        self::assertSame('config_diff', $diff['mode']);
        self::assertSame('Preview Import', $diff['title']);
        self::assertTrue($diff['is_dry_run']);
        self::assertSame('3 changes pending.', $diff['summary']);
        self::assertFalse($diff['is_empty']);
        self::assertSame(3, $diff['total_changes']);
        self::assertSame('3 pending change(s)', $diff['change_badge_label']);
        self::assertSame('in_review', $diff['change_badge_variant']);
        self::assertSame('/admin/config/import', $diff['confirm_action']);
        self::assertSame('Apply Import', $diff['confirm_label']);
        self::assertSame([['name' => 'delete_missing', 'value' => '1']], $diff['confirm_fields']);

        self::assertCount(1, $diff['created']);
        self::assertSame('site.new', $diff['created'][0]['name']);
        self::assertNull($diff['created'][0]['before_json']);
        self::assertSame("{\n    \"a\": 2,\n    \"z\": 1\n}", $diff['created'][0]['after_json']);

        self::assertCount(1, $diff['updated']);
        self::assertSame('site.settings', $diff['updated'][0]['name']);
        self::assertSame("{\n    \"title\": \"Old\"\n}", $diff['updated'][0]['before_json']);
        self::assertSame("{\n    \"title\": \"New\"\n}", $diff['updated'][0]['after_json']);

        self::assertCount(1, $diff['deleted']);
        self::assertSame('site.legacy', $diff['deleted'][0]['name']);
        self::assertSame("{\n    \"enabled\": false\n}", $diff['deleted'][0]['before_json']);
        self::assertNull($diff['deleted'][0]['after_json']);
    }

    public function testBuildConfigDiffHandlesEmptyAndMalformedInputs(): void
    {
        $builder = new DiffViewBuilder();

        $diff = $builder->buildConfigDiff(
            rawDiff: [
                'created' => 'not-an-array',
                'updated' => [],
                'deleted' => [],
            ],
            title: 'Empty Diff',
            isDryRun: false,
        );

        self::assertTrue($diff['is_empty']);
        self::assertSame(0, $diff['total_changes']);
        self::assertFalse($diff['is_dry_run']);
        self::assertNull($diff['summary']);
        self::assertSame([], $diff['created']);
        self::assertSame([], $diff['updated']);
        self::assertSame([], $diff['deleted']);
    }

    public function testBuildConfigDiffSupportsSchemaApplyAddedModifiedRemovedKeys(): void
    {
        $builder = new DiffViewBuilder();

        $diff = $builder->buildConfigDiff(
            rawDiff: [
                'added' => [
                    ['name' => 'field.storage.content.title', 'before' => null, 'after' => ['type' => 'string']],
                ],
                'modified' => [
                    ['name' => 'field.instance.content.article.title', 'before' => ['weight' => 0], 'after' => ['weight' => 10]],
                ],
                'removed' => [
                    ['name' => 'field.instance.content.article.legacy', 'before' => ['label' => 'Old'], 'after' => null],
                ],
            ],
            title: 'Schema Apply Preview',
            isDryRun: true,
        );

        self::assertFalse($diff['is_empty']);
        self::assertSame(3, $diff['total_changes']);
        self::assertSame('field.storage.content.title', $diff['created'][0]['name']);
        self::assertSame('field.instance.content.article.title', $diff['updated'][0]['name']);
        self::assertSame('field.instance.content.article.legacy', $diff['deleted'][0]['name']);
    }

    public function testBuildConfigDiffSupportsCustomChangeBadgeLabelAndVariant(): void
    {
        $builder = new DiffViewBuilder();

        $applied = $builder->buildConfigDiff(
            rawDiff: [
                'updated' => [
                    ['name' => 'admin.settings', 'before' => ['brand_name' => 'Old'], 'after' => ['brand_name' => 'New']],
                ],
            ],
            title: 'Proposed Canonical Diff',
            isDryRun: false,
            changeLabel: 'applied change(s)',
            changeBadgeVariant: 'success',
        );

        self::assertSame('1 applied change(s)', $applied['change_badge_label']);
        self::assertSame('success', $applied['change_badge_variant']);

        $proposed = $builder->buildConfigDiff(
            rawDiff: [
                'created' => [
                    ['name' => 'site.a', 'before' => null, 'after' => ['enabled' => true]],
                    ['name' => 'site.b', 'before' => null, 'after' => ['enabled' => false]],
                ],
            ],
            title: 'Proposed Canonical Diff',
            isDryRun: false,
            changeLabel: 'proposed change(s)',
            changeBadgeVariant: 'archived',
        );

        self::assertSame('2 proposed change(s)', $proposed['change_badge_label']);
        self::assertSame('archived', $proposed['change_badge_variant']);
    }

    public function testBuildObjectDiffFormatsStatusesAndValueTypes(): void
    {
        $builder = new DiffViewBuilder();

        $preview = $builder->buildObjectDiff(
            title: 'Preview Bundle',
            target: 'entity.bundle.content.article',
            before: [
                'id' => 'article',
                'label' => 'Old Label',
                'deprecated' => null,
                'flag' => true,
                'empty' => '',
            ],
            after: [
                'id' => 'article',
                'label' => 'Article',
                'flag' => false,
                'count' => 3,
                'ratio' => 1.5,
                'meta' => ['b' => 2, 'a' => 1],
            ],
            changed: true,
            confirmAction: '/admin/schema/bundles',
            confirmLabel: 'Apply Bundle Live',
            confirmFields: [['name' => 'id', 'value' => 'article']],
        );

        self::assertSame('object_diff', $preview['mode']);
        self::assertTrue($preview['is_dry_run']);
        self::assertTrue($preview['changed']);
        self::assertSame('entity.bundle.content.article', $preview['target']);
        self::assertNotNull($preview['before_json']);
        self::assertNotNull($preview['after_json']);

        $byField = [];
        foreach ($preview['rows'] as $row) {
            $byField[$row['field']] = $row;
        }

        self::assertSame('unchanged', $byField['id']['status']);
        self::assertSame('article', $byField['id']['before']);
        self::assertSame('article', $byField['id']['after']);

        self::assertSame('changed', $byField['label']['status']);
        self::assertSame('Old Label', $byField['label']['before']);
        self::assertSame('Article', $byField['label']['after']);

        self::assertSame('changed', $byField['flag']['status']);
        self::assertSame('true', $byField['flag']['before']);
        self::assertSame('false', $byField['flag']['after']);

        self::assertSame('removed', $byField['deprecated']['status']);
        self::assertSame('null', $byField['deprecated']['before']);
        self::assertSame('—', $byField['deprecated']['after']);

        self::assertSame('removed', $byField['empty']['status']);
        self::assertSame('""', $byField['empty']['before']);

        self::assertSame('added', $byField['count']['status']);
        self::assertSame('—', $byField['count']['before']);
        self::assertSame('3', $byField['count']['after']);

        self::assertSame('added', $byField['ratio']['status']);
        self::assertSame('1.5', $byField['ratio']['after']);

        self::assertSame('added', $byField['meta']['status']);
        self::assertSame("{\n    \"a\": 1,\n    \"b\": 2\n}", $byField['meta']['after']);

        $stored = $builder->buildObjectDiff(
            title: 'Stored Diff',
            target: 'ent_1',
            before: ['a' => 1],
            after: ['a' => 2],
            changed: true,
            isDryRun: false,
        );
        self::assertFalse($stored['is_dry_run']);
    }

    public function testEncodeCanonicalJsonFormatsEmptyArrayAsObject(): void
    {
        $builder = new DiffViewBuilder();

        self::assertSame('{}', $builder->encodeCanonicalJson([]));
        self::assertSame("{\n    \"a\": 1,\n    \"b\": 2\n}", $builder->encodeCanonicalJson(['b' => 2, 'a' => 1]));
    }

    public function testBuildsDiffPreviewForCreateUpdateAndDelete(): void
    {
        $builder = new DiffViewBuilder();

        $updateDiff = $builder->buildDiffPreview(
            'Update',
            [
                'state' => 'draft',
                'fields' => [
                    'title' => 'Old Title',
                    'subtitle' => 'Removed Sub',
                    'featured' => true,
                ],
            ],
            [
                'state' => 'published',
                'fields' => [
                    'title' => 'New Title',
                    'featured' => true,
                    'tags' => ['php'],
                ],
            ],
        );

        self::assertSame('Update', $updateDiff['action']);
        self::assertSame('draft', $updateDiff['state_before']);
        self::assertSame('published', $updateDiff['state_after']);
        self::assertNotNull($updateDiff['before_json']);
        self::assertNotNull($updateDiff['after_json']);

        $rowsByField = [];
        foreach ($updateDiff['rows'] as $row) {
            $rowsByField[$row['field']] = $row;
        }

        self::assertSame('changed', $rowsByField['title']['status']);
        self::assertSame('Old Title', $rowsByField['title']['before']);
        self::assertSame('New Title', $rowsByField['title']['after']);

        self::assertSame('removed', $rowsByField['subtitle']['status']);
        self::assertSame('—', $rowsByField['subtitle']['after']);

        self::assertSame('unchanged', $rowsByField['featured']['status']);
        self::assertSame('true', $rowsByField['featured']['before']);

        self::assertSame('added', $rowsByField['tags']['status']);
        self::assertSame('—', $rowsByField['tags']['before']);
        self::assertStringContainsString('php', $rowsByField['tags']['after']);

        $deleteDiff = $builder->buildDiffPreview('Delete', ['state' => 'draft', 'fields' => ['title' => 'Bye']], null);
        self::assertSame('draft', $deleteDiff['state_before']);
        self::assertNull($deleteDiff['state_after']);
        self::assertNull($deleteDiff['after_json']);
        self::assertSame('removed', $deleteDiff['rows'][0]['status']);
        self::assertCount(1, $deleteDiff['changed_rows']);
        self::assertSame([], $deleteDiff['unchanged_rows']);

        $labeledDiff = $builder->buildDiffPreview(
            'Update',
            [
                'state' => 'draft',
                'fields' => [
                    'title' => 'Old Title',
                    'slug' => 'same-slug',
                    'body' => "Line 1\nLine 2",
                ],
            ],
            [
                'state' => 'draft',
                'fields' => [
                    'title' => 'New Title',
                    'slug' => 'same-slug',
                    'body' => "Line 1\nLine 2",
                    'summary' => 'Added summary',
                ],
            ],
            [
                'title' => 'Headline',
                'slug' => 'URL Slug',
                'body' => 'Body (Markdown)',
                'summary' => 'Summary',
            ],
        );

        self::assertCount(4, $labeledDiff['rows']);
        self::assertCount(2, $labeledDiff['changed_rows']);
        self::assertCount(2, $labeledDiff['unchanged_rows']);
        self::assertSame(['title', 'summary'], array_column($labeledDiff['changed_rows'], 'field'));
        self::assertSame(['Headline', 'Summary'], array_column($labeledDiff['changed_rows'], 'label'));
        self::assertSame(['slug', 'body'], array_column($labeledDiff['unchanged_rows'], 'field'));
        self::assertSame(['URL Slug', 'Body (Markdown)'], array_column($labeledDiff['unchanged_rows'], 'label'));

        $revisionDiff = $builder->buildRevisionFieldDiff(
            previousFields: [
                'title' => 'First Title',
                'slug' => 'unchanged-slug',
                'body' => "Line 1\nLine 2",
                'legacy' => 'Removed note',
            ],
            currentFields: [
                'title' => 'Updated Title',
                'slug' => 'unchanged-slug',
                'body' => "Line 1\nLine 2\nLine 3",
                'summary' => 'New summary',
            ],
            fieldLabels: [
                'title' => 'Headline',
                'summary' => 'Summary',
                'body' => 'Body (Markdown)',
                'legacy' => 'Legacy Note',
            ],
        );

        self::assertSame(['title', 'summary', 'body', 'legacy'], array_column($revisionDiff, 'field'));
        self::assertSame(['Headline', 'Summary', 'Body (Markdown)', 'Legacy Note'], array_column($revisionDiff, 'label'));
        self::assertSame(['changed', 'added', 'changed', 'removed'], array_column($revisionDiff, 'status'));
        self::assertSame("Line 1\nLine 2", $revisionDiff[2]['before']);
        self::assertSame("Line 1\nLine 2\nLine 3", $revisionDiff[2]['after']);
    }

    public function testFormatsDisplayValues(): void
    {
        self::assertSame('—', DiffViewBuilder::formatDisplayValue(null));
        self::assertSame('true', DiffViewBuilder::formatDisplayValue(true));
        self::assertSame('false', DiffViewBuilder::formatDisplayValue(false));
        self::assertSame('42', DiffViewBuilder::formatDisplayValue(42));
        self::assertSame('3.14', DiffViewBuilder::formatDisplayValue(3.14));
        self::assertSame('hello', DiffViewBuilder::formatDisplayValue('hello'));
        self::assertStringContainsString('"a": 1', DiffViewBuilder::formatDisplayValue(['a' => 1]));
        self::assertSame('stdClass', DiffViewBuilder::formatDisplayValue(new \stdClass()));
    }

    public function testExtractsObjectDiffArraysAndNormalizesStringKeys(): void
    {
        self::assertSame(
            ['before' => null, 'after' => null],
            DiffViewBuilder::extractObjectDiffArrays('not-an-array'),
        );
        self::assertSame(
            ['before' => ['0' => 'old', 'label' => 'Before'], 'after' => ['label' => 'After']],
            DiffViewBuilder::extractObjectDiffArrays([
                'before' => [0 => 'old', 'label' => 'Before'],
                'after' => ['label' => 'After'],
            ]),
        );
        self::assertSame(
            ['before' => null, 'after' => ['k' => 'v']],
            DiffViewBuilder::extractObjectDiffArrays(['before' => 'invalid', 'after' => ['k' => 'v']]),
        );
    }
}
