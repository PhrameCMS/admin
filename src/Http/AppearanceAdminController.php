<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Exception\AdminException;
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
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AppearanceAdminController
{
    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'saved' => 'Appearance settings saved successfully.',
        'unchanged' => 'No changes detected — appearance settings are already up to date.',
    ];

    private string $defaultTheme;
    private string $defaultBrandName;

    public function __construct(
        private OperationBus $operationBus,
        private AdminThemeRegistry $themeRegistry,
        private AdminResponder $responder,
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
        $context = $this->createExecutionContext($request, 'admin-appearance-index');
        $query = $request->getQueryParams();

        return $this->renderAppearancePage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query),
        );
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-appearance-update');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $theme = self::stringParam($form, 'theme');
        $brandName = self::stringParam($form, 'brand_name');
        $reason = self::stringParam($form, 'reason');

        $submittedValues = [
            'theme' => $theme,
            'brand_name' => $brandName,
            'reason' => $reason,
        ];

        try {
            $this->assertCanWriteSettings($context->actor);
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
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
            ],
        ];
        if ($reason !== '') {
            $input['reason'] = $reason;
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.set',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAppearancePage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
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
     * @param array{theme: string, brand_name: string, reason: string}|null $submittedValues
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
                return $this->renderForbidden($request, $exception->getMessage());
            }
        }

        $configuredThemeId = is_string($storedData['theme'] ?? null) && trim($storedData['theme']) !== ''
            ? trim($storedData['theme'])
            : $this->defaultTheme;
        $configuredBrandName = is_string($storedData['brand_name'] ?? null) && trim($storedData['brand_name']) !== ''
            ? trim($storedData['brand_name'])
            : $this->defaultBrandName;

        $activeTheme = $this->themeRegistry->resolve($configuredThemeId);
        $activeThemeId = $activeTheme->id();

        $formValues = $submittedValues ?? [
            'theme' => $activeThemeId,
            'brand_name' => $configuredBrandName,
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

    private function renderForbidden(ServerRequestInterface $request, string $message): ResponseInterface
    {
        return $this->responder->error(
            request: $request,
            status: 403,
            title: 'Permission Denied',
            message: $message !== '' ? $message : 'You do not have permission to perform this action.',
        );
    }

    private function createExecutionContext(ServerRequestInterface $request, string $defaultCorrelationId): ExecutionContext
    {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        if (!$actorAttr instanceof ActorInterface) {
            throw new AdminException('Authenticated actor is required to access appearance settings.');
        }

        $correlationAttr = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
        $correlationId = is_string($correlationAttr) && $correlationAttr !== ''
            ? $correlationAttr
            : $defaultCorrelationId;

        return new ExecutionContext(
            actor: $actorAttr,
            correlationId: $correlationId,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function extractFormData(ServerRequestInterface $request): array
    {
        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && $parsedBody !== []) {
            return $parsedBody;
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            $rawBody = (string) $request->getBody();
            if ($rawBody !== '') {
                $decoded = [];
                parse_str($rawBody, $decoded);

                return $decoded;
            }
        }

        return is_array($parsedBody) ? $parsedBody : [];
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function stringParam(array $form, string $key): string
    {
        $value = $form[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private static function isTruthyFlag(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function extractValidationMessages(ValidationException $exception): array
    {
        $messages = [];
        foreach ($exception->errors() as $error) {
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
