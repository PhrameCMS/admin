<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\BearerAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ConfigAdminController
{
    private const int SNAPSHOT_LIMIT = 50;

    /** @var array<string, string> */
    private const array STATUS_NOTICES = [
        'exported' => 'Active configuration exported to sync storage successfully.',
        'imported' => 'Configuration imported from sync storage successfully.',
        'rolled_back' => 'Active configuration rolled back to the selected snapshot successfully.',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponder $responder,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private ?ActorLabelResolver $actorLabelResolver = null,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-config-index');
        $query = $request->getQueryParams();
        $prefix = is_string($query['prefix'] ?? null) ? trim($query['prefix']) : '';

        return $this->renderConfigPage(
            request: $request,
            context: $context,
            prefix: $prefix,
            statusNotice: self::resolveStatusNotice($query),
            enforceReadPermission: true,
        );
    }

    public function view(ServerRequestInterface $request): ResponseInterface
    {
        $name = self::routeParam($request, 'name');
        $context = $this->createExecutionContext($request, 'admin-config-view');

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => $name],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException|InvalidConfigNameException $exception) {
            return $this->responder->error($request, 400, 'Invalid Configuration Name', $exception->getMessage());
        }

        if (($result->data['exists'] ?? false) !== true || !is_array($result->data['data'] ?? null)) {
            return $this->responder->error(
                $request,
                404,
                'Configuration Not Found',
                sprintf('Configuration object "%s" does not exist.', $name),
            );
        }

        $hash = is_string($result->data['hash'] ?? null) ? $result->data['hash'] : '';
        $canonicalJson = $this->diffViewBuilder->encodeCanonicalJson($result->data['data']);

        return $this->responder->renderPage(
            request: $request,
            template: 'config/view.html.twig',
            pageTitle: 'Config: ' . $name,
            context: [
                'config_name' => $name,
                'config_hash' => $hash,
                'canonical_json' => $canonicalJson,
            ],
        );
    }

    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-config-export');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);
        $prefix = self::stringParam($form, 'prefix');
        $hasDeleteExtra = array_key_exists('delete_extra', $form);
        $deleteExtra = $hasDeleteExtra ? self::isTruthyFlag($form['delete_extra']) : true;

        $input = [
            'delete_extra' => $deleteExtra,
        ];
        if ($prefix !== '') {
            $input['prefix'] = $prefix;
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.export',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (ConfigException $exception) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($result->target === null) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                formErrors: ['No sync storage configured for export.'],
                status: 422,
            );
        }

        if ($dryRun) {
            $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];
            $count = is_int($result->data['count'] ?? null) ? $result->data['count'] : 0;

            $confirmFields = [
                ['name' => 'delete_extra', 'value' => $deleteExtra ? '1' : '0'],
            ];
            if ($prefix !== '') {
                $confirmFields[] = ['name' => 'prefix', 'value' => $prefix];
            }

            $preview = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: 'Dry-Run Preview — Export Active Configuration',
                isDryRun: true,
                summary: sprintf('Export covers %d active configuration object(s). Sync storage was not modified.', $count),
                confirmAction: '/admin/config/export',
                confirmLabel: 'Apply Export Live',
                confirmFields: $confirmFields,
            );

            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/config?status=exported');
    }

    public function import(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-config-import');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);
        $prefix = self::stringParam($form, 'prefix');
        $reason = self::stringParam($form, 'reason');
        $hasDeleteMissing = array_key_exists('delete_missing', $form);
        $deleteMissing = $hasDeleteMissing ? self::isTruthyFlag($form['delete_missing']) : true;

        $input = [
            'delete_missing' => $deleteMissing,
        ];
        if ($prefix !== '') {
            $input['prefix'] = $prefix;
        }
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
                operation: 'config.import',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (ConfigException $exception) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];

            $confirmFields = [
                ['name' => 'delete_missing', 'value' => $deleteMissing ? '1' : '0'],
            ];
            if ($prefix !== '') {
                $confirmFields[] = ['name' => 'prefix', 'value' => $prefix];
            }
            if ($reason !== '') {
                $confirmFields[] = ['name' => 'reason', 'value' => $reason];
            }

            $preview = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: 'Dry-Run Preview — Import from Sync Storage',
                isDryRun: true,
                summary: 'Review the exact created, updated, and deleted configuration objects before applying live.',
                confirmAction: '/admin/config/import',
                confirmLabel: 'Apply Import Live',
                confirmFields: $confirmFields,
            );

            return $this->renderConfigPage(
                request: $request,
                context: $context,
                prefix: $prefix,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/config?status=imported');
    }

    public function rollback(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-config-rollback');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);
        $snapshotId = self::stringParam($form, 'snapshot_id');
        $reason = self::stringParam($form, 'reason');

        $input = [
            'snapshot_id' => $snapshotId,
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
                operation: 'config.rollback',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (SnapshotNotFoundException $exception) {
            return $this->responder->error($request, 404, 'Snapshot Not Found', $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (ConfigException $exception) {
            return $this->renderConfigPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $rawDiff = is_array($result->data['diff'] ?? null) ? $result->data['diff'] : [];

            $confirmFields = [
                ['name' => 'snapshot_id', 'value' => $snapshotId],
            ];
            if ($reason !== '') {
                $confirmFields[] = ['name' => 'reason', 'value' => $reason];
            }

            $preview = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: sprintf('Dry-Run Preview — Rollback to %s', $snapshotId),
                isDryRun: true,
                summary: sprintf('Previewing exact state restoration for snapshot "%s". Active configuration was not modified.', $snapshotId),
                confirmAction: '/admin/config/rollback',
                confirmLabel: 'Apply Rollback Live',
                confirmFields: $confirmFields,
            );

            return $this->renderConfigPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/config?status=rolled_back');
    }

    /**
     * @param list<string> $formErrors
     * @param array<string, mixed>|null $dryRunPreview
     */
    private function renderConfigPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        string $prefix = '',
        ?string $statusNotice = null,
        array $formErrors = [],
        ?array $dryRunPreview = null,
        int $status = 200,
        bool $enforceReadPermission = false,
    ): ResponseInterface {
        $listInput = $prefix !== '' ? ['prefix' => $prefix] : [];
        $configNames = [];

        try {
            $listResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.list',
                input: $listInput,
                context: $context,
            ));
            $rawNames = is_array($listResult->data['names'] ?? null) ? $listResult->data['names'] : [];
            foreach ($rawNames as $rawName) {
                if (is_string($rawName)) {
                    $configNames[] = $rawName;
                }
            }
        } catch (AuthorizationException $exception) {
            if ($enforceReadPermission) {
                return $this->renderForbidden($request, $exception->getMessage());
            }
        } catch (OperationNotFoundException|ConfigException) {
            $configNames = [];
        }

        $syncConfigured = true;
        $syncNotice = null;
        $syncDiff = null;

        try {
            $diffResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.diff',
                input: $listInput,
                context: $context,
            ));
            $rawDiff = is_array($diffResult->data['diff'] ?? null) ? $diffResult->data['diff'] : [];
            $syncDiff = $this->diffViewBuilder->buildConfigDiff(
                rawDiff: $rawDiff,
                title: 'Active Storage vs. Sync Directory Diff',
                isDryRun: false,
            );
        } catch (ConfigException $exception) {
            $syncConfigured = false;
            $syncNotice = $exception->getMessage();
        } catch (AuthorizationException|OperationNotFoundException) {
            $syncConfigured = false;
        }

        $snapshots = [];
        try {
            $snapshotsResult = $this->operationBus->execute(new OperationRequest(
                operation: 'config.snapshots',
                input: ['limit' => self::SNAPSHOT_LIMIT],
                context: $context,
            ));
            $rawSnapshots = is_array($snapshotsResult->data['snapshots'] ?? null) ? $snapshotsResult->data['snapshots'] : [];
            foreach ($rawSnapshots as $rawSnapshot) {
                if (!is_array($rawSnapshot)) {
                    continue;
                }

                $hash = is_string($rawSnapshot['hash'] ?? null) ? $rawSnapshot['hash'] : '';
                $actorId = is_string($rawSnapshot['actor_id'] ?? null) ? $rawSnapshot['actor_id'] : '';
                $snapshots[] = [
                    'id' => is_string($rawSnapshot['id'] ?? null) ? $rawSnapshot['id'] : '',
                    'created_at' => is_string($rawSnapshot['created_at'] ?? null) ? $rawSnapshot['created_at'] : '',
                    'actor_id' => $actorId,
                    'actor_display_name' => $this->resolveActorLabel($actorId),
                    'reason' => is_string($rawSnapshot['reason'] ?? null) ? $rawSnapshot['reason'] : '',
                    'hash' => $hash,
                    'short_hash' => substr($hash, 0, 12),
                    'config_count' => is_int($rawSnapshot['config_count'] ?? null) ? $rawSnapshot['config_count'] : 0,
                ];
            }
        } catch (AuthorizationException|OperationNotFoundException|ConfigException) {
            $snapshots = [];
        }

        return $this->responder->renderPage(
            request: $request,
            template: 'config/index.html.twig',
            pageTitle: 'Config Sync',
            context: [
                'prefix' => $prefix,
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'config_names' => $configNames,
                'config_count' => count($configNames),
                'sync_configured' => $syncConfigured,
                'sync_notice' => $syncNotice,
                'sync_diff' => $syncDiff,
                'snapshots' => $snapshots,
                'snapshot_count' => count($snapshots),
            ],
            status: $status,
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
            throw new AdminException('Authenticated actor is required to access configuration administration.');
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

    private static function routeParam(ServerRequestInterface $request, string $key): string
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        if (!is_array($params)) {
            return '';
        }

        $value = $params[$key] ?? null;

        return is_string($value) ? $value : '';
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

    private function resolveActorLabel(string $actorId): string
    {
        return $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolve($actorId)
            : $actorId;
    }
}
