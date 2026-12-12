<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use stdClass;

final class AdminModuleTest extends TestCase
{
    public function testAdminThemeServiceResolvesLiveActiveThemeAcrossAdminSettingsUpdates(): void
    {
        $customDarkTheme = new class implements AdminThemeInterface {
            public function id(): string
            {
                return 'custom_dark';
            }

            public function label(): string
            {
                return 'Custom Dark';
            }

            public function templatePaths(): array
            {
                return [];
            }

            public function assets(): array
            {
                return [];
            }

            public function stylesheets(): array
            {
                return ['/admin/assets/admin.css', '/admin/assets/custom_dark.css'];
            }

            public function scripts(): array
            {
                return ['/admin/assets/admin.js'];
            }

            public function variables(): array
            {
                return ['mode' => 'dark'];
            }
        };

        $customThemeModule = new class ($customDarkTheme) implements ModuleInterface {
            public function __construct(private readonly AdminThemeInterface $theme) {}

            public function name(): string
            {
                return 'test.custom_dark_theme';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $theme = $this->theme;
                $builder->singleton(
                    'test.custom_dark_theme.theme',
                    static fn(): AdminThemeInterface => $theme,
                    [AdminThemeInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $customThemeModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $responder = $container->get(AdminResponderInterface::class);
        self::assertInstanceOf(AdminResponder::class, $responder);

        // Verify strict DI isolation between site and admin services
        $siteRenderer = $container->get(TemplateRendererInterface::class);
        $adminRenderer = $container->get(AdminModule::RENDERER_SERVICE);
        self::assertInstanceOf(TemplateRendererInterface::class, $siteRenderer);
        self::assertInstanceOf(TemplateRendererInterface::class, $adminRenderer);
        self::assertNotSame($siteRenderer, $adminRenderer);

        $siteThemeRegistry = $container->get(ThemeModule::SITE_THEME_REGISTRY_SERVICE);
        $adminThemeRegistry = $container->get(AdminModule::THEME_REGISTRY_SERVICE);
        self::assertInstanceOf(ThemeRegistry::class, $siteThemeRegistry);
        self::assertInstanceOf(ThemeRegistry::class, $adminThemeRegistry);
        self::assertNotSame($siteThemeRegistry, $adminThemeRegistry);
        self::assertTrue($siteThemeRegistry->isEmpty());
        self::assertFalse($adminThemeRegistry->isEmpty());

        $siteAssetRegistry = $container->get(ThemeModule::SITE_ASSET_REGISTRY_SERVICE);
        $adminAssetRegistry = $container->get(AdminModule::ASSET_REGISTRY_SERVICE);
        self::assertInstanceOf(AssetRegistry::class, $siteAssetRegistry);
        self::assertInstanceOf(AssetRegistry::class, $adminAssetRegistry);
        self::assertNotSame($siteAssetRegistry, $adminAssetRegistry);

        $siteMapper = $container->get(SchemaFormMapper::class);
        $adminMapper = $container->get(AdminModule::FORM_MAPPER_SERVICE);
        self::assertInstanceOf(SchemaFormMapper::class, $siteMapper);
        self::assertInstanceOf(SchemaFormMapper::class, $adminMapper);
        self::assertNotSame($siteMapper, $adminMapper);

        $siteViewBuilder = $container->get(FormViewBuilder::class);
        $adminViewBuilder = $container->get(AdminModule::FORM_VIEW_BUILDER_SERVICE);
        self::assertInstanceOf(FormViewBuilder::class, $siteViewBuilder);
        self::assertInstanceOf(FormViewBuilder::class, $adminViewBuilder);
        self::assertNotSame($siteViewBuilder, $adminViewBuilder);

        $operationBus = $container->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $operationBus);

        $initialTheme = $container->get(AdminThemeInterface::class);
        self::assertInstanceOf(DefaultAdminTheme::class, $initialTheme);
        self::assertSame('default', $initialTheme->id());

        $adminActor = new AuthenticatedActor(
            id: 'usr_admin',
            type: ActorType::Human,
            scopes: ['*'],
        );

        $operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'custom_dark',
                    'brand_name' => 'Dark Editorial',
                ],
            ],
            context: new ExecutionContext($adminActor, correlationId: 'test-switch-dark'),
        ));

        $switchedTheme = $container->get(AdminThemeInterface::class);
        self::assertSame($customDarkTheme, $switchedTheme);
        self::assertSame('custom_dark', $switchedTheme->id());

        $operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'admin.settings',
                'data' => [
                    'theme' => 'default',
                    'brand_name' => 'PhrameCMS',
                ],
            ],
            context: new ExecutionContext($adminActor, correlationId: 'test-revert-default'),
        ));

        $revertedTheme = $container->get(AdminThemeInterface::class);
        self::assertInstanceOf(DefaultAdminTheme::class, $revertedTheme);
        self::assertSame('default', $revertedTheme->id());
    }

    public function testInvalidTemplateFilterProviderTagThrowsAdminException(): void
    {
        $invalidFilterModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.invalid_filter_provider';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.invalid_filter_provider.service',
                    static fn(): stdClass => new stdClass(),
                    [TemplateFilterProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $invalidFilterModule,
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(AdminModule::RENDERER_SERVICE);
            self::fail('Expected ContainerException wrapping AdminException.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertSame(
                sprintf(
                    'Service tagged "%s" must implement %s, got stdClass.',
                    TemplateFilterProviderInterface::SERVICE_TAG,
                    TemplateFilterProviderInterface::class,
                ),
                $exception->getPrevious()->getMessage(),
            );
        }
    }

    public function testInvalidAdminMenuProviderTagThrowsAdminException(): void
    {
        $invalidMenuModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.invalid_menu_provider';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'test.invalid_menu_provider.service',
                    static fn(): stdClass => new stdClass(),
                    [AdminMenuProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $invalidMenuModule,
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(AdminMenuBuilder::class);
            self::fail('Expected ContainerException wrapping AdminException.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertSame(
                sprintf(
                    'Service tagged "%s" must implement %s, got stdClass.',
                    AdminMenuProviderInterface::SERVICE_TAG,
                    AdminMenuProviderInterface::class,
                ),
                $exception->getPrevious()->getMessage(),
            );
        }
    }

    public function testResolveServiceTypeMismatchThrowsAdminException(): void
    {
        $mismatchedServiceModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.mismatched_renderer_service';
            }

            public function dependencies(): array
            {
                return [AdminModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    AdminModule::RENDERER_SERVICE,
                    static fn(): stdClass => new stdClass(),
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(),
            new FormModule(),
            new AdminModule(),
            $mismatchedServiceModule,
        ]);
        $kernel->boot();

        try {
            $kernel->container()->get(AdminResponder::class);
            self::fail('Expected ContainerException wrapping AdminException.');
        } catch (ContainerException $exception) {
            self::assertInstanceOf(AdminException::class, $exception->getPrevious());
            self::assertSame(
                sprintf(
                    'Service "%s" must be an instance of %s, got stdClass.',
                    AdminModule::RENDERER_SERVICE,
                    TemplateRendererInterface::class,
                ),
                $exception->getPrevious()->getMessage(),
            );
        }
    }
}
