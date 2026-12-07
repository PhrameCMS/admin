<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Contract;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\Asset\AdminAssetRegistry;
use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Contract\EntityPreviewUrlProviderInterface;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;
use PhrameCms\Admin\Contract\RepeaterItemFieldFormWidgetInterface;
use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Exception\AdminTemplateException;
use PhrameCms\Admin\Form\EntityReferenceOptionResolver;
use PhrameCms\Admin\Form\EntityReferenceOptions;
use PhrameCms\Admin\Form\FieldCoercionResult;
use PhrameCms\Admin\Form\FormFieldDescriptor;
use PhrameCms\Admin\Form\FormViewBuilder;
use PhrameCms\Admin\Form\SchemaFormMapper;
use PhrameCms\Admin\Http\ActorLabelResolver;
use PhrameCms\Admin\Http\AdminRequestContext;
use PhrameCms\Admin\Http\AdminRequestHelper;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AppearanceAdminController;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\ProposalAdminController;
use PhrameCms\Admin\Http\SafeUrlValidator;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Admin\Theme\AdminSettings;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\AdminThemeRegistry;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Core\Exception\CoreException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;

final class ContractBoundaryTest extends TestCase
{
    public function testPublicContractsHaveZeroTwigCoupling(): void
    {
        $srcRoot = dirname(__DIR__, 2) . '/src';
        $pathsToCheck = [];

        foreach (['Asset', 'Config', 'Contract', 'Theme', 'Navigation', 'Form', 'Http', 'Routing', 'Exception', 'View'] as $subDir) {
            $dir = $srcRoot . '/' . $subDir;
            self::assertDirectoryExists($dir);

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $pathsToCheck[] = $file->getPathname();
                }
            }
        }

        self::assertNotEmpty($pathsToCheck);

        foreach ($pathsToCheck as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Twig\\',
                $contents,
                sprintf('File "%s" must not reference any Twig\\* types.', $path),
            );
        }
    }

    public function testPublicSignaturesDoNotLeakTwigTypes(): void
    {
        $classes = [
            TemplateRendererInterface::class,
            ThemeAwareTemplateRendererInterface::class,
            AdminAssetProviderInterface::class,
            AdminAssetRegistry::class,
            AdminDashboardWidgetInterface::class,
            AdminMenuProviderInterface::class,
            AdminResponderInterface::class,
            AdminTemplateNamespaceProviderInterface::class,
            AdminThemeInterface::class,
            EntityPreviewUrlProviderInterface::class,
            FieldFormWidgetInterface::class,
            RepeaterItemFieldFormWidgetInterface::class,
            DefaultAdminTheme::class,
            AdminThemeRegistry::class,
            AdminSettings::class,
            AdminSettingsResolver::class,
            AdminSettingsSchemaProvider::class,
            AdminMenuItem::class,
            EntityReferenceOptions::class,
            EntityReferenceOptionResolver::class,
            FieldCoercionResult::class,
            FormFieldDescriptor::class,
            FormViewBuilder::class,
            SchemaFormMapper::class,
            ActorLabelResolver::class,
            AdminRequestContext::class,
            AdminRequestHelper::class,
            AdminResponder::class,
            AdminRoute::class,
            AdminSecurityHeadersMiddleware::class,
            AppearanceAdminController::class,
            AssetController::class,
            ProposalAdminController::class,
            SafeUrlValidator::class,
            AdminPresenter::class,
            AdminException::class,
            AdminTemplateException::class,
        ];

        foreach ($classes as $className) {
            $reflection = new ReflectionClass($className);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $returnType = $method->getReturnType();
                if ($returnType instanceof ReflectionNamedType) {
                    self::assertStringNotContainsString('Twig\\', $returnType->getName());
                }

                foreach ($method->getParameters() as $parameter) {
                    $paramType = $parameter->getType();
                    if ($paramType instanceof ReflectionNamedType) {
                        self::assertStringNotContainsString('Twig\\', $paramType->getName());
                    }
                }
            }
        }
    }

    public function testServiceTagsAndExceptionHierarchy(): void
    {
        self::assertSame('phrame.admin_asset_provider', AdminAssetProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_dashboard_widget', AdminDashboardWidgetInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_entity_url_provider', EntityPreviewUrlProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_menu', AdminMenuProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_template_namespace', AdminTemplateNamespaceProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_theme', AdminThemeInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_field_widget', FieldFormWidgetInterface::SERVICE_TAG);

        $templateException = new AdminTemplateException('Template not found.');
        self::assertInstanceOf(AdminException::class, $templateException);
        self::assertInstanceOf(CoreException::class, $templateException);
    }
}
