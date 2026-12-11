<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Asset;

use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Form\FormModule;

/**
 * Serves and enqueues `phramecms/form`'s progressive-enhancement `form.js` asset
 * (repeaters, color pickers, auto-slug) under `/admin/assets/ext/form/form.js`
 * on Admin content pages.
 */
final readonly class FormAdminAssetProvider implements AdminAssetProviderInterface
{
    public const string SCRIPT_URL = '/admin/assets/ext/' . FormModule::ASSET_NAMESPACE . '/form.js';

    public function namespace(): string
    {
        return FormModule::ASSET_NAMESPACE;
    }

    /**
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array
    {
        return [
            'form.js' => [
                'path' => FormModule::assetsDir() . '/form.js',
                'contentType' => 'application/javascript; charset=utf-8',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function stylesheets(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function scripts(): array
    {
        return [self::SCRIPT_URL];
    }

    /**
     * @return list<string>
     */
    public function pathPrefixes(): array
    {
        return ['/admin/content'];
    }
}
