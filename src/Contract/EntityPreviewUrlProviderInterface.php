<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

/**
 * Resolves an optional canonical public-site URL for a CMS entity so the Admin UI
 * can display "View on site ↗" links in Content List rows and Content Edit views.
 *
 * Returned URLs must be safe relative paths (`/posts/hello`) or `http(s)://` URLs;
 * unsafe schemes (`javascript:`, `data:`, protocol-relative `//`, etc.) are rejected.
 */
interface EntityPreviewUrlProviderInterface
{
    public const string SERVICE_TAG = 'phrame.admin_entity_url_provider';

    /**
     * Resolves a public URL for the given entity, or returns null when this provider
     * does not apply to the entity or no public URL is available.
     *
     * @param array<string, mixed> $fields
     */
    public function resolveUrl(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string;
}
