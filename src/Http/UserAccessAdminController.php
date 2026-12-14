<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\HttpRequestContext;
use PhrameCms\User\Security\AuthenticatedActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles User Management (`/admin/users*`) and Account Self-Service (`/admin/account`) routes.
 */
final readonly class UserAccessAdminController
{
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

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private AccessControlCatalog $catalog,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
    ) {}

    public function users(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-users-index')->toExecutionContext();
        $query = $request->getQueryParams();

        return $this->renderUsersPage(
            request: $request,
            context: $context,
            statusNotice: AccessControlCatalog::resolveStatusNotice($query, self::USER_STATUS_NOTICES),
            enforceReadPermission: true,
        );
    }

    public function createUser(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-users-create')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);

        $username = RequestHelper::stringParam($form, 'username');
        $email = RequestHelper::stringParam($form, 'email');
        $password = is_string($form['password'] ?? null) ? $form['password'] : '';
        $active = array_key_exists('active', $form) ? RequestHelper::isTruthyFlag($form['active']) : true;
        $roleIds = AccessControlCatalog::extractTokenList($form['role_ids'] ?? null, RequestHelper::stringParam($form, 'custom_role_ids'));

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
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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
        $context = HttpRequestContext::fromRequest($request, 'admin-users-assign-role')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);

        $userId = RequestHelper::stringParam($form, 'user_id');
        $roleId = RequestHelper::stringParam($form, 'role_id');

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
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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
        $context = HttpRequestContext::fromRequest($request, 'admin-users-set-password')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);

        $userId = RequestHelper::stringParam($form, 'user_id');
        $password = is_string($form['password'] ?? null) ? $form['password'] : '';
        $revokeSessions = array_key_exists('revoke_sessions', $form)
            ? RequestHelper::isTruthyFlag($form['revoke_sessions'])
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
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderUsersPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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
        $context = HttpRequestContext::fromRequest($request, 'admin-users-update')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $userId = RequestHelper::stringParam($form, 'user_id');
        $email = RequestHelper::stringParam($form, 'email');
        $hasActive = array_key_exists('active', $form);
        $active = $hasActive ? RequestHelper::isTruthyFlag($form['active']) : true;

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
            return $this->responder->forbidden($request, $exception->getMessage());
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
                formErrors: RequestHelper::extractValidationMessages($exception),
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
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff);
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
        $context = HttpRequestContext::fromRequest($request, 'admin-users-revoke-role')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $userId = RequestHelper::stringParam($form, 'user_id');
        $roleId = RequestHelper::stringParam($form, 'role_id');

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
            return $this->responder->forbidden($request, $exception->getMessage());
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
                formErrors: RequestHelper::extractValidationMessages($exception),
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
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff);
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
        $context = HttpRequestContext::fromRequest($request, 'admin-account-index')->toExecutionContext();
        $query = $request->getQueryParams();

        return $this->renderAccountPage(
            request: $request,
            context: $context,
            statusNotice: AccessControlCatalog::resolveStatusNotice($query, self::ACCOUNT_STATUS_NOTICES),
        );
    }

    public function updateAccountPassword(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-account-password')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);

        $password = array_key_exists('new_password', $form)
            ? (is_string($form['new_password']) ? $form['new_password'] : '')
            : (is_string($form['password'] ?? null) ? $form['password'] : '');
        $revokeSessions = RequestHelper::isTruthyFlag($form['revoke_sessions'] ?? null);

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
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAccountPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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
                input: ['limit' => AccessControlCatalog::LIST_LIMIT],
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
                    'role_ids' => AccessControlCatalog::extractStringArray($rawUser['role_ids'] ?? null),
                    'created_at' => is_string($rawUser['created_at'] ?? null) ? $rawUser['created_at'] : '',
                    'updated_at' => is_string($rawUser['updated_at'] ?? null) ? $rawUser['updated_at'] : '',
                ];
            }
        } catch (AuthorizationException $exception) {
            if ($enforceReadPermission) {
                return $this->responder->forbidden($request, $exception->getMessage());
            }
        } catch (OperationNotFoundException) {
            $users = [];
        }

        $roles = $this->catalog->loadRoles($context, throwOnForbidden: false);
        $roleLabels = [];
        foreach ($roles as $role) {
            $roleLabels[$role['id']] = $role['label'] !== '' ? $role['label'] : $role['name'];
        }

        $assignableRoles = array_values(array_filter(
            $roles,
            static fn(array $role): bool => $role['id'] !== AuthenticatedActor::ANONYMOUS_ROLE_ID,
        ));

        $enrichedUsers = [];
        foreach ($users as $user) {
            $assignedLookup = array_fill_keys($user['role_ids'], true);
            $unassignedRoles = [];
            foreach ($assignableRoles as $role) {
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
                'roles' => $assignableRoles,
                'role_labels' => $roleLabels,
                'capabilities' => [
                    'user_update' => $this->catalog->hasOperation('user.update'),
                    'user_revoke_role' => $this->catalog->hasOperation('user.revoke_role'),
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
        $displayName = $this->catalog->resolveActorLabel($actorId, ActorType::Human->value) ?? $actorId;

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
}
