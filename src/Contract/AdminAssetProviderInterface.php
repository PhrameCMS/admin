<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Theme\Contract\AssetProviderInterface;

/**
 * Registers module- or widget-owned static CSS/JS assets served safely under
 * `/admin/assets/ext/{namespace}/{file}` and optionally enqueued into `<head>`
 * under the Admin UI's strict `default-src 'self'` CSP.
 *
 * Strictly Twig-free and decoupled from external CDNs or Node build pipelines.
 */
interface AdminAssetProviderInterface extends AssetProviderInterface
{
    public const string SERVICE_TAG = 'phrame.admin_asset_provider';
}
