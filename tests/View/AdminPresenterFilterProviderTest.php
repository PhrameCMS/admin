<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\View;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\View\AdminPresenterFilterProvider;
use PhrameCms\Form\FormModule;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Exception\TemplateException;

final class AdminPresenterFilterProviderTest extends TestCase
{
    public function testProvidesAdminScopedPresentationFiltersOnlyToAdminRenderer(): void
    {
        $provider = new AdminPresenterFilterProvider();
        $filters = $provider->filters();

        self::assertCount(5, $filters);

        $byName = [];
        foreach ($filters as $definition) {
            self::assertSame([FormModule::ADMIN_SCOPE], $definition->scopes);
            self::assertTrue($definition->appliesToScope(FormModule::ADMIN_SCOPE));
            self::assertFalse($definition->appliesToScope(FormModule::SITE_SCOPE));
            $byName[$definition->name] = $definition;
        }

        self::assertFalse($byName['admin_state']->isSafeHtml);
        self::assertFalse($byName['admin_transition_verb']->isSafeHtml);
        self::assertFalse($byName['admin_enum_label']->isSafeHtml);
        self::assertFalse($byName['admin_time_text']->isSafeHtml);
        self::assertTrue($byName['admin_time']->isSafeHtml);

        // Non-string values degrade gracefully
        self::assertSame('', ($byName['admin_state']->callable)(123));
        self::assertSame('', ($byName['admin_transition_verb']->callable)(null));
        self::assertSame('', ($byName['admin_enum_label']->callable)(false));
        self::assertSame('—', ($byName['admin_time_text']->callable)(42));
        self::assertSame('<span class="muted-text">—</span>', ($byName['admin_time']->callable)(null));

        // Verify filter availability in Admin renderer vs exclusion in Site renderer
        $tempDir = sys_get_temp_dir() . '/phrame_admin_filter_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0o777, true);
        file_put_contents(
            $tempDir . '/admin_sample.html.twig',
            '{{ "in_review"|admin_state }}|{{ "published"|admin_transition_verb }}|{{ "dark_mode"|admin_enum_label }}|{{ "2026-11-28T06:25:42+00:00"|admin_time_text }}|{{ "2026-11-28T06:25:42+00:00"|admin_time }}',
        );
        file_put_contents(
            $tempDir . '/site_sample.html.twig',
            '{{ "in_review"|admin_state }}',
        );

        try {
            $adminRenderer = new TwigTemplateRenderer(
                templatePaths: [$tempDir],
                scope: FormModule::ADMIN_SCOPE,
                filterProviders: [$provider],
            );

            $rendered = $adminRenderer->render('admin_sample.html.twig');
            self::assertStringContainsString('In Review|Publish|Dark Mode|Nov 28, 2026 · 06:25|<time datetime="2026-11-28T06:25:42+00:00"', $rendered);

            $siteRenderer = new TwigTemplateRenderer(
                templatePaths: [$tempDir],
                scope: FormModule::SITE_SCOPE,
                filterProviders: [$provider],
            );

            $this->expectException(TemplateException::class);
            $this->expectExceptionMessage('admin_state');
            $siteRenderer->render('site_sample.html.twig');
        } finally {
            @unlink($tempDir . '/admin_sample.html.twig');
            @unlink($tempDir . '/site_sample.html.twig');
            @rmdir($tempDir);
        }
    }
}
