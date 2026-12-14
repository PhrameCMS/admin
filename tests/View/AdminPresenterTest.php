<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\View;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\View\AdminPresenter;

final class AdminPresenterTest extends TestCase
{
    public function testHumanizesWorkflowStatesAndTransitionVerbs(): void
    {
        self::assertSame('Draft', AdminPresenter::workflowStateLabel('draft'));
        self::assertSame('In Review', AdminPresenter::workflowStateLabel('in_review'));
        self::assertSame('Published', AdminPresenter::workflowStateLabel('published'));
        self::assertSame('Archived', AdminPresenter::workflowStateLabel('archived'));
        self::assertSame('In Review', AdminPresenter::workflowStateLabel('  IN_REVIEW  '));
        self::assertSame('Needs Legal Signoff', AdminPresenter::workflowStateLabel('needs_legal_signoff'));
        self::assertSame('', AdminPresenter::workflowStateLabel('   '));

        self::assertSame('Publish', AdminPresenter::workflowTransitionVerb('published'));
        self::assertSame('Publish', AdminPresenter::workflowTransitionVerb('  PUBLISHED  '));
        self::assertSame('Submit for Review', AdminPresenter::workflowTransitionVerb('in_review'));
        self::assertSame('Move to Draft', AdminPresenter::workflowTransitionVerb('draft'));
        self::assertSame('Archive', AdminPresenter::workflowTransitionVerb('archived'));
        self::assertSame('Move to Pending Approval', AdminPresenter::workflowTransitionVerb('pending_approval'));
        self::assertSame('', AdminPresenter::workflowTransitionVerb('   '));
        self::assertSame('', AdminPresenter::workflowTransitionVerb(''));
    }

    public function testFormatsTimestampsToUtcAndEscapesHtmlSafely(): void
    {
        self::assertSame('Nov 28, 2026 · 06:25', AdminPresenter::formatTimestamp('2026-11-28T06:25:42+00:00'));
        self::assertSame('Nov 5, 2026 · 06:25', AdminPresenter::formatTimestamp('2026-11-05T08:25:42+02:00'));
        self::assertSame('—', AdminPresenter::formatTimestamp(null));
        self::assertSame('—', AdminPresenter::formatTimestamp('   '));
        self::assertSame('not-a-date', AdminPresenter::formatTimestamp(' not-a-date '));
        self::assertSame('now', AdminPresenter::formatTimestamp('now'));

        self::assertSame('2026-11-28 06:25:42 UTC', AdminPresenter::formatTimestampTitle('2026-11-28T06:25:42+00:00'));
        self::assertSame('2026-11-05 06:25:42 UTC', AdminPresenter::formatTimestampTitle('2026-11-05T08:25:42+02:00'));
        self::assertSame('', AdminPresenter::formatTimestampTitle(null));
        self::assertSame('not-a-date', AdminPresenter::formatTimestampTitle('not-a-date'));

        self::assertSame(
            '<time datetime="2026-11-28T06:25:42+00:00" title="2026-11-28 06:25:42 UTC" class="admin-time">Nov 28, 2026 · 06:25</time>',
            AdminPresenter::formatTimestampHtml('2026-11-28T06:25:42+00:00'),
        );
        self::assertSame('<span class="muted-text">—</span>', AdminPresenter::formatTimestampHtml(''));
        self::assertSame('<span class="muted-text">—</span>', AdminPresenter::formatTimestampHtml(null));

        // XSS payload in malformed timestamp is strictly escaped
        $xssHtml = AdminPresenter::formatTimestampHtml('"><script>alert(1)</script>');
        self::assertStringNotContainsString('<script>', $xssHtml);
        self::assertSame(
            '<time datetime="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;" title="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;" class="admin-time">&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;</time>',
            $xssHtml,
        );
    }

    public function testHumanizesEnumValuesWhilePreservingHumanLabels(): void
    {
        self::assertSame('Small', AdminPresenter::humanizeEnumValue('small'));
        self::assertSame('Extra Large', AdminPresenter::humanizeEnumValue('extra_large'));
        self::assertSame('In Progress', AdminPresenter::humanizeEnumValue('in-progress'));
        self::assertSame('High Priority', AdminPresenter::humanizeEnumValue('HIGH_PRIORITY'));
        self::assertSame('Camel Case', AdminPresenter::humanizeEnumValue('camelCase'));
        self::assertSame('Dog Breeds', AdminPresenter::humanizeEnumValue('dog breeds'));
        self::assertSame('Dog Breeds', AdminPresenter::humanizeEnumValue('Dog Breeds'));
        self::assertSame('iOS App', AdminPresenter::humanizeEnumValue('iOS App'));
        self::assertSame('', AdminPresenter::humanizeEnumValue('  '));
    }

    public function testFormatsActorTypeLabelsAndResolvesEntityDisplayLabels(): void
    {
        self::assertSame('AI Agent', AdminPresenter::actorTypeLabel('agent'));
        self::assertSame('Human', AdminPresenter::actorTypeLabel('human'));
        self::assertSame('System', AdminPresenter::actorTypeLabel('system'));
        self::assertSame('Webhook', AdminPresenter::actorTypeLabel('webhook'));
        self::assertSame('Unknown', AdminPresenter::actorTypeLabel(''));

        self::assertSame(
            'Custom Label',
            AdminPresenter::resolveEntityDisplayLabel(['display_label' => 'Custom Label'], ['title' => 'Ignored'], 'fallback'),
        );
        self::assertSame(
            'Article Headline',
            AdminPresenter::resolveEntityDisplayLabel(['display_label' => '   '], ['title' => 'Article Headline'], 'fallback'),
        );
        self::assertSame(
            'my-slug',
            AdminPresenter::resolveEntityDisplayLabel([], ['slug' => 'my-slug'], 'fallback'),
        );
        self::assertSame(
            'fallback-id',
            AdminPresenter::resolveEntityDisplayLabel([], ['title' => '  '], 'fallback-id'),
        );
        self::assertSame('My Name', AdminPresenter::extractDisplayTitle(['name' => 'My Name'], 'fb'));
        self::assertSame('My Label', AdminPresenter::extractDisplayTitle(['label' => 'My Label'], 'fb'));
    }
}
