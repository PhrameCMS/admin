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
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\User\Exception\UserException;
use PhrameCms\User\Http\HttpRequestContext;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * Handles scoped AI Agent Token governance (`/admin/agent-tokens*`) routes.
 */
final readonly class AgentTokenAdminController
{
    private const int MAX_TTL_HOURS = 87600;
    private const string DEFAULT_TTL_HOURS = '720';

    /** @var array<string, string> */
    private const array TOKEN_STATUS_NOTICES = [
        'token_revoked' => 'AI Agent Token revoked successfully.',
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
        private AccessControlCatalog $catalog,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    public function agentTokens(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-agent-tokens-index')->toExecutionContext();
        $query = $request->getQueryParams();

        return $this->renderAgentTokensPage(
            request: $request,
            context: $context,
            statusNotice: AccessControlCatalog::resolveStatusNotice($query, self::TOKEN_STATUS_NOTICES),
            enforceReadPermission: true,
        );
    }

    public function createAgentToken(ServerRequestInterface $request): ResponseInterface
    {
        $context = HttpRequestContext::fromRequest($request, 'admin-agent-tokens-create')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);

        $name = RequestHelper::stringParam($form, 'name');
        $selectedScopes = AccessControlCatalog::extractStringArray($form['scopes'] ?? null);
        $customScopes = RequestHelper::stringParam($form, 'custom_scopes');
        $scopes = AccessControlCatalog::extractTokenList($selectedScopes, $customScopes);

        $rawOnBehalfOf = RequestHelper::stringParam($form, 'on_behalf_of');
        $onBehalfOf = $rawOnBehalfOf !== '' ? $rawOnBehalfOf : $context->actor->id();

        $ttlHours = RequestHelper::stringParam($form, 'ttl_hours');
        $rawExpiresAt = RequestHelper::stringParam($form, 'expires_at');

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
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAgentTokensPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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
        $context = HttpRequestContext::fromRequest($request, 'admin-agent-tokens-revoke')->toExecutionContext();
        $form = RequestHelper::extractFormData($request);
        $tokenId = RequestHelper::stringParam($form, 'token_id');

        try {
            $this->operationBus->execute(new OperationRequest(
                operation: 'agent_token.revoke',
                input: [
                    'token_id' => $tokenId,
                ],
                context: $context,
            ));
        } catch (AuthorizationException $exception) {
            return $this->responder->forbidden($request, $exception->getMessage());
        } catch (ValidationException $exception) {
            return $this->renderAgentTokensPage(
                request: $request,
                context: $context,
                formErrors: RequestHelper::extractValidationMessages($exception),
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
        $users = $this->catalog->loadUserOptions($context);

        $tokens = [];
        try {
            $tokensResult = $this->operationBus->execute(new OperationRequest(
                operation: 'agent_token.list',
                input: ['limit' => AccessControlCatalog::LIST_LIMIT],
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
                return $this->responder->forbidden($request, $exception->getMessage());
            }
        } catch (OperationNotFoundException) {
            $tokens = [];
        }

        if ($issuedToken !== null && $issuedToken['on_behalf_of'] !== null) {
            $issuedToken['on_behalf_of_label'] = $this->catalog->resolveActorLabel(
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
            ? ($this->catalog->resolveActorLabel($selectedOnBehalfOf, ActorType::Human->value) ?? $selectedOnBehalfOf)
            : '';

        $entityTypes = $this->catalog->discoverEntityTypes($context);
        $scopeGroups = AccessControlCatalog::buildAgentScopeGroups($entityTypes);
        $scopePresets = AccessControlCatalog::buildAgentScopePresets($entityTypes);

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
                'preset_scopes' => AccessControlCatalog::flattenPermissionGroups($scopeGroups),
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
        $expiresAt = is_string($rawToken['expires_at'] ?? null) && $rawToken['expires_at'] !== ''
            ? $rawToken['expires_at']
            : null;
        $revokedAt = is_string($rawToken['revoked_at'] ?? null) && $rawToken['revoked_at'] !== ''
            ? $rawToken['revoked_at']
            : null;
        $lastUsedAt = is_string($rawToken['last_used_at'] ?? null) && $rawToken['last_used_at'] !== ''
            ? $rawToken['last_used_at']
            : null;
        $onBehalfOf = is_string($rawToken['on_behalf_of'] ?? null) && $rawToken['on_behalf_of'] !== ''
            ? $rawToken['on_behalf_of']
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
            'token_prefix' => is_string($rawToken['token_prefix'] ?? null) ? $rawToken['token_prefix'] : '',
            'scopes' => AccessControlCatalog::extractStringArray($rawToken['scopes'] ?? null),
            'on_behalf_of' => $onBehalfOf,
            'on_behalf_of_label' => $this->catalog->resolveActorLabel($onBehalfOf, ActorType::Human->value),
            'expires_at' => $expiresAt,
            'revoked_at' => $revokedAt,
            'last_used_at' => $lastUsedAt,
            'created_at' => is_string($rawToken['created_at'] ?? null) ? $rawToken['created_at'] : '',
            'status' => $status,
        ];
    }

    private static function buildStreamableHttpMcpSnippet(
        ServerRequestInterface $request,
        #[SensitiveParameter]
        string $plaintextToken,
    ): string {
        $uri = $request->getUri();
        $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'http';
        $host = $uri->getHost();
        $port = $uri->getPort();
        $origin = $host !== ''
            ? sprintf('%s://%s%s', $scheme, $host, $port !== null ? ':' . $port : '')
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

    private static function buildStdioMcpSnippet(
        #[SensitiveParameter]
        string $plaintextToken,
    ): string {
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
}
