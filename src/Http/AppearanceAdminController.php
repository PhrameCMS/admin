<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Theme\AdminThemeRegistry;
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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AppearanceAdminController
{
    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'saved' => 'Appearance settings saved successfully.',
        'unchanged' => 'No changes detected — appearance settings are already up to date.',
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

    public function __construct(
        private OperationBus $operationBus,
        private AdminThemeRegistry $themeRegistry,
        private AdminResponderInterface $responder,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        string $defaultTheme = DefaultAdminTheme::ID,
        string $defaultBrandName = AdminResponder::DEFAULT_BRAND_NAME,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {
        $trimmedTheme = trim($defaultTheme);
        $this->defaultTheme = $trimmedTheme !== '' ? $trimmedTheme : DefaultAdminTheme::ID;

        $trimmedBrand = trim($defaultBrandName);
        $this->defaultBrandName = $trimmedBrand !== '' ? $trimmedBrand : AdminResponder::DEFAULT_BRAND_NAME;
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = AdminRequestContext::fromRequest($request, 'admin-appearance-index')->toExecutionContext();
        $query = $request->getQueryParams();

        return $this->renderAppearancePage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query),
        );
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $requestContext = AdminRequestContext::fromRequest($request, 'admin-appearance-update');
        $context = $requestContext->toExecutionContext();
        $form = AdminRequestHelper::extractFormData($request);
        $dryRun = AdminRequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $theme = AdminRequestHelper::stringParam($form, 'theme');
        $brandName = AdminRequestHelper::stringParam($form, 'brand_name');
        $colorScheme = array_key_exists('color_scheme', $form)
            ? AdminRequestHelper::stringParam($form, 'color_scheme')
            : AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME;
        $accent = array_key_exists('accent', $form)
            ? AdminRequestHelper::stringParam($form, 'accent')
            : AdminSettingsSchemaProvider::DEFAULT_ACCENT;
        $reason = AdminRequestHelper::stringParam($form, 'reason');

        $submittedValues = [
            'theme' => $theme,
            'brand_name' => $brandName,
            'color_scheme' => $colorScheme,
            'accent' => $accent,
            'reason' => $reason,
        ];

        try {
            $this->assertCanWriteSettings($context->actor);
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
                formErrors: AdminRequestHelper::extractValidationMessages($exception),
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

    /**
     * @param list<string> $formErrors
     * @param array<string, mixed>|null $dryRunPreview
     * @param array{theme: string, brand_name: string, color_scheme: string, accent: string, reason: string}|null $submittedValues
     */
    private function renderAppearancePage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        ?array $dryRunPreview = null,
        ?array $submittedValues = null,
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
        $configuredColorScheme = self::normalizeStoredEnum(
            $storedData['color_scheme'] ?? null,
            AdminSettingsSchemaProvider::COLOR_SCHEMES,
            AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        );
        $configuredAccent = self::normalizeStoredEnum(
            $storedData['accent'] ?? null,
            AdminSettingsSchemaProvider::ACCENTS,
            AdminSettingsSchemaProvider::DEFAULT_ACCENT,
        );

        $activeTheme = $this->themeRegistry->resolve($configuredThemeId);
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
            ],
            status: $status,
        );
    }

    private function assertCanWriteSettings(ActorInterface $actor): void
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
            requiredPermissions: ['config.' . AdminSettingsSchemaProvider::CONFIG_NAME . '.write'],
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

    /**
     * @param list<string> $allowed
     */
    private static function normalizeStoredEnum(mixed $value, array $allowed, string $fallback): string
    {
        if (!is_string($value)) {
            return $fallback;
        }

        $trimmed = trim($value);

        return in_array($trimmed, $allowed, true) ? $trimmed : $fallback;
    }
}
