<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

interface AdminThemeInterface
{
    public const string SERVICE_TAG = 'phrame.admin_theme';

    /**
     * Strict machine name matching `^[a-z][a-z0-9_]*$` (e.g. `default`).
     */
    public function id(): string;

    /**
     * Human-readable theme name.
     */
    public function label(): string;

    /**
     * Template directories prepended ahead of `@admin_base` so themes can
     * override individual templates or all templates.
     *
     * @return list<string>
     */
    public function templatePaths(): array;

    /**
     * Explicit allowlist of static assets served under `/admin/assets/<key>`.
     *
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array;

    /**
     * Ordered list of `/admin/assets/<key>` stylesheet URLs rendered in `<head>`.
     *
     * @return list<string>
     */
    public function stylesheets(): array;

    /**
     * Ordered list of `/admin/assets/<key>` script URLs rendered with `defer`.
     *
     * @return list<string>
     */
    public function scripts(): array;

    /**
     * Optional default template variables exposed under `theme.variables`.
     *
     * @return array<string, mixed>
     */
    public function variables(): array;
}
