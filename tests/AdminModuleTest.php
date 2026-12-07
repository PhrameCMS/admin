<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;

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
            new AdminModule(),
            $customThemeModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $responder = $container->get(AdminResponderInterface::class);
        self::assertInstanceOf(AdminResponder::class, $responder);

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
}
