<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\HttpRequestContext;
use PhrameCms\User\Security\AuthenticatedActor;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles RBAC Role management (`/admin/roles*`) routes.
 */
final readonly class RoleAccessAdminController
{
    /** @var array<string, string> */
    private const array ROLE_STATUS_NOTICES = [
        'role_created' => 'Role created successfully.',
        'role_updated' => 'Role updated successfully.',
        'role_deleted' => 'Role deleted successfully.',
        'anonymous_role_initialized' => 'Anonymous role (role_anonymous) initialized with zero permissions (deny-all).',
        'anonymous_role_exists' => 'Anonymous role (role_anonymous) is already initialized.',
    ];

    public function __construct(
        private OperationBus $operationBus,
        private AdminResponderInterface $responder,
        private AccessControlCatalog $catalog,
        private DiffViewBuilder $diffViewBuilder = new DiffViewBuilder(),
        private ?PolicyEnforcerInterface $policyEnforcer = null,
    ) {}

    public function roles(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-roles-index')->toExecutionContext();
        $query = $request->getQueryParams();
        $editRoleId = RequestHelper::stringParam($query, 'edit_role');

        return $this->renderRolesPage(
            request: $request,
            context: $context,
            statusNotice: AccessControlCatalog::resolveStatusNotice($query, self::ROLE_STATUS_NOTICES),
            enforceReadPermission: true,
            editRoleId: $editRoleId !== '' ? $editRoleId : null,
        );
    }

    public function createRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-roles-create')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);

        $name = RequestHelper::stringParam($form, 'name');
        $label = RequestHelper::stringParam($form, 'label');
        $customPermissions = RequestHelper::stringParam($form, 'custom_permissions');
        $selectedPermissions = AccessControlCatalog::extractStringArray($form['permissions'] ?? null);
        $permissions = AccessControlCatalog::extractTokenList($selectedPermissions, $customPermissions);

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
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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

    public function initializeAnonymousRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-roles-initialize-anonymous')->toExecutionContext();

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'role.create',
                input: [
                    'id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
                    'name' => AccessControlCatalog::ANONYMOUS_ROLE_NAME,
                    'label' => AccessControlCatalog::ANONYMOUS_ROLE_LABEL,
                    'permissions' => [],
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (UserException $exception) {
            if ($this->isAnonymousRoleAlreadyPresent($context, $exception)) {
                return $this->responder->redirect('/admin/roles?status=anonymous_role_exists');
            }

            return $this->renderRolesPage(
                request: $request,
                context: $context,
                formErrors: [$exception->getMessage()],
                status: 422,
            );
        }

        return $this->responder->redirect('/admin/roles?status=anonymous_role_initialized');
    }

    public function updateRole(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-roles-update')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);

        $roleId = RequestHelper::stringParam($form, 'role_id');
        $label = RequestHelper::stringParam($form, 'label');
        $customPermissions = RequestHelper::stringParam($form, 'custom_permissions');
        $selectedPermissions = AccessControlCatalog::extractStringArray($form['permissions'] ?? null);
        $permissions = AccessControlCatalog::extractTokenList($selectedPermissions, $customPermissions);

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
            return $this->responder->forbidden($request, $exception->getMessage());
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
                formErrors: RequestHelper::extractValidationMessages($exception),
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
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff);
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
        $context = HttpRequestContext::fromRequest($request, 'admin-roles-delete')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $dryRun = RequestHelper::isTruthyFlag($form['dry_run'] ?? null);
        $roleId = RequestHelper::stringParam($form, 'role_id');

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
            return $this->responder->forbidden($request, $exception->getMessage());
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
                formErrors: RequestHelper::extractValidationMessages($exception),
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
            $diff = DiffViewBuilder::extractObjectDiffArrays($result->diff);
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
            $rawRoles = $this->catalog->loadRoles($context, throwOnForbidden: $enforceReadPermission);
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        }

        $roles = array_map(
            static fn(array $role): array => [
                ...$role,
                'is_system' => AccessControlCatalog::isProtectedSystemRole($role['id']),
            ],
            $rawRoles,
        );

        $hasAnonymousRole = false;
        foreach ($roles as $role) {
            if (AccessControlCatalog::isAnonymousRole($role['id'])) {
                $hasAnonymousRole = true;
                break;
            }
        }

        $entityBundles = $this->catalog->discoverEntityBundles($context);
        $permissionGroups = AccessControlCatalog::buildRolePermissionGroups(
            array_keys($entityBundles),
            $entityBundles,
        );
        $presetPermissions = AccessControlCatalog::flattenPermissionGroups($permissionGroups);

        $canAdministerRoles = $this->canAdministerRoles($context->actor);
        $canUpdateRole = $this->catalog->hasOperation('role.update');
        $editingRole = null;
        $isEditingAnonymousRole = false;
        $editPermissionGroups = $permissionGroups;
        $anonymousCustomPermissions = [];

        if ($editForm !== null) {
            $isEditingAnonymousRole = AccessControlCatalog::isAnonymousRole($editForm['role_id']);
            if ($isEditingAnonymousRole) {
                $editPermissionGroups = AccessControlCatalog::filterAnonymousRolePermissionGroups($permissionGroups);
                $partitioned = self::partitionPermissions(
                    AccessControlCatalog::extractTokenList($editForm['permissions'], $editForm['custom_permissions']),
                    $editPermissionGroups,
                );
                $editForm = [
                    'role_id' => $editForm['role_id'],
                    'label' => $editForm['label'],
                    'permissions' => $partitioned['selected'],
                    'custom_permissions' => implode("\n", $partitioned['custom']),
                ];
                $anonymousCustomPermissions = $partitioned['custom'];
            }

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
                    $isEditingAnonymousRole = AccessControlCatalog::isAnonymousRole($role['id']);
                    if ($isEditingAnonymousRole) {
                        $editPermissionGroups = AccessControlCatalog::filterAnonymousRolePermissionGroups($permissionGroups);
                    }
                    $partitioned = self::partitionPermissions($role['permissions'], $editPermissionGroups);
                    if ($isEditingAnonymousRole) {
                        $anonymousCustomPermissions = $partitioned['custom'];
                    }
                    $editForm = [
                        'role_id' => $role['id'],
                        'label' => $role['label'],
                        'permissions' => $partitioned['selected'],
                        'custom_permissions' => implode("\n", $partitioned['custom']),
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
                'has_anonymous_role' => $hasAnonymousRole,
                'permission_groups' => $permissionGroups,
                'edit_permission_groups' => $editPermissionGroups,
                'preset_permissions' => $presetPermissions,
                'capabilities' => [
                    'role_admin' => $canAdministerRoles,
                    'role_update' => $canUpdateRole,
                    'role_delete' => $this->catalog->hasOperation('role.delete'),
                ],
                'editing_role' => $editingRole,
                'is_editing_anonymous_role' => $isEditingAnonymousRole,
                'anonymous_custom_permissions' => $anonymousCustomPermissions,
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

    private function canAdministerRoles(ActorInterface $actor): bool
    {
        if ($this->policyEnforcer === null) {
            return true;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: 'role.create',
                requiredPermissions: ['role.admin'],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function isAnonymousRoleAlreadyPresent(ExecutionContext $context, UserException $exception): bool
    {
        foreach ($this->catalog->loadRoles($context, throwOnForbidden: false) as $role) {
            if (AccessControlCatalog::isAnonymousRole($role['id'])) {
                return true;
            }
        }

        return str_contains(
            $exception->getMessage(),
            sprintf('id "%s" already exists', AuthenticatedActor::ANONYMOUS_ROLE_ID),
        );
    }

    /**
     * @param list<string> $permissions
     * @param list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     items: list<array{value: string, description: string}>,
     * }> $permissionGroups
     *
     * @return array{selected: list<string>, custom: list<string>}
     */
    private static function partitionPermissions(array $permissions, array $permissionGroups): array
    {
        $presetLookup = array_fill_keys(
            AccessControlCatalog::flattenPermissionGroups($permissionGroups),
            true,
        );
        $selected = [];
        $custom = [];
        foreach ($permissions as $permission) {
            if (isset($presetLookup[$permission])) {
                $selected[] = $permission;
            } else {
                $custom[] = $permission;
            }
        }

        return [
            'selected' => $selected,
            'custom' => $custom,
        ];
    }
}
