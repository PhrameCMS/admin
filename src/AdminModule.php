<?php

declare(strict_types=1);

namespace PhrameCms\Admin;

use PhrameCms\Admin\Asset\FormAdminAssetProvider;
use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Admin\Http\AccessAdminController;
use PhrameCms\Admin\Http\AccessControlCatalog;
use PhrameCms\Admin\Http\AdminLoggingMiddleware;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware;
use PhrameCms\Admin\Http\AgentTokenAdminController;
use PhrameCms\Admin\Http\AppearanceAdminController;
use PhrameCms\Admin\Http\AssetController;
use PhrameCms\Admin\Http\AuditAdminController;
use PhrameCms\Admin\Http\AuthController;
use PhrameCms\Admin\Http\ConfigAdminController;
use PhrameCms\Admin\Http\ContentAdminController;
use PhrameCms\Admin\Http\DashboardController;
use PhrameCms\Admin\Http\DiffViewBuilder;
use PhrameCms\Admin\Http\LoginCsrfFailureResponder;
use PhrameCms\Admin\Http\ProposalAdminController;
use PhrameCms\Admin\Http\RoleAccessAdminController;
use PhrameCms\Admin\Http\SchemaAdminController;
use PhrameCms\Admin\Http\UserAccessAdminController;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Admin\Navigation\CoreAdminMenuProvider;
use PhrameCms\Admin\Routing\AdminRouteProvider;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Admin\Theme\FormAdminTemplateNamespaceProvider;
use PhrameCms\Admin\View\AdminPresenterFilterProvider;
use PhrameCms\Admin\Widget\AdminJsonFieldWidget;
use PhrameCms\Admin\Widget\AdminMarkdownFieldWidget;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Contract\FieldTypeRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Url\EntityUrlResolver;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\EntityReferenceOptionResolver;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Bridge\TwigTemplateRenderer;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Http\StaticAssetResponder;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Http\SessionAuthMiddleware;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Security\ActorLabelResolver;
use PhrameCms\User\Security\SessionManager;
use PhrameCms\User\UserModule;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class AdminModule implements ModuleInterface
{
    public const string NAME = 'phrame.admin';
    public const string SESSION_AUTH_MIDDLEWARE_SERVICE = 'phrame.admin.session_auth_middleware';
    public const string LOGIN_CSRF_MIDDLEWARE_SERVICE = 'phrame.admin.login_csrf_middleware';
    public const string THEME_REGISTRY_SERVICE = 'phrame.admin.theme_registry';
    public const string ASSET_REGISTRY_SERVICE = 'phrame.admin.asset_registry';
    public const string RENDERER_SERVICE = 'phrame.admin.template_renderer';
    public const string FORM_MAPPER_SERVICE = 'phrame.admin.form_mapper';
    public const string FORM_VIEW_BUILDER_SERVICE = 'phrame.admin.form_view_builder';

    /**
     * @param list<string> $templateOverridePaths
     */
    public function __construct(
        private ?string $templatesDir = null,
        private ?string $cacheDir = null,
        private ?string $assetsDir = null,
        private bool $debug = false,
        private ?bool $secureCookie = null,
        private int $sessionTtlSeconds = SessionManager::DEFAULT_TTL_SECONDS,
        private array $templateOverridePaths = [],
        private ?string $assetsOverrideDir = null,
        private string $activeTheme = DefaultAdminTheme::ID,
        private string $brandName = AdminResponder::DEFAULT_BRAND_NAME,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [
            RoutingModule::NAME,
            UserModule::NAME,
            EntityModule::NAME,
            ConfigModule::NAME,
            ThemeModule::NAME,
            FormModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $templatesDir = $this->templatesDir;
        $cacheDir = $this->cacheDir;
        $assetsDir = $this->assetsDir;
        $debug = $this->debug;
        $secureCookie = $this->secureCookie;
        $sessionTtlSeconds = $this->sessionTtlSeconds;
        $templateOverridePaths = $this->templateOverridePaths;
        $assetsOverrideDir = $this->assetsOverrideDir;
        $activeTheme = $this->activeTheme;
        $brandName = $this->brandName;

        $builder->singleton(
            AdminSettingsSchemaProvider::class,
            static fn(): AdminSettingsSchemaProvider => new AdminSettingsSchemaProvider(),
            [ConfigSchemaProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            AdminPresenterFilterProvider::class,
            static fn(): AdminPresenterFilterProvider => new AdminPresenterFilterProvider(),
            [TemplateFilterProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            FormAdminTemplateNamespaceProvider::class,
            static fn(): FormAdminTemplateNamespaceProvider => new FormAdminTemplateNamespaceProvider(),
            [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            FormAdminAssetProvider::class,
            static fn(): FormAdminAssetProvider => new FormAdminAssetProvider(),
            [AdminAssetProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            AdminMarkdownFieldWidget::class,
            static fn(): AdminMarkdownFieldWidget => new AdminMarkdownFieldWidget(),
        );
        $builder->tag(AdminMarkdownFieldWidget::class, FieldFormWidgetInterface::SERVICE_TAG, priority: -100);

        $builder->singleton(
            AdminJsonFieldWidget::class,
            static fn(): AdminJsonFieldWidget => new AdminJsonFieldWidget(),
        );
        $builder->tag(AdminJsonFieldWidget::class, FieldFormWidgetInterface::SERVICE_TAG, priority: -100);

        $builder->singleton(
            DefaultAdminTheme::class,
            static fn(): DefaultAdminTheme => new DefaultAdminTheme(
                templatesDir: $templatesDir,
                assetsDir: $assetsDir,
            ),
            [AdminThemeInterface::SERVICE_TAG],
        );

        $builder->singleton(
            self::THEME_REGISTRY_SERVICE,
            static function (ContainerInterface $container): ThemeRegistry {
                $themes = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(AdminThemeInterface::SERVICE_TAG) as $theme) {
                        if (!$theme instanceof AdminThemeInterface) {
                            throw new AdminException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                AdminThemeInterface::SERVICE_TAG,
                                AdminThemeInterface::class,
                                get_debug_type($theme),
                            ));
                        }

                        $themes[] = $theme;
                    }
                }

                return new ThemeRegistry(
                    themes: $themes,
                    fallbackTheme: self::resolveTyped($container, DefaultAdminTheme::class),
                );
            },
        );

        $builder->singleton(
            AdminSettingsResolver::class,
            static function (ContainerInterface $container) use ($activeTheme, $brandName): AdminSettingsResolver {
                /** @var ThemeRegistry<AdminThemeInterface> $themeRegistry */
                $themeRegistry = self::resolveService($container, self::THEME_REGISTRY_SERVICE, ThemeRegistry::class);

                return new AdminSettingsResolver(
                    themeRegistry: $themeRegistry,
                    configStorage: $container->has(ConfigStorageInterface::class)
                        ? self::resolveTyped($container, ConfigStorageInterface::class)
                        : null,
                    defaultTheme: $activeTheme,
                    defaultBrandName: $brandName,
                    fallbackTheme: self::resolveTyped($container, DefaultAdminTheme::class),
                );
            },
        );

        $builder->factory(
            AdminThemeInterface::class,
            static fn(ContainerInterface $container): AdminThemeInterface => self::resolveTyped($container, AdminSettingsResolver::class)->activeTheme(),
        );

        $builder->singleton(
            self::RENDERER_SERVICE,
            static function (ContainerInterface $container) use (
                $templateOverridePaths,
                $templatesDir,
                $cacheDir,
                $debug,
            ): TwigTemplateRenderer {
                $namespaceProviders = [];
                $filterProviders = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(AdminTemplateNamespaceProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof AdminTemplateNamespaceProviderInterface) {
                            throw new AdminException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                AdminTemplateNamespaceProviderInterface::SERVICE_TAG,
                                AdminTemplateNamespaceProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $namespaceProviders[] = $provider;
                    }

                    foreach ($container->tagged(TemplateFilterProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof TemplateFilterProviderInterface) {
                            throw new AdminException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                TemplateFilterProviderInterface::SERVICE_TAG,
                                TemplateFilterProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $filterProviders[] = $provider;
                    }
                }

                $settingsResolver = self::resolveTyped($container, AdminSettingsResolver::class);

                return new TwigTemplateRenderer(
                    cacheDir: $cacheDir,
                    debug: $debug,
                    baseTemplatesDir: $templatesDir ?? dirname(__DIR__) . '/templates',
                    baseNamespace: 'admin_base',
                    scope: FormModule::ADMIN_SCOPE,
                    activeThemePathsResolver: static fn(): array => $settingsResolver->activeTheme()->templatePaths(),
                    namespaceProviders: $namespaceProviders,
                    projectOverridePaths: $templateOverridePaths,
                    filterProviders: $filterProviders,
                );
            },
        );

        $builder->singleton(
            self::FORM_MAPPER_SERVICE,
            static fn(ContainerInterface $container): SchemaFormMapper => new SchemaFormMapper(
                widgets: self::resolveFieldWidgets($container),
                defaultScope: FormModule::ADMIN_SCOPE,
            ),
        );

        $builder->singleton(
            AdminSecurityHeadersMiddleware::class,
            static fn(): AdminSecurityHeadersMiddleware => new AdminSecurityHeadersMiddleware(),
        );
        $builder->tag(AdminSecurityHeadersMiddleware::class, HttpKernel::MIDDLEWARE_TAG, priority: 200);

        $builder->singleton(
            AdminLoggingMiddleware::class,
            static fn(ContainerInterface $container): AdminLoggingMiddleware => new AdminLoggingMiddleware(
                loggerFactory: $container->has(LoggerChannelFactoryInterface::class)
                    ? self::resolveTyped($container, LoggerChannelFactoryInterface::class)
                    : null,
            ),
            [HttpKernel::MIDDLEWARE_TAG],
        );

        $builder->singleton(
            self::SESSION_AUTH_MIDDLEWARE_SERVICE,
            static fn(ContainerInterface $container): SessionAuthMiddleware => new SessionAuthMiddleware(
                authenticator: self::resolveTyped($container, SessionAuthenticatorInterface::class),
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class),
                loginPath: AuthController::DEFAULT_LOGIN_PATH,
                cookieName: SessionCookie::DEFAULT_NAME,
                cookiePath: AuthController::DEFAULT_COOKIE_PATH,
                secureCookie: $secureCookie,
            ),
        );

        $builder->singleton(
            LoginCsrfFailureResponder::class,
            static fn(ContainerInterface $container): LoginCsrfFailureResponder => new LoginCsrfFailureResponder(
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class),
                loginPath: AuthController::DEFAULT_LOGIN_PATH,
            ),
        );

        $builder->singleton(
            self::LOGIN_CSRF_MIDDLEWARE_SERVICE,
            static fn(ContainerInterface $container): CsrfMiddleware => new CsrfMiddleware(
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class),
                cookiePath: AuthController::DEFAULT_COOKIE_PATH,
                secureCookie: $secureCookie,
                failureResponder: self::resolveTyped($container, LoginCsrfFailureResponder::class),
            ),
        );

        $builder->singleton(
            CoreAdminMenuProvider::class,
            static fn(ContainerInterface $container): CoreAdminMenuProvider => new CoreAdminMenuProvider(
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
                operationBus: $container->has(OperationBus::class)
                    ? self::resolveTyped($container, OperationBus::class)
                    : null,
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
            ),
            [AdminMenuProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            AdminMenuBuilder::class,
            static function (ContainerInterface $container): AdminMenuBuilder {
                $providers = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(AdminMenuProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof AdminMenuProviderInterface) {
                            throw new AdminException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                AdminMenuProviderInterface::SERVICE_TAG,
                                AdminMenuProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $providers[] = $provider;
                    }
                }

                return new AdminMenuBuilder(
                    providers: $providers,
                    policyEnforcer: self::resolveTyped($container, PolicyEnforcerInterface::class),
                );
            },
        );

        $builder->singleton(
            self::ASSET_REGISTRY_SERVICE,
            static function (ContainerInterface $container): AssetRegistry {
                $providers = [];

                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(AdminAssetProviderInterface::SERVICE_TAG) as $provider) {
                        if (!$provider instanceof AdminAssetProviderInterface) {
                            throw new AdminException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                AdminAssetProviderInterface::SERVICE_TAG,
                                AdminAssetProviderInterface::class,
                                get_debug_type($provider),
                            ));
                        }

                        $providers[] = $provider;
                    }
                }

                return new AssetRegistry($providers);
            },
        );

        $builder->singleton(
            AdminResponder::class,
            static function (ContainerInterface $container) use ($brandName): AdminResponder {
                /** @var ThemeRegistry<SiteThemeInterface>|null $siteThemeRegistry */
                $siteThemeRegistry = $container->has(ThemeModule::SITE_THEME_REGISTRY_SERVICE)
                    ? self::resolveService($container, ThemeModule::SITE_THEME_REGISTRY_SERVICE, ThemeRegistry::class)
                    : null;

                return new AdminResponder(
                    renderer: self::resolveService($container, self::RENDERER_SERVICE, TemplateRendererInterface::class),
                    responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class),
                    streamFactory: self::resolveTyped($container, StreamFactoryInterface::class),
                    menuBuilder: self::resolveTyped($container, AdminMenuBuilder::class),
                    theme: self::resolveTyped($container, DefaultAdminTheme::class),
                    brandName: $brandName,
                    settingsResolver: self::resolveTyped($container, AdminSettingsResolver::class),
                    actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                    assetRegistry: self::resolveService($container, self::ASSET_REGISTRY_SERVICE, AssetRegistry::class),
                    loggerFactory: $container->has(LoggerChannelFactoryInterface::class)
                        ? self::resolveTyped($container, LoggerChannelFactoryInterface::class)
                        : null,
                    siteThemeRegistry: $siteThemeRegistry,
                );
            },
        );
        $builder->alias(AdminResponderInterface::class, AdminResponder::class);

        $builder->singleton(
            AssetController::class,
            static fn(ContainerInterface $container): AssetController => new AssetController(
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class),
                assetResponder: $container->has(StaticAssetResponder::class)
                    ? self::resolveTyped($container, StaticAssetResponder::class)
                    : null,
                assetsDirectory: $assetsDir,
                fallbackThemes: [self::resolveTyped($container, DefaultAdminTheme::class)],
                overrideDirectory: $assetsOverrideDir,
                settingsResolver: self::resolveTyped($container, AdminSettingsResolver::class),
                assetRegistry: self::resolveService($container, self::ASSET_REGISTRY_SERVICE, AssetRegistry::class),
            ),
        );

        $builder->singleton(
            AuthController::class,
            static fn(ContainerInterface $container): AuthController => new AuthController(
                authenticator: self::resolveTyped($container, SessionAuthenticatorInterface::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                sessionTtlSeconds: $sessionTtlSeconds,
                cookieName: SessionCookie::DEFAULT_NAME,
                cookiePath: AuthController::DEFAULT_COOKIE_PATH,
                secureCookie: $secureCookie,
                oneTimeLoginManager: $container->has(OneTimeLoginManagerInterface::class)
                    ? self::resolveTyped($container, OneTimeLoginManagerInterface::class)
                    : null,
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
            ),
        );

        $builder->singleton(
            self::FORM_VIEW_BUILDER_SERVICE,
            static fn(ContainerInterface $container): FormViewBuilder => new FormViewBuilder(
                widgets: self::resolveFieldWidgets($container),
                defaultScope: FormModule::ADMIN_SCOPE,
            ),
        );

        $builder->singleton(
            DiffViewBuilder::class,
            static fn(): DiffViewBuilder => new DiffViewBuilder(),
        );

        $builder->singleton(
            DashboardController::class,
            static fn(ContainerInterface $container): DashboardController => new DashboardController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
                dashboardWidgets: self::resolveDashboardWidgets($container),
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
            ),
        );

        $builder->singleton(
            ContentAdminController::class,
            static fn(ContainerInterface $container): ContentAdminController => new ContentAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                schemaFormMapper: self::resolveService($container, self::FORM_MAPPER_SERVICE, SchemaFormMapper::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                formViewBuilder: self::resolveService($container, self::FORM_VIEW_BUILDER_SERVICE, FormViewBuilder::class),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                schemaRegistry: $container->has(EntitySchemaRegistryInterface::class)
                    ? self::resolveTyped($container, EntitySchemaRegistryInterface::class)
                    : null,
                referenceOptionResolver: self::resolveTyped($container, EntityReferenceOptionResolver::class),
                entityUrlResolver: $container->has(EntityUrlResolver::class)
                    ? self::resolveTyped($container, EntityUrlResolver::class)
                    : null,
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
            ),
        );

        $builder->singleton(
            SchemaAdminController::class,
            static fn(ContainerInterface $container): SchemaAdminController => new SchemaAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
                fieldTypeRegistry: self::resolveTyped($container, FieldTypeRegistryInterface::class),
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
            ),
        );

        $builder->singleton(
            ConfigAdminController::class,
            static fn(ContainerInterface $container): ConfigAdminController => new ConfigAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
            ),
        );

        $builder->singleton(
            AccessControlCatalog::class,
            static fn(ContainerInterface $container): AccessControlCatalog => new AccessControlCatalog(
                operationBus: self::resolveTyped($container, OperationBus::class),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
            ),
        );

        $builder->singleton(
            UserAccessAdminController::class,
            static fn(ContainerInterface $container): UserAccessAdminController => new UserAccessAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                catalog: self::resolveTyped($container, AccessControlCatalog::class),
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
            ),
        );

        $builder->singleton(
            RoleAccessAdminController::class,
            static fn(ContainerInterface $container): RoleAccessAdminController => new RoleAccessAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                catalog: self::resolveTyped($container, AccessControlCatalog::class),
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
            ),
        );

        $builder->singleton(
            AgentTokenAdminController::class,
            static fn(ContainerInterface $container): AgentTokenAdminController => new AgentTokenAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                catalog: self::resolveTyped($container, AccessControlCatalog::class),
                clock: $container->has(ClockInterface::class)
                    ? self::resolveTyped($container, ClockInterface::class)
                    : new SystemClock(),
            ),
        );

        $builder->singleton(
            AccessAdminController::class,
            static fn(ContainerInterface $container): AccessAdminController => new AccessAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                clock: $container->has(ClockInterface::class)
                    ? self::resolveTyped($container, ClockInterface::class)
                    : new SystemClock(),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
                userController: self::resolveTyped($container, UserAccessAdminController::class),
                roleController: self::resolveTyped($container, RoleAccessAdminController::class),
                tokenController: self::resolveTyped($container, AgentTokenAdminController::class),
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
            ),
        );

        $builder->singleton(
            AuditAdminController::class,
            static fn(ContainerInterface $container): AuditAdminController => new AuditAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
            ),
        );

        $builder->singleton(
            AppearanceAdminController::class,
            static function (ContainerInterface $container) use ($activeTheme, $brandName): AppearanceAdminController {
                /** @var ThemeRegistry<AdminThemeInterface> $adminThemeRegistry */
                $adminThemeRegistry = self::resolveService($container, self::THEME_REGISTRY_SERVICE, ThemeRegistry::class);

                /** @var ThemeRegistry<SiteThemeInterface>|null $siteThemeRegistry */
                $siteThemeRegistry = $container->has(ThemeModule::SITE_THEME_REGISTRY_SERVICE)
                    ? self::resolveService($container, ThemeModule::SITE_THEME_REGISTRY_SERVICE, ThemeRegistry::class)
                    : null;

                return new AppearanceAdminController(
                    operationBus: self::resolveTyped($container, OperationBus::class),
                    themeRegistry: $adminThemeRegistry,
                    responder: self::resolveTyped($container, AdminResponderInterface::class),
                    diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
                    defaultTheme: $activeTheme,
                    defaultBrandName: $brandName,
                    policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                        ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                        : null,
                    siteThemeRegistry: $siteThemeRegistry,
                    siteSettingsResolver: $container->has(SiteSettingsResolver::class)
                        ? self::resolveTyped($container, SiteSettingsResolver::class)
                        : null,
                    fallbackTheme: self::resolveTyped($container, DefaultAdminTheme::class),
                );
            },
        );

        $builder->singleton(
            ProposalAdminController::class,
            static fn(ContainerInterface $container): ProposalAdminController => new ProposalAdminController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, AdminResponderInterface::class),
                diffViewBuilder: self::resolveTyped($container, DiffViewBuilder::class),
                actorLabelResolver: self::resolveTyped($container, ActorLabelResolver::class),
                operationRegistry: $container->has(OperationRegistry::class)
                    ? self::resolveTyped($container, OperationRegistry::class)
                    : null,
                policyEnforcer: $container->has(PolicyEnforcerInterface::class)
                    ? self::resolveTyped($container, PolicyEnforcerInterface::class)
                    : null,
            ),
        );

        $builder->singleton(
            AdminRouteProvider::class,
            static fn(ContainerInterface $container): AdminRouteProvider => new AdminRouteProvider(
                container: $container,
                sessionAuthMiddlewareId: self::SESSION_AUTH_MIDDLEWARE_SERVICE,
                loginCsrfMiddlewareId: self::LOGIN_CSRF_MIDDLEWARE_SERVICE,
            ),
            [RouteProviderInterface::SERVICE_TAG],
        );
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @return list<AdminDashboardWidgetInterface>
     */
    private static function resolveDashboardWidgets(ContainerInterface $container): array
    {
        $widgets = [];

        if ($container instanceof TaggedContainerInterface) {
            foreach ($container->tagged(AdminDashboardWidgetInterface::SERVICE_TAG) as $widget) {
                if (!$widget instanceof AdminDashboardWidgetInterface) {
                    throw new AdminException(sprintf(
                        'Service tagged "%s" must implement %s, got %s.',
                        AdminDashboardWidgetInterface::SERVICE_TAG,
                        AdminDashboardWidgetInterface::class,
                        get_debug_type($widget),
                    ));
                }

                $widgets[] = $widget;
            }
        }

        return $widgets;
    }

    /**
     * @return list<FieldFormWidgetInterface>
     */
    private static function resolveFieldWidgets(ContainerInterface $container): array
    {
        $widgets = [];

        if ($container instanceof TaggedContainerInterface) {
            foreach ($container->tagged(FieldFormWidgetInterface::SERVICE_TAG) as $widget) {
                if (!$widget instanceof FieldFormWidgetInterface) {
                    throw new AdminException(sprintf(
                        'Service tagged "%s" must implement %s, got %s.',
                        FieldFormWidgetInterface::SERVICE_TAG,
                        FieldFormWidgetInterface::class,
                        get_debug_type($widget),
                    ));
                }

                $widgets[] = $widget;
            }
        }

        return $widgets;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTyped(ContainerInterface $container, string $type): object
    {
        return self::resolveService($container, $type, $type);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $expectedClass
     *
     * @return T
     */
    private static function resolveService(ContainerInterface $container, string $serviceId, string $expectedClass): object
    {
        $service = $container->get($serviceId);

        if (!$service instanceof $expectedClass) {
            throw new AdminException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $serviceId,
                $expectedClass,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
