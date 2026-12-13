<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Contract;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Asset\FormAdminAssetProvider;
use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminLoggingMiddleware;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AppearanceAdminController;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DiffViewBuilder;
use PhrameCms\Admin\Http\ProposalAdminController;
use PhrameCms\Admin\Navigation\AdminMenuItem;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Admin\Theme\AdminSettings;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Admin\Theme\FormAdminTemplateNamespaceProvider;
use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Admin\View\AdminPresenterFilterProvider;
use PhrameCms\Admin\Widget\AdminJsonFieldWidget;
use PhrameCms\Admin\Widget\AdminMarkdownFieldWidget;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Theme\Contract\AssetProviderInterface;
use PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface;
use PhrameCms\Theme\Contract\ThemeInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;

final class ContractBoundaryTest extends TestCase
{
    public function testEntireAdminSourceTreeHasZeroTwigImports(): void
    {
        $srcRoot = dirname(__DIR__, 2) . '/src';
        self::assertDirectoryExists($srcRoot);

        $pathsToCheck = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $pathsToCheck[] = $file->getPathname();
            }
        }

        self::assertNotEmpty($pathsToCheck);

        foreach ($pathsToCheck as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Twig\\',
                $contents,
                sprintf('File "%s" must not reference any Twig\\* types (all Twig encapsulation lives in phramecms/theme).', $path),
            );
        }
    }

    public function testPublicSignaturesDoNotLeakTwigTypes(): void
    {
        $classes = [
            AdminModule::class,
            AdminAssetProviderInterface::class,
            AdminDashboardWidgetInterface::class,
            AdminMenuProviderInterface::class,
            AdminResponderInterface::class,
            AdminTemplateNamespaceProviderInterface::class,
            AdminThemeInterface::class,
            FormAdminAssetProvider::class,
            FormAdminTemplateNamespaceProvider::class,
            DefaultAdminTheme::class,
            AdminSettings::class,
            AdminSettingsResolver::class,
            AdminSettingsSchemaProvider::class,
            AdminMenuItem::class,
            AdminLoggingMiddleware::class,
            AdminResponder::class,
            AdminRoute::class,
            AdminSecurityHeadersMiddleware::class,
            AppearanceAdminController::class,
            AssetController::class,
            ContentAdminController::class,
            DiffViewBuilder::class,
            ProposalAdminController::class,
            AdminPresenter::class,
            AdminPresenterFilterProvider::class,
            AdminMarkdownFieldWidget::class,
            AdminJsonFieldWidget::class,
            AdminException::class,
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

    public function testServiceTagsContractInheritanceAndExceptionHierarchy(): void
    {
        self::assertSame('phrame.admin_asset_provider', AdminAssetProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_dashboard_widget', AdminDashboardWidgetInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_menu', AdminMenuProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_template_namespace', AdminTemplateNamespaceProviderInterface::SERVICE_TAG);
        self::assertSame('phrame.admin_theme', AdminThemeInterface::SERVICE_TAG);
        self::assertSame('phrame.field_widget', FieldFormWidgetInterface::SERVICE_TAG);

        self::assertContains(ThemeInterface::class, (new ReflectionClass(AdminThemeInterface::class))->getInterfaceNames());
        self::assertContains(
            TemplateNamespaceProviderInterface::class,
            (new ReflectionClass(AdminTemplateNamespaceProviderInterface::class))->getInterfaceNames(),
        );
        self::assertContains(AssetProviderInterface::class, (new ReflectionClass(AdminAssetProviderInterface::class))->getInterfaceNames());

        $exception = new AdminException('Admin failure.');
        self::assertInstanceOf(CoreException::class, $exception);
    }
}
