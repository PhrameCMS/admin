<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Theme\Config\SiteSettingsResolver;
use PhrameCms\Theme\Config\SiteSettingsSchemaProvider;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Http\HttpRequestContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AppearanceAdminController
{
    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'saved' => 'Appearance settings saved successfully.',
        'unchanged' => 'No changes detected — appearance settings are already up to date.',
        'site_saved' => 'Public site appearance settings saved successfully.',
        'site_unchanged' => 'No changes detected — public site appearance settings are already up to date.',
    ];

    /** @var array<string, array{label: string, description: string}> */
    private const array COLOR_SCHEME_OPTIONS = [
        'light' => [
            'label' => 'Light',
            'description' => 'Always use the bright surface palette.',
        ],
        'dark' => [
            'label' => 'Dark',
            'description' => 'Always use the low-glare dark palette.',
        ],
        'auto' => [
            'label' => 'System Auto',
            'description' => 'Match your operating system light or dark preference.',
        ],
    ];

    /** @var array<string, string> */
    private const array ACCENT_LABELS = [
        'blue' => 'Blue',
        'indigo' => 'Indigo',
        'teal' => 'Teal',
        'emerald' => 'Emerald',
        'violet' => 'Violet',
        'amber' => 'Amber',
        'rose' => 'Rose',
    ];

    private string $defaultTheme;
    private string $defaultBrandName;
    private AdminThemeInterface $fallbackTheme;

    /**
     * @param ThemeRegistry<AdminThemeInterface> $themeRegistry
     * @param ThemeRegistry<SiteThemeInterface>|null $siteThemeRegistry
     */
    public function __construct(
        private OperationBus $operationBus,
        private ThemeRegistry $themeRegistry,
        private AdminResponderInterface $responder,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        string $defaultTheme = DefaultAdminTheme::ID,
        string $defaultBrandName = AdminResponder::DEFAULT_BRAND_NAME,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
        private ?ThemeRegistry $siteThemeRegistry = null,
        private ?SiteSettingsResolver $siteSettingsResolver = null,
        ?AdminThemeInterface $fallbackTheme = null,
    ) {
        $trimmedTheme = trim($defaultTheme);
        $this->defaultTheme = $trimmedTheme !== '' ? $trimmedTheme : DefaultAdminTheme::ID;

        $trimmedBrand = trim($defaultBrandName);
        $this->defaultBrandName = $trimmedBrand !== '' ? $trimmedBrand : AdminResponder::DEFAULT_BRAND_NAME;

        $this->fallbackTheme = $fallbackTheme ?? new DefaultAdminTheme();
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-appearance-index')->toExecutionContext();
        $query = $request->getQueryParams();

        return $this->renderAppearancePage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query),
        );
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $requestContext = HttpRequestContext::fromRequest($request, 'admin-appearance-update');
        $context = $requestContext->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $theme = RequestHelper::stringParam($form, 'theme');
        $brandName = RequestHelper::stringParam($form, 'brand_name');
        $colorScheme = array_key_exists('color_scheme', $form)
            ? RequestHelper::stringParam($form, 'color_scheme')
            : AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME;
        $accent = array_key_exists('accent', $form)
            ? RequestHelper::stringParam($form, 'accent')
            : AdminSettingsSchemaProvider::DEFAULT_ACCENT;
        $reason = RequestHelper::stringParam($form, 'reason');

        $submittedValues = [
            'theme' => $theme,
            'brand_name' => $brandName,
            'color_scheme' => $colorScheme,
            'accent' => $accent,
            'reason' => $reason,
        ];

        try {
            $this->assertCanWriteConfig($context->actor, AdminSettingsSchemaProvider::CONFIG_NAME);
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        }

        if (!$this->themeRegistry->has($theme)) {
            $errorMessage = $theme === ''
                ? 'Please select an installed admin theme.'
                : sprintf('Unknown admin theme "%s". Please select an installed theme.', $theme);

            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                formErrors: [$errorMessage],
                submittedValues: $submittedValues,
                status: 422,
                enforceReadPermission: false,
            );
        }

        $input = [
            'name' => AdminSettingsSchemaProvider::CONFIG_NAME,
            'data' => [
                'theme' => $theme,
                'brand_name' => $brandName,
                'color_scheme' => $colorScheme,
                'accent' => $accent,
            ],
        ];
        if ($reason !== '') {
            $input['reason'] = $reason;
        }

        $executionContext = $requestContext->toExecutionContext(dryRun: $dryRun);

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.set',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
                submittedValues: $submittedValues,
                status: 422,
                enforceReadPermission: false,
            );
        } catch (ConfigValidationException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                formErrors: self::extractConfigValidationMessages($exception),
                submittedValues: $submittedValues,
                status: 422,
                enforceReadPermission: false,
            );
        } catch (ConfigException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                submittedValues: $submittedValues,
                status: 422,
                enforceReadPermission: false,
            );
        }

        if ($dryRun) {
            $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];
            $changed = ($result->data['changed'] ?? false) === true;

            $confirmFields = [
                ['name' => 'theme', 'value' => $theme],
                ['name' => 'brand_name', 'value' => $brandName],
                ['name' => 'color_scheme', 'value' => $colorScheme],
                ['name' => 'accent', 'value' => $accent],
            ];
            if ($reason !== '') {
                $confirmFields[] = ['name' => 'reason', 'value' => $reason];
            }

            $preview = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: 'Dry-Run Preview — Update Appearance Settings',
                isDryRun: true,
                summary: $changed
                    ? 'Proposed changes to admin.settings validated successfully. Review the diff below before applying live.'
                    : 'No changes relative to currently stored admin.settings configuration.',
                confirmAction: '/admin/appearance',
                confirmLabel: 'Apply Appearance Settings Live',
                confirmFields: $confirmFields,
            );

            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                submittedValues: $submittedValues,
                status: 200,
                enforceReadPermission: false,
            );
        }

        $changed = ($result->data['changed'] ?? false) === true;

        return $this->responder->redirect(
            $changed ? '/admin/appearance?status=saved' : '/admin/appearance?status=unchanged',
        );
    }

    public function updateSite(ServerRequestInterface $request): ResponseInterface
    {
        $requestContext = HttpRequestContext::fromRequest($request, 'admin-appearance-site-update');
        $context = $requestContext->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $theme = RequestHelper::stringParam($form, 'theme');
        $siteName = RequestHelper::stringParam($form, 'site_name');
        $reason = RequestHelper::stringParam($form, 'reason');

        $submittedSiteValues = [
            'theme' => $theme,
            'site_name' => $siteName,
            'reason' => $reason,
        ];

        try {
            $this->assertCanWriteConfig($context->actor, SiteSettingsSchemaProvider::CONFIG_NAME);
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        }

        if ($this->siteThemeRegistry === null || $this->siteThemeRegistry->isEmpty()) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                formErrors: ['No public site themes are installed.'],
                status: 422,
                enforceReadPermission: false,
            );
        }

        if ($theme !== '' && !$this->siteThemeRegistry->has($theme)) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                siteFormErrors: [sprintf('Unknown site theme "%s". Please select an installed site theme.', $theme)],
                submittedSiteValues: $submittedSiteValues,
                status: 422,
                enforceReadPermission: false,
            );
        }

        $input = [
            'name' => SiteSettingsSchemaProvider::CONFIG_NAME,
            'data' => [
                'theme' => $theme !== '' ? $theme : null,
                'site_name' => $siteName,
            ],
        ];
        if ($reason !== '') {
            $input['reason'] = $reason;
        }

        $executionContext = $requestContext->toExecutionContext(dryRun: $dryRun);

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.set',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                siteFormErrors: RequestHelper::extractValidationMessages($exception),
                submittedSiteValues: $submittedSiteValues,
                status: 422,
                enforceReadPermission: false,
            );
        } catch (ConfigValidationException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                siteFormErrors: self::extractConfigValidationMessages($exception),
                submittedSiteValues: $submittedSiteValues,
                status: 422,
                enforceReadPermission: false,
            );
        } catch (ConfigException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                siteFormErrors: [$exception->getMessage()],
                submittedSiteValues: $submittedSiteValues,
                status: 422,
                enforceReadPermission: false,
            );
        }

        if ($dryRun) {
            $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];
            $changed = ($result->data['changed'] ?? false) === true;

            $confirmFields = [
                ['name' => 'theme', 'value' => $theme],
                ['name' => 'site_name', 'value' => $siteName],
            ];
            if ($reason !== '') {
                $confirmFields[] = ['name' => 'reason', 'value' => $reason];
            }

            $preview = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: 'Dry-Run Preview — Update Public Site Appearance Settings',
                isDryRun: true,
                summary: $changed
                    ? 'Proposed changes to site.settings validated successfully. Review the diff below before applying live.'
                    : 'No changes relative to currently stored site.settings configuration.',
                confirmAction: '/admin/appearance/site',
                confirmLabel: 'Apply Public Site Settings Live',
                confirmFields: $confirmFields,
            );

            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                siteDryRunPreview: $preview,
                submittedSiteValues: $submittedSiteValues,
                status: 200,
                enforceReadPermission: false,
            );
        }

        $changed = ($result->data['changed'] ?? false) === true;

        return $this->responder->redirect(
            $changed ? '/admin/appearance?status=site_saved' : '/admin/appearance?status=site_unchanged',
        );
    }

    /**
     * @param list<string> $formErrors
     * @param array<string, mixed>|null $dryRunPreview
     * @param array{theme: string, brand_name: string, color_scheme: string, accent: string, reason: string}|null $submittedValues
     * @param list<string> $siteFormErrors
     * @param array<string, mixed>|null $siteDryRunPreview
     * @param array{theme: string, site_name: string, reason: string}|null $submittedSiteValues
     */
    private function renderAppearancePage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        ?array $dryRunPreview = null,
        ?array $submittedValues = null,
        array $siteFormErrors = [],
        ?array $siteDryRunPreview = null,
        ?array $submittedSiteValues = null,
        int $status = 200,
        bool $enforceReadPermission = true,
    ): ResponseInterface {
        $hasStoredConfig = false;
        $storedData = [];
        $configHash = null;

        try {
            $configResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => AdminSettingsSchemaProvider::CONFIG_NAME],
                context: $context,
            ));

            if (($configResult->data['exists'] ?? false) === true && is_array($configResult->data['data'] ?? null)) {
                $hasStoredConfig = true;
                $storedData = $configResult->data['data'];
            }

            $configHash = is_string($configResult->data['hash'] ?? null)
                ? $configResult->data['hash']
                : null;
        } catch (AuthorizationException $exception) {
            if ($enforceReadPermission) {
                return $this->responder->forbidden($request, $exception->getMessage());
            }
        }

        $configuredThemeId = is_string($storedData['theme'] ?? null) && trim($storedData['theme']) !== ''
            ? trim($storedData['theme'])
            : $this->defaultTheme;
        $configuredBrandName = is_string($storedData['brand_name'] ?? null) && trim($storedData['brand_name']) !== ''
            ? trim($storedData['brand_name'])
            : $this->defaultBrandName;
        $configuredColorScheme = AdminSettingsSchemaProvider::normalizeColorScheme(
            $storedData['color_scheme'] ?? null,
            AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        );
        $configuredAccent = AdminSettingsSchemaProvider::normalizeAccent(
            $storedData['accent'] ?? null,
            AdminSettingsSchemaProvider::DEFAULT_ACCENT,
        );

        $activeTheme = $this->themeRegistry->resolveOrDefault($configuredThemeId, $this->fallbackTheme);
        $activeThemeId = $activeTheme->id();

        $formValues = $submittedValues ?? [
            'theme' => $activeThemeId,
            'brand_name' => $configuredBrandName,
            'color_scheme' => $configuredColorScheme,
            'accent' => $configuredAccent,
            'reason' => '',
        ];

        $themes = [];
        foreach ($this->themeRegistry->all() as $registeredTheme) {
            $themes[] = [
                'id' => $registeredTheme->id(),
                'label' => $registeredTheme->label(),
                'stylesheets' => $registeredTheme->stylesheets(),
                'scripts' => $registeredTheme->scripts(),
                'is_active' => $registeredTheme->id() === $activeThemeId,
            ];
        }

        $colorSchemeOptions = [];
        foreach (self::COLOR_SCHEME_OPTIONS as $id => $meta) {
            $colorSchemeOptions[] = [
                'id' => $id,
                'label' => $meta['label'],
                'description' => $meta['description'],
            ];
        }

        $accentOptions = [];
        foreach (AdminSettingsSchemaProvider::ACCENTS as $accentId) {
            $accentOptions[] = [
                'id' => $accentId,
                'label' => self::ACCENT_LABELS[$accentId],
            ];
        }

        $siteAppearance = $this->buildSiteAppearanceContext(
            context: $context,
            siteFormErrors: $siteFormErrors,
            siteDryRunPreview: $siteDryRunPreview,
            submittedSiteValues: $submittedSiteValues,
        );

        return $this->responder->renderPage(
            request: $request,
            template: 'appearance/index.html.twig',
            pageTitle: 'Appearance',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'form_values' => $formValues,
                'active_theme' => [
                    'id' => $activeTheme->id(),
                    'label' => $activeTheme->label(),
                ],
                'current_brand_name' => $configuredBrandName,
                'current_color_scheme' => $configuredColorScheme,
                'current_color_scheme_label' => self::COLOR_SCHEME_OPTIONS[$configuredColorScheme]['label'] ?? ucfirst($configuredColorScheme),
                'current_accent' => $configuredAccent,
                'current_accent_label' => self::ACCENT_LABELS[$configuredAccent] ?? ucfirst($configuredAccent),
                'color_scheme_options' => $colorSchemeOptions,
                'accent_options' => $accentOptions,
                'has_stored_config' => $hasStoredConfig,
                'config_hash' => $configHash,
                'themes' => $themes,
                'site_appearance' => $siteAppearance,
            ],
            status: $status,
        );
    }

    /**
     * Builds optional Public Site Theme view context when at least one {@see SiteThemeInterface}
     * is installed; returns null on headless sites so no site theme UI is rendered.
     *
     * @param list<string> $siteFormErrors
     * @param array<string, mixed>|null $siteDryRunPreview
     * @param array{theme: string, site_name: string, reason: string}|null $submittedSiteValues
     *
     * @return array<string, mixed>|null
     */
    private function buildSiteAppearanceContext(
        ExecutionContext $context,
        array $siteFormErrors,
        ?array $siteDryRunPreview,
        ?array $submittedSiteValues,
    ): ?array {
        if ($this->siteThemeRegistry === null || $this->siteThemeRegistry->isEmpty()) {
            return null;
        }

        $hasStoredSiteConfig = false;
        $storedSiteData = [];
        $siteConfigHash = null;

        try {
            $siteConfigResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => SiteSettingsSchemaProvider::CONFIG_NAME],
                context: $context,
            ));

            if (($siteConfigResult->data['exists'] ?? false) === true && is_array($siteConfigResult->data['data'] ?? null)) {
                $hasStoredSiteConfig = true;
                $storedSiteData = $siteConfigResult->data['data'];
            }

            $siteConfigHash = is_string($siteConfigResult->data['hash'] ?? null)
                ? $siteConfigResult->data['hash']
                : null;
        } catch (AuthorizationException) {
            // Fall back to resolved defaults when the actor cannot read site.settings directly.
        }

        $fallbackSiteSettings = $this->siteSettingsResolver?->settings();

        $configuredSiteThemeId = is_string($storedSiteData['theme'] ?? null) && trim($storedSiteData['theme']) !== ''
            ? trim($storedSiteData['theme'])
            : ($hasStoredSiteConfig ? null : $fallbackSiteSettings?->theme);

        $configuredSiteName = is_string($storedSiteData['site_name'] ?? null) && trim($storedSiteData['site_name']) !== ''
            ? trim($storedSiteData['site_name'])
            : ($fallbackSiteSettings !== null ? $fallbackSiteSettings->siteName : ThemeModule::DEFAULT_SITE_NAME);

        $activeSiteTheme = $this->siteThemeRegistry->resolve($configuredSiteThemeId);
        $activeSiteThemeId = $activeSiteTheme?->id();

        $siteThemes = [];
        foreach ($this->siteThemeRegistry->all() as $registeredTheme) {
            $siteThemes[] = [
                'id' => $registeredTheme->id(),
                'label' => $registeredTheme->label(),
                'stylesheets' => $registeredTheme->stylesheets(),
                'scripts' => $registeredTheme->scripts(),
                'is_active' => $registeredTheme->id() === $activeSiteThemeId,
            ];
        }

        $siteFormValues = $submittedSiteValues ?? [
            'theme' => $activeSiteThemeId ?? '',
            'site_name' => $configuredSiteName,
            'reason' => '',
        ];

        return [
            'has_stored_config' => $hasStoredSiteConfig,
            'config_hash' => $siteConfigHash,
            'active_theme' => $activeSiteTheme !== null ? [
                'id' => $activeSiteTheme->id(),
                'label' => $activeSiteTheme->label(),
            ] : null,
            'current_site_name' => $configuredSiteName,
            'form_values' => $siteFormValues,
            'form_errors' => $siteFormErrors,
            'dry_run_preview' => $siteDryRunPreview,
            'themes' => $siteThemes,
        ];
    }

    private function assertCanWriteConfig(ActorInterface $actor, string $configName): void
    {
        if ($this->policyEnforcer === null) {
            return;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: 'config.set',
                requiredPermissions: ['config.write'],
            );

            return;
        } catch (AuthorizationException) {
            // Fall through to check the config-name-scoped permission.
        }

        $this->policyEnforcer->assertAllowed(
            actor: $actor,
            operation: 'config.set',
            requiredPermissions: ['config.' . $configName . '.write'],
        );
    }

    /**
     * @return list<string>
     */
    private static function extractConfigValidationMessages(ConfigValidationException $exception): array
    {
        $messages = [];
        foreach ($exception->validationResult()->errors as $error) {
            $messages[] = $error->path !== ''
                ? sprintf('%s: %s', $error->path, $error->message)
                : $error->message;
        }

        if ($messages === []) {
            $messages[] = $exception->getMessage();
        }

        return $messages;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function resolveStatusNotice(array $query): ?string
    {
        $status = $query['status'] ?? null;
        if (!is_string($status)) {
            return null;
        }

        return self::STATUS_NOTICES[$status] ?? null;
    }
}
