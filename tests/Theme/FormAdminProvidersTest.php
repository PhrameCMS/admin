<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Theme;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Asset\FormAdminAssetProvider;
use PhrameCms\Admin\Theme\FormAdminTemplateNamespaceProvider;
use PhrameCms\Form\FormModule;

final class FormAdminProvidersTest extends TestCase
{
    public function testFormAdminTemplateNamespaceProviderExposesFormTemplatesDir(): void
    {
        $provider = new FormAdminTemplateNamespaceProvider();
        $namespaces = $provider->namespaces();

        self::assertSame([FormModule::TEMPLATE_NAMESPACE => FormModule::templatesDir()], $namespaces);
        self::assertDirectoryExists($namespaces[FormModule::TEMPLATE_NAMESPACE]);
        self::assertFileExists($namespaces[FormModule::TEMPLATE_NAMESPACE] . '/fields.html.twig');
    }

    public function testFormAdminAssetProviderExposesFormJsForContentPages(): void
    {
        $provider = new FormAdminAssetProvider();

        self::assertSame(FormModule::ASSET_NAMESPACE, $provider->namespace());
        self::assertSame([], $provider->stylesheets());
        self::assertSame(['/admin/assets/ext/form/form.js'], $provider->scripts());
        self::assertSame(['/admin/content'], $provider->pathPrefixes());

        $assets = $provider->assets();
        self::assertArrayHasKey('form.js', $assets);
        self::assertSame('application/javascript; charset=utf-8', $assets['form.js']['contentType']);
        self::assertFileExists($assets['form.js']['path']);
    }
}
