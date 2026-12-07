<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

/**
 * Registers module- or widget-owned static CSS/JS assets served safely under
 * `/admin/assets/ext/{namespace}/{file}` and optionally enqueued into `<head>`
 * under the Admin UI's strict `default-src 'self'` CSP.
 *
 * Strictly Twig-free and decoupled from external CDNs or Node build pipelines.
 */
interface AdminAssetProviderInterface
{
    public const string SERVICE_TAG = 'phrame.admin_asset_provider';

    /**
     * Unique lowercase asset namespace matching `^[a-z][a-z0-9_]*$`
     * (excluding reserved namespaces such as `admin`, `admin_base`, `core`, `default`, `ext`, `theme`).
     */
    public function namespace(): string;

    /**
     * Explicit allowlist of static files served at `/admin/assets/ext/{namespace}/{file}`.
     *
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array;

    /**
     * Ordered list of same-origin stylesheet URLs (e.g. `/admin/assets/ext/{namespace}/widget.css`)
     * to enqueue in `<head>`.
     *
     * @return list<string>
     */
    public function stylesheets(): array;

    /**
     * Ordered list of same-origin deferred script URLs (e.g. `/admin/assets/ext/{namespace}/widget.js`)
     * to enqueue in `<head>`.
     *
     * @return list<string>
     */
    public function scripts(): array;

    /**
     * Optional list of admin path prefixes (e.g. `['/admin/content', '/admin/acme/tools']`)
     * restricting which admin pages enqueue this provider's stylesheets and scripts.
     *
     * Return an empty list `[]` to enqueue globally across all authenticated `/admin` pages.
     *
     * @return list<string>
     */
    public function pathPrefixes(): array;
}
