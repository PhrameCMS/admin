<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\HttpRequestContext;
use PhrameCms\User\Security\ActorLabelResolver;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class AccessAdminController
{
    private const int LIST_LIMIT = 200;
    private const int MAX_TTL_HOURS = 87600;
    private const string DEFAULT_TTL_HOURS = '720';

    /** @var array<string, string> */
    private const array USER_STATUS_NOTICES = [
        'user_created' => 'User account created successfully.',
        'user_updated' => 'User account updated successfully.',
        'role_assigned' => 'Role assigned to user successfully.',
        'role_revoked' => 'Role revoked from user successfully.',
        'password_updated' => 'User password updated successfully.',
    ];

    /** @var array<string, string> */
    private const array ACCOUNT_STATUS_NOTICES = [
        'password_updated' => 'Your password has been updated successfully.',
    ];

    /** @var array<string, string> */
    private const array ROLE_STATUS_NOTICES = [
        'role_created' => 'Role created successfully.',
        'role_updated' => 'Role updated successfully.',
        'role_deleted' => 'Role deleted successfully.',
    ];

    /** @var array<string, string> */
    private const array TOKEN_STATUS_NOTICES = [
        'token_revoked' => 'AI Agent Token revoked successfully.',
    ];

    /** @var list<string> */
    private const array ROLE_ENTITY_ACTIONS = [
        'read',
        'create',
        'update',
        'delete',
        'transition',
    ];

    /** @var list<string> */
    private const array AGENT_ENTITY_ACTIONS = [
        'read',
        'create',
        'update',
        'transition',
    ];

    /** @var array<string, string> */
    private const array ENTITY_ACTION_DESCRIPTIONS = [
        'read' => 'View %s items',
        'create' => 'Create %s items',
        'update' => 'Edit %s items',
        'delete' => 'Delete %s items',
        'transition' => 'Change %s workflow states',
    ];

    /** @var list<array{value: string, label: string}> */
    private const array TTL_OPTIONS = [
        ['value' => '', 'label' => 'No expiration'],
        ['value' => '1', 'label' => '1 hour'],
        ['value' => '24', 'label' => '24 hours'],
        ['value' => '168', 'label' => '7 days'],
        ['value' => '720', 'label' => '30 days'],
        ['value' => '2160', 'label' => '90 days'],
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private ClockInterface $clock = new SystemClock(),
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?OperationRegistry $operationRegistry = null,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
    ) {}

    public function users(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-users-index');
        $query = $request->getQueryParams();

        return $this->renderUsersPage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query, self::USER_STATUS_NOTICES),
            enforceReadPermission: true,
        );
    }

    public function createUser(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-users-create');
        $form = self::extractFormData($request);

        $username = self::stringParam($form, 'username');
        $email = self::stringParam($form, 'email');
        $password = is_string($form['password'] ?? null) ? $form['password'] : '';
        $active = array_key_exists('active', $form) ? self::isTruthyFlag($form['active']) : true;
        $roleIds = self::extractTokenList($form['role_ids'] ?? null, self::stringParam($form, 'custom_role_ids'));

        $input = [
            'username' => $username,
            'email' => $email,
            'active' => $active,
            'role_ids' => $roleIds,
        ];
        if ($password !== '') {
            $input['password'] = $password;
        }

        $stickyForm = [
            'username' => $username,
            'email' => $email,
            'active' => $active,
            'role_ids' => $roleIds,
        ];

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'user.create',
                input: $input,
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                createForm: $stickyForm,
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                createForm: $stickyForm,
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/users?status=user_created');
    }

    public function assignRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-users-assign-role');
        $form = self::extractFormData($request);

        $userId = self::stringParam($form, 'user_id');
        $roleId = self::stringParam($form, 'role_id');

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'user.assign_role',
                input: [
                    'user_id' => $userId,
                    'role_id' => $roleId,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/users?status=role_assigned');
    }

    public function setUserPassword(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-users-set-password');
        $form = self::extractFormData($request);

        $userId = self::stringParam($form, 'user_id');
        $password = is_string($form['password'] ?? null) ? $form['password'] : '';
        $revokeSessions = array_key_exists('revoke_sessions', $form)
            ? self::isTruthyFlag($form['revoke_sessions'])
            : true;

        if (array_key_exists('password_confirm', $form)) {
            $passwordConfirm = is_string($form['password_confirm']) ? $form['password_confirm'] : '';
            if ($password !== $passwordConfirm) {
                return $this->renderUsersPage(
                    request: $request,
                    context: $context,
                    formErrors: ['New password and confirmation do not match.'],
                    status: 422,
                );
            }
        }

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'user.set_password',
                input: [
                    'user_id' => $userId,
                    'password' => $password,
                    'revoke_sessions' => $revokeSessions,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/users?status=password_updated');
    }

    public function updateUser(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-users-update');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $userId = self::stringParam($form, 'user_id');
        $email = self::stringParam($form, 'email');
        $hasActive = array_key_exists('active', $form);
        $active = $hasActive ? self::isTruthyFlag($form['active']) : true;

        $input = ['user_id' => $userId];
        $confirmFields = [['name' => 'user_id', 'value' => $userId]];
        if ($email !== '') {
            $input['email'] = $email;
            $confirmFields[] = ['name' => 'email', 'value' => $email];
        }
        if ($hasActive) {
            $input['active'] = $active;
            $confirmFields[] = ['name' => 'active', 'value' => $active ? '1' : '0'];
        }

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'user.update',
                input: $input,
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: ['Operation "user.update" is not available in the installed phramecms/user version.'],
                status: 422,
            );
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractObjectDiffArrays($result->diff);
            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: 'Dry-Run Preview — Update User Account',
                target: $result->target ?? ('user:' . $userId),
                before: $diff['before'],
                after: $diff['after'],
                changed: $diff['before'] !== $diff['after'],
                confirmAction: '/admin/users/update',
                confirmLabel: 'Apply User Update Live',
                confirmFields: $confirmFields,
            );

            return $this->renderUsersPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/users?status=user_updated');
    }

    public function revokeRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-users-revoke-role');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $userId = self::stringParam($form, 'user_id');
        $roleId = self::stringParam($form, 'role_id');

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'user.revoke_role',
                input: [
                    'user_id' => $userId,
                    'role_id' => $roleId,
                ],
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: ['Operation "user.revoke_role" is not available in the installed phramecms/user version.'],
                status: 422,
            );
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractObjectDiffArrays($result->diff);
            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: 'Dry-Run Preview — Revoke Role',
                target: $result->target ?? ('user:' . $userId),
                before: $diff['before'],
                after: $diff['after'],
                changed: $diff['before'] !== $diff['after'],
                confirmAction: '/admin/users/revoke-role',
                confirmLabel: 'Revoke Role Live',
                confirmFields: [
                    ['name' => 'user_id', 'value' => $userId],
                    ['name' => 'role_id', 'value' => $roleId],
                ],
            );

            return $this->renderUsersPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/users?status=role_revoked');
    }

    public function account(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-account-index');
        $query = $request->getQueryParams();

        return $this->renderAccountPage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query, self::ACCOUNT_STATUS_NOTICES),
        );
    }

    public function updateAccountPassword(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-account-password');
        $form = self::extractFormData($request);

        $password = array_key_exists('new_password', $form)
            ? (is_string($form['new_password']) ? $form['new_password'] : '')
            : (is_string($form['password'] ?? null) ? $form['password'] : '');
        $revokeSessions = self::isTruthyFlag($form['revoke_sessions'] ?? null);

        if (array_key_exists('confirm_password', $form)) {
            $confirmPassword = is_string($form['confirm_password']) ? $form['confirm_password'] : '';
            if ($password !== $confirmPassword) {
                return $this->renderAccountPage(
                    request: $request,
                    context: $context,
                    formErrors: ['New password and confirmation do not match.'],
                    status: 422,
                );
            }
        }

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'user.set_password',
                input: [
                    'user_id' => $context->actor->id(),
                    'password' => $password,
                    'revoke_sessions' => $revokeSessions,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAccountPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderAccountPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        return $this->responder->redirect(
            $revokeSessions ? '/admin/login' : '/admin/account?status=password_updated',
        );
    }

    public function roles(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-roles-index');
        $query = $request->getQueryParams();
        $editRoleId = self::stringParam($query, 'edit_role');

        return $this->renderRolesPage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query, self::ROLE_STATUS_NOTICES),
            enforceReadPermission: true,
            editRoleId: $editRoleId !== '' ? $editRoleId : null,
        );
    }

    public function createRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-roles-create');
        $form = self::extractFormData($request);

        $name = self::stringParam($form, 'name');
        $label = self::stringParam($form, 'label');
        $customPermissions = self::stringParam($form, 'custom_permissions');
        $selectedPermissions = self::extractStringArray($form['permissions'] ?? null);
        $permissions = self::extractTokenList($selectedPermissions, $customPermissions);

        $stickyForm = [
            'name' => $name,
            'label' => $label,
            'permissions' => $selectedPermissions,
            'custom_permissions' => $customPermissions,
        ];

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'role.create',
                input: [
                    'name' => $name,
                    'label' => $label,
                    'permissions' => $permissions,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                createForm: $stickyForm,
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                createForm: $stickyForm,
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/roles?status=role_created');
    }

    public function updateRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-roles-update');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);

        $roleId = self::stringParam($form, 'role_id');
        $label = self::stringParam($form, 'label');
        $customPermissions = self::stringParam($form, 'custom_permissions');
        $selectedPermissions = self::extractStringArray($form['permissions'] ?? null);
        $permissions = self::extractTokenList($selectedPermissions, $customPermissions);

        $stickyEditForm = [
            'role_id' => $roleId,
            'label' => $label,
            'permissions' => $selectedPermissions,
            'custom_permissions' => $customPermissions,
        ];

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'role.update',
                input: [
                    'role_id' => $roleId,
                    'label' => $label,
                    'permissions' => $permissions,
                ],
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: ['Operation "role.update" is not available in the installed phramecms/user version.'],
                editForm: $stickyEditForm,
                status: 422,
            );
        } catch (ValidationException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                editForm: $stickyEditForm,
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                editForm: $stickyEditForm,
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractObjectDiffArrays($result->diff);
            $confirmFields = [
                ['name' => 'role_id', 'value' => $roleId],
                ['name' => 'label', 'value' => $label],
                ['name' => 'custom_permissions', 'value' => implode("\n", $permissions)],
            ];

            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: 'Dry-Run Preview — Update RBAC Role',
                target: $result->target ?? ('role:' . $roleId),
                before: $diff['before'],
                after: $diff['after'],
                changed: $diff['before'] !== $diff['after'],
                confirmAction: '/admin/roles/update',
                confirmLabel: 'Apply Role Update Live',
                confirmFields: $confirmFields,
            );

            return $this->renderRolesPage(
                request: $request,
                context: $context,
                editForm: $stickyEditForm,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/roles?status=role_updated');
    }

    public function deleteRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-roles-delete');
        $form = self::extractFormData($request);
        $dryRun = self::isTruthyFlag($form['dry_run'] ?? null);
        $roleId = self::stringParam($form, 'role_id');

        $executionContext = new ExecutionContext(
            actor: $context->actor,
            dryRun: $dryRun,
            correlationId: $context->correlationId,
        );

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'role.delete',
                input: ['role_id' => $roleId],
                context: $executionContext,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (OperationNotFoundException) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: ['Operation "role.delete" is not available in the installed phramecms/user version.'],
                status: 422,
            );
        } catch (ValidationException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        if ($dryRun) {
            $diff = self::extractObjectDiffArrays($result->diff);
            $preview = $this->diffViewBuilder->buildObjectDiff(
                title: 'Dry-Run Preview — Delete RBAC Role',
                target: $result->target ?? ('role:' . $roleId),
                before: $diff['before'],
                after: $diff['after'],
                changed: true,
                confirmAction: '/admin/roles/delete',
                confirmLabel: 'Delete Role Live',
                confirmFields: [
                    ['name' => 'role_id', 'value' => $roleId],
                ],
            );

            return $this->renderRolesPage(
                request: $request,
                context: $context,
                dryRunPreview: $preview,
                status: 200,
            );
        }

        return $this->responder->redirect('/admin/roles?status=role_deleted');
    }

    public function agentTokens(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-agent-tokens-index');
        $query = $request->getQueryParams();

        return $this->renderAgentTokensPage(
            request: $request,
            context: $context,
            statusNotice: self::resolveStatusNotice($query, self::TOKEN_STATUS_NOTICES),
            enforceReadPermission: true,
        );
    }

    public function createAgentToken(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-agent-tokens-create');
        $form = self::extractFormData($request);

        $name = self::stringParam($form, 'name');
        $selectedScopes = self::extractStringArray($form['scopes'] ?? null);
        $customScopes = self::stringParam($form, 'custom_scopes');
        $scopes = self::extractTokenList($selectedScopes, $customScopes);

        $rawOnBehalfOf = self::stringParam($form, 'on_behalf_of');
        $onBehalfOf = $rawOnBehalfOf !== '' ? $rawOnBehalfOf : $context->actor->id();

        $ttlHours = self::stringParam($form, 'ttl_hours');
        $rawExpiresAt = self::stringParam($form, 'expires_at');

        $stickyForm = [
            'name' => $name,
            'scopes' => $selectedScopes,
            'custom_scopes' => $customScopes,
            'on_behalf_of' => $onBehalfOf,
            'ttl_hours' => $ttlHours,
            'expires_at' => $rawExpiresAt,
        ];

        $expiresAt = null;
        if ($rawExpiresAt !== '') {
            $expiresAt = $rawExpiresAt;
        } elseif ($ttlHours !== '') {
            if (!ctype_digit($ttlHours)) {
                return $this->renderAgentTokensPage(
                    request: $request,
                    context: $context,
                    formErrors: ['TTL hours must be a positive integer.'],
                    createForm: $stickyForm,
                    status: 422,
                );
            }

            $hoursInt = (int) $ttlHours;
            if ($hoursInt < 1 || $hoursInt > self::MAX_TTL_HOURS) {
                return $this->renderAgentTokensPage(
                    request: $request,
                    context: $context,
                    formErrors: [sprintf('TTL hours must be between 1 and %d.', self::MAX_TTL_HOURS)],
                    createForm: $stickyForm,
                    status: 422,
                );
            }

            $expiresAt = $this->clock->now()
                ->modify(sprintf('+%d hours', $hoursInt))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format(DateTimeInterface::ATOM);
        }

        $input = [
            'name' => $name,
            'scopes' => $scopes,
            'on_behalf_of' => $onBehalfOf,
        ];
        if ($expiresAt !== null) {
            $input['expires_at'] = $expiresAt;
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'agent_token.create',
                input: $input,
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAgentTokensPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                createForm: $stickyForm,
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderAgentTokensPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                createForm: $stickyForm,
                status: 422,
            );
        }

        $plaintextToken = is_string($result->data['plaintext_token'] ?? null)
            ? $result->data['plaintext_token']
            : '';
        $rawToken = is_array($result->data['token'] ?? null) ? $result->data['token'] : [];
        $normalizedToken = $this->normalizeAgentToken($rawToken);

        $issuedToken = [
            'id' => $normalizedToken['id'],
            'name' => $normalizedToken['name'],
            'token_prefix' => $normalizedToken['token_prefix'],
            'scopes' => $normalizedToken['scopes'],
            'on_behalf_of' => $normalizedToken['on_behalf_of'],
            'on_behalf_of_label' => $normalizedToken['on_behalf_of_label'],
            'expires_at' => $normalizedToken['expires_at'],
            'plaintext_token' => $plaintextToken,
            'http_mcp_snippet' => self::buildStreamableHttpMcpSnippet($request, $plaintextToken),
            'stdio_mcp_snippet' => self::buildStdioMcpSnippet($plaintextToken),
        ];

        return $this->renderAgentTokensPage(
            request: $request,
            context: $context,
            issuedToken: $issuedToken,
            status: 201,
        )->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL);
    }

    public function revokeAgentToken(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->createExecutionContext($request, 'admin-agent-tokens-revoke');
        $form = self::extractFormData($request);
        $tokenId = self::stringParam($form, 'token_id');

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'agent_token.revoke',
                input: [
                    'token_id' => $tokenId,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAgentTokensPage(
                request: $request,
                context: $context,
                formErrors: self::extractValidationMessages($exception),
                status: 422,
            );
        } catch (UserException $exception) {
            return $this->renderAgentTokensPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/agent-tokens?status=token_revoked');
    }

    /**
     * @param list<string> $formErrors
     * @param array{
     *     username?: string,
     *     email?: string,
     *     active?: bool,
     *     role_ids?: list<string>,
     * } $createForm
     * @param array<string, mixed>|null $dryRunPreview
     */
    private function renderUsersPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        array $createForm = [],
        ?array $dryRunPreview = null,
        int $status = 200,
        bool $enforceReadPermission = false,
    ): ResponseInterface {
        $users = [];
        try {
            $usersResult = $this->operationBus->execute(new OperationRequest(
                operation: 'user.list',
                input: ['limit' => self::LIST_LIMIT],
                context: $context,
            ));
            $rawUsers = is_array($usersResult->data['users'] ?? null) ? $usersResult->data['users'] : [];
            foreach ($rawUsers as $rawUser) {
                if (!is_array($rawUser)) {
                    continue;
                }

                $users[] = [
                    'id' => is_string($rawUser['id'] ?? null) ? $rawUser['id'] : '',
                    'username' => is_string($rawUser['username'] ?? null) ? $rawUser['username'] : '',
                    'email' => is_string($rawUser['email'] ?? null) ? $rawUser['email'] : '',
                    'active' => (bool) ($rawUser['active'] ?? false),
                    'role_ids' => self::extractStringArray($rawUser['roleIds'] ?? null),
                    'created_at' => is_string($rawUser['createdAt'] ?? null) ? $rawUser['createdAt'] : '',
                    'updated_at' => is_string($rawUser['updatedAt'] ?? null) ? $rawUser['updatedAt'] : '',
                ];
            }
        } catch (AuthorizationException $exception) {
            if ($enforceReadPermission) {
                return $this->renderForbidden($request, $exception->getMessage());
            }
        } catch (OperationNotFoundException) {
            $users = [];
        }

        $roles = $this->loadRoles($context, throwOnForbidden: false);
        $roleLabels = [];
        foreach ($roles as $role) {
            $roleLabels[$role['id']] = $role['label'] !== '' ? $role['label'] : $role['name'];
        }

        $enrichedUsers = [];
        foreach ($users as $user) {
            $assignedLookup = array_fill_keys($user['role_ids'], true);
            $unassignedRoles = [];
            foreach ($roles as $role) {
                if (!isset($assignedLookup[$role['id']])) {
                    $unassignedRoles[] = $role;
                }
            }
            $user['unassigned_roles'] = $unassignedRoles;
            $enrichedUsers[] = $user;
        }

        return $this->responder->renderPage(
            request: $request,
            template: 'access/users.html.twig',
            pageTitle: 'Users',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'users' => $enrichedUsers,
                'user_count' => count($enrichedUsers),
                'roles' => $roles,
                'role_labels' => $roleLabels,
                'capabilities' => [
                    'user_update' => $this->hasOperation('user.update'),
                    'user_revoke_role' => $this->hasOperation('user.revoke_role'),
                ],
                'create_form' => [
                    'username' => $createForm['username'] ?? '',
                    'email' => $createForm['email'] ?? '',
                    'active' => $createForm['active'] ?? true,
                    'role_ids' => $createForm['role_ids'] ?? [],
                ],
            ],
            status: $status,
        );
    }

    /**
     * @param list<string> $formErrors
     */
    private function renderAccountPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        int $status = 200,
    ): ResponseInterface {
        $actorId = $context->actor->id();
        $displayName = $this->resolveActorLabel($actorId, ActorType::Human->value) ?? $actorId;

        return $this->responder->renderPage(
            request: $request,
            template: 'access/account.html.twig',
            pageTitle: 'Account & Password',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'account' => [
                    'id' => $actorId,
                    'display_name' => $displayName,
                ],
            ],
            status: $status,
        );
    }

    /**
     * @param list<string> $formErrors
     * @param array{
     *     name?: string,
     *     label?: string,
     *     permissions?: list<string>,
     *     custom_permissions?: string,
     * } $createForm
     * @param array{
     *     role_id: string,
     *     label: string,
     *     permissions: list<string>,
     *     custom_permissions: string,
     * }|null $editForm
     * @param array<string, mixed>|null $dryRunPreview
     */
    private function renderRolesPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        array $createForm = [],
        ?array $editForm = null,
        ?array $dryRunPreview = null,
        int $status = 200,
        bool $enforceReadPermission = false,
        ?string $editRoleId = null,
    ): ResponseInterface {
        try {
            $roles = $this->loadRoles($context, throwOnForbidden: $enforceReadPermission);
        } catch (AuthorizationException $exception) {
            return $this->renderForbidden($request, $exception->getMessage());
        }

        $entityTypes = $this->discoverEntityTypes($context);
        $permissionGroups = self::buildRolePermissionGroups($entityTypes);
        $presetPermissions = self::flattenPermissionGroups($permissionGroups);

        $canUpdateRole = $this->hasOperation('role.update');
        $editingRole = null;

        if ($editForm !== null) {
            foreach ($roles as $role) {
                if ($role['id'] === $editForm['role_id']) {
                    $editingRole = $role;
                    break;
                }
            }
        } elseif ($canUpdateRole && $editRoleId !== null) {
            foreach ($roles as $role) {
                if ($role['id'] === $editRoleId) {
                    $editingRole = $role;
                    $presetLookup = array_fill_keys($presetPermissions, true);
                    $selectedPerms = [];
                    $customPerms = [];
                    foreach ($role['permissions'] as $perm) {
                        if (isset($presetLookup[$perm])) {
                            $selectedPerms[] = $perm;
                        } else {
                            $customPerms[] = $perm;
                        }
                    }
                    $editForm = [
                        'role_id' => $role['id'],
                        'label' => $role['label'],
                        'permissions' => $selectedPerms,
                        'custom_permissions' => implode("\n", $customPerms),
                    ];
                    break;
                }
            }
        }

        return $this->responder->renderPage(
            request: $request,
            template: 'access/roles.html.twig',
            pageTitle: 'Roles',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'dry_run_preview' => $dryRunPreview,
                'roles' => $roles,
                'role_count' => count($roles),
                'permission_groups' => $permissionGroups,
                'preset_permissions' => $presetPermissions,
                'capabilities' => [
                    'role_update' => $canUpdateRole,
                    'role_delete' => $this->hasOperation('role.delete'),
                ],
                'editing_role' => $editingRole,
                'edit_form' => $editForm,
                'create_form' => [
                    'name' => $createForm['name'] ?? '',
                    'label' => $createForm['label'] ?? '',
                    'permissions' => $createForm['permissions'] ?? [],
                    'custom_permissions' => $createForm['custom_permissions'] ?? '',
                ],
            ],
            status: $status,
        );
    }

    /**
     * @param list<string> $formErrors
     * @param array{
     *     name?: string,
     *     scopes?: list<string>,
     *     custom_scopes?: string,
     *     on_behalf_of?: string,
     *     ttl_hours?: string,
     *     expires_at?: string,
     * } $createForm
     * @param array{
     *     id: string,
     *     name: string,
     *     token_prefix: string,
     *     scopes: list<string>,
     *     on_behalf_of: ?string,
     *     on_behalf_of_label: ?string,
     *     expires_at: ?string,
     *     plaintext_token: string,
     *     http_mcp_snippet: string,
     *     stdio_mcp_snippet: string,
     * }|null $issuedToken
     */
    private function renderAgentTokensPage(
        ServerRequestInterface $request,
        ExecutionContext $context,
        ?string $statusNotice = null,
        array $formErrors = [],
        array $createForm = [],
        ?array $issuedToken = null,
        int $status = 200,
        bool $enforceReadPermission = false,
    ): ResponseInterface {
        $users = $this->loadUserOptions($context);

        $tokens = [];
        try {
            $tokensResult = $this->operationBus->execute(new OperationRequest(
                operation: 'agent_token.list',
                input: ['limit' => self::LIST_LIMIT],
                context: $context,
            ));
            $rawTokens = is_array($tokensResult->data['tokens'] ?? null) ? $tokensResult->data['tokens'] : [];
            foreach ($rawTokens as $rawToken) {
                if (!is_array($rawToken)) {
                    continue;
                }

                $tokens[] = $this->normalizeAgentToken($rawToken);
            }
        } catch (AuthorizationException $exception) {
            if ($enforceReadPermission) {
                return $this->renderForbidden($request, $exception->getMessage());
            }
        } catch (OperationNotFoundException) {
            $tokens = [];
        }

        if ($issuedToken !== null && $issuedToken['on_behalf_of'] !== null) {
            $issuedToken['on_behalf_of_label'] = $this->resolveActorLabel(
                $issuedToken['on_behalf_of'],
                ActorType::Human->value,
            );
        }

        $activeCount = 0;
        $revokedCount = 0;
        foreach ($tokens as $token) {
            if ($token['status'] === 'active') {
                ++$activeCount;
            } elseif ($token['status'] === 'revoked') {
                ++$revokedCount;
            }
        }

        $selectedOnBehalfOf = $createForm['on_behalf_of'] ?? $context->actor->id();
        $onBehalfOfInUsers = false;
        foreach ($users as $userOption) {
            if ($userOption['id'] === $selectedOnBehalfOf) {
                $onBehalfOfInUsers = true;
                break;
            }
        }

        $selectedOnBehalfOfLabel = $selectedOnBehalfOf !== ''
            ? ($this->resolveActorLabel($selectedOnBehalfOf, ActorType::Human->value) ?? $selectedOnBehalfOf)
            : '';

        $entityTypes = $this->discoverEntityTypes($context);
        $scopeGroups = self::buildAgentScopeGroups($entityTypes);
        $scopePresets = self::buildAgentScopePresets($entityTypes);

        return $this->responder->renderPage(
            request: $request,
            template: 'access/agent_tokens.html.twig',
            pageTitle: 'AI Agent Tokens',
            context: [
                'status_notice' => $statusNotice,
                'form_errors' => $formErrors,
                'issued_token' => $issuedToken,
                'users' => $users,
                'on_behalf_of_in_users' => $onBehalfOfInUsers,
                'on_behalf_of_label' => $selectedOnBehalfOfLabel,
                'tokens' => $tokens,
                'token_count' => count($tokens),
                'active_token_count' => $activeCount,
                'revoked_token_count' => $revokedCount,
                'scope_groups' => $scopeGroups,
                'scope_presets' => $scopePresets,
                'preset_scopes' => self::flattenPermissionGroups($scopeGroups),
                'ttl_options' => self::TTL_OPTIONS,
                'create_form' => [
                    'name' => $createForm['name'] ?? '',
                    'scopes' => $createForm['scopes'] ?? [],
                    'custom_scopes' => $createForm['custom_scopes'] ?? '',
                    'on_behalf_of' => $selectedOnBehalfOf,
                    'ttl_hours' => array_key_exists('ttl_hours', $createForm)
                        ? $createForm['ttl_hours']
                        : self::DEFAULT_TTL_HOURS,
                    'expires_at' => $createForm['expires_at'] ?? '',
                ],
            ],
            status: $status,
        );
    }

    /**
     * Discovers defined entity types via `entity.schema` when the actor is permitted,
     * falling back to `['content']` if the schema is empty or inaccessible.
     *
     * @return list<string>
     */
    private function discoverEntityTypes(ExecutionContext $context): array
    {
        $entityTypes = [];

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [],
                context: $context,
            ));
            $schemas = $result->data['schemas'] ?? null;
            if (is_array($schemas)) {
                foreach (array_keys($schemas) as $entityType) {
                    if (is_string($entityType) && trim($entityType) !== '') {
                        $entityTypes[] = trim($entityType);
                    }
                }
            }
        } catch (AuthorizationException|OperationNotFoundException) {
            return ['content'];
        }

        if ($entityTypes === []) {
            return ['content'];
        }

        $entityTypes = array_values(array_unique($entityTypes));
        usort(
            $entityTypes,
            static function (string $a, string $b): int {
                if ($a === 'content' && $b !== 'content') {
                    return -1;
                }
                if ($b === 'content' && $a !== 'content') {
                    return 1;
                }

                return strcmp($a, $b);
            },
        );

        return $entityTypes;
    }

    /**
     * @param list<string> $entityTypes
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }>
     */
    private static function buildRolePermissionGroups(array $entityTypes): array
    {
        $entityItems = [];
        foreach ($entityTypes as $entityType) {
            $typeLabel = self::humanizeEntityType($entityType);
            foreach (self::ROLE_ENTITY_ACTIONS as $action) {
                $entityItems[] = [
                    'value' => sprintf('entity.%s.%s', $entityType, $action),
                    'description' => sprintf(self::ENTITY_ACTION_DESCRIPTIONS[$action], $typeLabel),
                ];
            }
        }

        return [
            [
                'id' => 'content_entities',
                'label' => 'Content & Entities',
                'description' => 'Read, create, edit, delete, and transition entities across defined entity types.',
                'items' => $entityItems,
            ],
            [
                'id' => 'schema_modeling',
                'label' => 'Schema & Modeling',
                'description' => 'Inspect compiled JSON Schemas and manage entity types, bundles, and fields.',
                'items' => [
                    ['value' => 'schema.read', 'description' => 'Inspect entity types, bundles, and JSON Schemas'],
                    ['value' => 'schema.modify', 'description' => 'Create and modify entity types, bundles, and fields'],
                ],
            ],
            [
                'id' => 'config_sync',
                'label' => 'Configuration Sync',
                'description' => 'Read, update, export, import, and roll back system configuration.',
                'items' => [
                    ['value' => 'config.read', 'description' => 'Read active configuration, diffs, and snapshots'],
                    ['value' => 'config.write', 'description' => 'Update configuration objects such as Appearance settings'],
                    ['value' => 'config.export', 'description' => 'Export active configuration to sync storage'],
                    ['value' => 'config.import', 'description' => 'Import configuration from sync storage and roll back snapshots'],
                ],
            ],
            [
                'id' => 'users_roles',
                'label' => 'Users & Roles',
                'description' => 'View and manage human accounts, credentials, and RBAC roles.',
                'items' => [
                    ['value' => 'user.read', 'description' => 'View user accounts'],
                    ['value' => 'user.write', 'description' => 'Create user accounts and set passwords'],
                    ['value' => 'user.admin', 'description' => 'Assign RBAC roles to users'],
                    ['value' => 'role.read', 'description' => 'View RBAC roles and permissions'],
                    ['value' => 'role.admin', 'description' => 'Create RBAC roles'],
                ],
            ],
            [
                'id' => 'ai_audit',
                'label' => 'AI Governance & Audit',
                'description' => 'Manage scoped AI Agent Tokens and inspect the immutable audit trail.',
                'items' => [
                    ['value' => 'agent_token.read', 'description' => 'View issued AI Agent Tokens'],
                    ['value' => 'agent_token.write', 'description' => 'Mint and revoke AI Agent Tokens'],
                    ['value' => 'audit.read', 'description' => 'View the immutable audit log'],
                ],
            ],
            [
                'id' => 'proposals',
                'label' => 'Proposals',
                'description' => 'Submit, inspect, and review human-in-the-loop change proposals.',
                'items' => [
                    ['value' => 'proposal.read', 'description' => 'View proposals and proposed diffs'],
                    ['value' => 'proposal.create', 'description' => 'Submit new change proposals'],
                    ['value' => 'proposal.review', 'description' => 'Approve, force-approve, or reject proposals'],
                ],
            ],
        ];
    }

    /**
     * @param list<string> $entityTypes
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }>
     */
    private static function buildAgentScopeGroups(array $entityTypes): array
    {
        $entityItems = [];
        $proposalItems = [
            ['value' => 'proposal.read', 'description' => 'View proposals and proposed diffs'],
            ['value' => 'proposal.create', 'description' => 'Submit new change proposals'],
            ['value' => 'propose.schema.modify', 'description' => 'Propose schema changes for human review'],
            ['value' => 'propose.config.write', 'description' => 'Propose configuration updates for human review'],
        ];

        foreach ($entityTypes as $entityType) {
            $typeLabel = self::humanizeEntityType($entityType);
            foreach (self::AGENT_ENTITY_ACTIONS as $action) {
                $entityItems[] = [
                    'value' => sprintf('entity.%s.%s', $entityType, $action),
                    'description' => sprintf(self::ENTITY_ACTION_DESCRIPTIONS[$action], $typeLabel),
                ];
            }

            $proposalItems[] = [
                'value' => sprintf('propose.entity.%s.create', $entityType),
                'description' => sprintf('Propose creating %s items', $typeLabel),
            ];
            $proposalItems[] = [
                'value' => sprintf('propose.entity.%s.update', $entityType),
                'description' => sprintf('Propose updating %s items', $typeLabel),
            ];
        }

        return [
            [
                'id' => 'content_entities',
                'label' => 'Content & Entities',
                'description' => 'Direct read and editorial operations across defined entity types.',
                'items' => $entityItems,
            ],
            [
                'id' => 'schema_modeling',
                'label' => 'Schema & Modeling',
                'description' => 'Inspect compiled JSON Schemas for entity discovery.',
                'items' => [
                    ['value' => 'schema.read', 'description' => 'Inspect entity types, bundles, and JSON Schemas'],
                ],
            ],
            [
                'id' => 'config_sync',
                'label' => 'Configuration Sync',
                'description' => 'Read active configuration and inspect sync diffs.',
                'items' => [
                    ['value' => 'config.read', 'description' => 'Read active configuration, diffs, and snapshots'],
                ],
            ],
            [
                'id' => 'users_roles',
                'label' => 'Users & Roles',
                'description' => 'Read-only access to human user and role directories.',
                'items' => [
                    ['value' => 'user.read', 'description' => 'View user accounts'],
                    ['value' => 'role.read', 'description' => 'View RBAC roles and permissions'],
                ],
            ],
            [
                'id' => 'ai_audit',
                'label' => 'AI Governance & Audit',
                'description' => 'Inspect agent tokens and the immutable audit trail.',
                'items' => [
                    ['value' => 'agent_token.read', 'description' => 'View issued AI Agent Tokens'],
                    ['value' => 'audit.read', 'description' => 'View the immutable audit log'],
                ],
            ],
            [
                'id' => 'proposals',
                'label' => 'Proposals',
                'description' => 'Submit dry-run validated change proposals without direct write access.',
                'items' => $proposalItems,
            ],
        ];
    }

    /**
     * @param list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }> $groups
     *
     * @return list<string>
     */
    private static function flattenPermissionGroups(array $groups): array
    {
        $values = [];
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $values[] = $item['value'];
            }
        }

        return $values;
    }

    private static function humanizeEntityType(string $entityType): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $entityType));
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     label: string,
     *     permissions: list<string>,
     * }>
     *
     * @throws AuthorizationException
     */
    private function loadRoles(ExecutionContext $context, bool $throwOnForbidden): array
    {
        $roles = [];

        try {
            $rolesResult = $this->operationBus->execute(new OperationRequest(
                operation: 'role.list',
                input: ['limit' => self::LIST_LIMIT],
                context: $context,
            ));
            $rawRoles = is_array($rolesResult->data['roles'] ?? null) ? $rolesResult->data['roles'] : [];
            foreach ($rawRoles as $rawRole) {
                if (!is_array($rawRole)) {
                    continue;
                }

                $roles[] = [
                    'id' => is_string($rawRole['id'] ?? null) ? $rawRole['id'] : '',
                    'name' => is_string($rawRole['name'] ?? null) ? $rawRole['name'] : '',
                    'label' => is_string($rawRole['label'] ?? null) ? $rawRole['label'] : '',
                    'permissions' => self::extractStringArray($rawRole['permissions'] ?? null),
                ];
            }
        } catch (AuthorizationException $exception) {
            if ($throwOnForbidden) {
                throw $exception;
            }
        } catch (OperationNotFoundException) {
            return [];
        }

        return $roles;
    }

    /**
     * @param array<array-key, mixed> $rawToken
     *
     * @return array{
     *     id: string,
     *     name: string,
     *     token_prefix: string,
     *     scopes: list<string>,
     *     on_behalf_of: ?string,
     *     on_behalf_of_label: ?string,
     *     expires_at: ?string,
     *     revoked_at: ?string,
     *     last_used_at: ?string,
     *     created_at: string,
     *     status: string,
     * }
     */
    private function normalizeAgentToken(array $rawToken): array
    {
        $expiresAt = is_string($rawToken['expiresAt'] ?? null) && $rawToken['expiresAt'] !== ''
            ? $rawToken['expiresAt']
            : null;
        $revokedAt = is_string($rawToken['revokedAt'] ?? null) && $rawToken['revokedAt'] !== ''
            ? $rawToken['revokedAt']
            : null;
        $lastUsedAt = is_string($rawToken['lastUsedAt'] ?? null) && $rawToken['lastUsedAt'] !== ''
            ? $rawToken['lastUsedAt']
            : null;
        $onBehalfOf = is_string($rawToken['onBehalfOf'] ?? null) && $rawToken['onBehalfOf'] !== ''
            ? $rawToken['onBehalfOf']
            : null;

        $status = 'active';
        if ($revokedAt !== null) {
            $status = 'revoked';
        } elseif ($expiresAt !== null) {
            try {
                if (new DateTimeImmutable($expiresAt) <= $this->clock->now()) {
                    $status = 'expired';
                }
            } catch (Throwable) {
                // Keep default status if timestamp cannot be parsed.
            }
        }

        return [
            'id' => is_string($rawToken['id'] ?? null) ? $rawToken['id'] : '',
            'name' => is_string($rawToken['name'] ?? null) ? $rawToken['name'] : '',
            'token_prefix' => is_string($rawToken['tokenPrefix'] ?? null) ? $rawToken['tokenPrefix'] : '',
            'scopes' => self::extractStringArray($rawToken['scopes'] ?? null),
            'on_behalf_of' => $onBehalfOf,
            'on_behalf_of_label' => $this->resolveActorLabel($onBehalfOf, ActorType::Human->value),
            'expires_at' => $expiresAt,
            'revoked_at' => $revokedAt,
            'last_used_at' => $lastUsedAt,
            'created_at' => is_string($rawToken['createdAt'] ?? null) ? $rawToken['createdAt'] : '',
            'status' => $status,
        ];
    }

    /**
     * @return list<array{
     *     id: string,
     *     username: string,
     *     email: string,
     *     label: string,
     * }>
     */
    private function loadUserOptions(ExecutionContext $context): array
    {
        $options = [];
        $preloadLabels = [];

        try {
            $usersResult = $this->operationBus->execute(new OperationRequest(
                operation: 'user.list',
                input: ['limit' => self::LIST_LIMIT],
                context: $context,
            ));
            $rawUsers = is_array($usersResult->data['users'] ?? null) ? $usersResult->data['users'] : [];
            foreach ($rawUsers as $rawUser) {
                if (!is_array($rawUser)) {
                    continue;
                }

                $id = is_string($rawUser['id'] ?? null) ? trim($rawUser['id']) : '';
                if ($id === '') {
                    continue;
                }

                $username = is_string($rawUser['username'] ?? null) ? trim($rawUser['username']) : '';
                $email = is_string($rawUser['email'] ?? null) ? trim($rawUser['email']) : '';
                $displayName = $username !== '' ? $username : $id;

                $preloadLabels[$id] = $displayName;
                $options[] = [
                    'id' => $id,
                    'username' => $displayName,
                    'email' => $email,
                    'label' => $email !== '' ? sprintf('%s (%s)', $displayName, $email) : $displayName,
                ];
            }
        } catch (AuthorizationException|OperationNotFoundException) {
            return [];
        }

        if ($preloadLabels !== []) {
            $this->actorLabelResolver?->preload($preloadLabels);
        }

        return $options;
    }

    private function resolveActorLabel(?string $actorId, ?string $actorType = null): ?string
    {
        if ($actorId === null) {
            return null;
        }

        return $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolveNullable($actorId, $actorType)
            : $actorId;
    }

    private static function buildStreamableHttpMcpSnippet(ServerRequestInterface $request, string $plaintextToken): string
    {
        $uri = $request->getUri();
        $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'http';
        $authority = $uri->getAuthority();
        $origin = $authority !== ''
            ? sprintf('%s://%s', $scheme, $authority)
            : 'http://127.0.0.1:8080';

        return json_encode(
            [
                'mcpServers' => [
                    'phramecms' => [
                        'url' => $origin . '/mcp',
                        'headers' => [
                            'Authorization' => 'Bearer ' . $plaintextToken,
                        ],
                    ],
                ],
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private static function buildStdioMcpSnippet(string $plaintextToken): string
    {
        return json_encode(
            [
                'mcpServers' => [
                    'phramecms' => [
                        'command' => '/path/to/your-project/bin/phrame-mcp',
                        'env' => [
                            'PHRAME_MCP_TOKEN' => $plaintextToken,
                        ],
                    ],
                ],
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private function renderForbidden(ServerRequestInterface $request, string $message): ResponseInterface
    {
        return $this->responder->forbidden($request, $message);
    }

    private function createExecutionContext(ServerRequestInterface $request, string $defaultCorrelationId): ExecutionContext
    {
        return HttpRequestContext::fromRequest($request, $defaultCorrelationId)->toExecutionContext();
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function extractFormData(ServerRequestInterface $request): array
    {
        return RequestHelper::extractFormData($request);
    }

    /**
     * @param array<array-key, mixed> $form
     */
    private static function stringParam(array $form, string $key): string
    {
        return RequestHelper::stringParam($form, $key);
    }

    private static function isTruthyFlag(mixed $value): bool
    {
        return RequestHelper::isTruthyFlag($value);
    }

    /**
     * @return list<string>
     */
    private static function extractStringArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return list<string>
     */
    private static function extractTokenList(mixed $selected, string $delimitedText = ''): array
    {
        $values = self::extractStringArray($selected);

        if (is_string($selected) && trim($selected) !== '') {
            $delimitedText = $delimitedText !== '' ? $selected . "\n" . $delimitedText : $selected;
        }

        if ($delimitedText !== '') {
            $parts = preg_split('/[\r\n,]+/', $delimitedText);
            if (is_array($parts)) {
                foreach ($parts as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '') {
                        $values[] = $trimmed;
                    }
                }
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @return list<string>
     */
    private static function extractValidationMessages(ValidationException $exception): array
    {
        return RequestHelper::extractValidationMessages($exception);
    }

    /**
     * @param list<string> $entityTypes
     *
     * @return list<array{id: string, label: string, description: string, scopes: list<string>}>
     */
    private static function buildAgentScopePresets(array $entityTypes): array
    {
        $editorialScopes = ['schema.read'];
        $proposalScopes = [
            'schema.read',
            'proposal.read',
            'proposal.create',
            'propose.schema.modify',
            'propose.config.write',
        ];
        $auditorScopes = [
            'schema.read',
            'config.read',
            'user.read',
            'role.read',
            'agent_token.read',
            'audit.read',
            'proposal.read',
        ];

        foreach ($entityTypes as $entityType) {
            $editorialScopes[] = sprintf('entity.%s.read', $entityType);
            $editorialScopes[] = sprintf('entity.%s.create', $entityType);
            $editorialScopes[] = sprintf('entity.%s.update', $entityType);

            $proposalScopes[] = sprintf('entity.%s.read', $entityType);
            $proposalScopes[] = sprintf('propose.entity.%s.create', $entityType);
            $proposalScopes[] = sprintf('propose.entity.%s.update', $entityType);

            $auditorScopes[] = sprintf('entity.%s.read', $entityType);
        }

        return [
            [
                'id' => 'editorial_drafter',
                'label' => 'Editorial Drafter',
                'description' => 'Read schemas and draft/edit content without publishing or deleting.',
                'scopes' => array_values(array_unique($editorialScopes)),
            ],
            [
                'id' => 'proposal_only',
                'label' => 'Proposal-Only Agent',
                'description' => 'Submit dry-run validated change proposals for human approval without direct writes.',
                'scopes' => array_values(array_unique($proposalScopes)),
            ],
            [
                'id' => 'read_only_auditor',
                'label' => 'Read-Only Auditor',
                'description' => 'Inspect content, schemas, config, access directory, and audit logs with zero writes.',
                'scopes' => array_values(array_unique($auditorScopes)),
            ],
        ];
    }

    private function hasOperation(string $operationName): bool
    {
        return $this->operationRegistry !== null && $this->operationRegistry->has($operationName);
    }

    /**
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null}
     */
    private static function extractObjectDiffArrays(mixed $rawDiff): array
    {
        if (!is_array($rawDiff)) {
            return ['before' => null, 'after' => null];
        }

        $before = null;
        if (is_array($rawDiff['before'] ?? null)) {
            $before = [];
            foreach ($rawDiff['before'] as $k => $v) {
                $before[(string) $k] = $v;
            }
        }

        $after = null;
        if (is_array($rawDiff['after'] ?? null)) {
            $after = [];
            foreach ($rawDiff['after'] as $k => $v) {
                $after[(string) $k] = $v;
            }
        }

        return [
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<string, string> $notices
     */
    private static function resolveStatusNotice(array $query, array $notices): ?string
    {
        $status = $query['status'] ?? null;
        if (!is_string($status)) {
            return null;
        }

        return $notices[$status] ?? null;
    }
}
