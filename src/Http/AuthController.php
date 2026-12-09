<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use DateTimeInterface;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Exception\AuthenticationException;
use PhrameCms\User\Exception\TokenExpiredException;
use PhrameCms\User\Exception\TokenRevokedException;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Security\ActorLabelResolver;
use PhrameCms\User\Security\SessionManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AuthController
{
    public const string DEFAULT_DASHBOARD_PATH = '/admin';
    public const string DEFAULT_LOGIN_PATH = '/admin/login';
    public const string DEFAULT_ONE_TIME_LOGIN_PATH = '/admin/login/one-time';
    public const string DEFAULT_COOKIE_PATH = '/admin';

    public function __construct(
        private SessionAuthenticatorInterface $authenticator,
        private AdminResponderInterface $responder,
        private int $sessionTtlSeconds = SessionManager::DEFAULT_TTL_SECONDS,
        private string $cookieName = SessionCookie::DEFAULT_NAME,
        private string $cookiePath = self::DEFAULT_COOKIE_PATH,
        private ?bool $secureCookie = null,
        private string $dashboardPath = self::DEFAULT_DASHBOARD_PATH,
        private string $loginPath = self::DEFAULT_LOGIN_PATH,
        private ?OneTimeLoginManagerInterface $oneTimeLoginManager = null,
        private ?ActorLabelResolver $actorLabelResolver = null,
    ) {}

    public function loginForm(ServerRequestInterface $request): ResponseInterface
    {
        $rawToken = $this->extractSessionToken($request);
        $clearStaleCookie = false;

        if ($rawToken !== null) {
            try {
                $this->authenticator->authenticate($rawToken);

                return $this->responder->redirect($this->dashboardPath);
            } catch (AuthenticationException) {
                $clearStaleCookie = true;
            }
        }

        $response = $this->responder->html('login.html.twig', [
            'page_title' => 'Sign in',
            'username' => '',
            'error' => null,
            'csrf_token' => self::extractCsrfToken($request),
        ]);

        if ($clearStaleCookie) {
            $response = $response->withHeader(
                'Set-Cookie',
                SessionCookie::clearCookieHeader(
                    name: $this->cookieName,
                    path: $this->cookiePath,
                    secure: $this->resolveSecureFlag($request),
                ),
            );
        }

        return $response;
    }

    public function loginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $form = self::extractFormData($request);
        $rawUsername = $form['username'] ?? null;
        $rawPassword = $form['password'] ?? null;

        $username = is_string($rawUsername) ? trim($rawUsername) : '';
        $password = is_string($rawPassword) ? $rawPassword : '';

        try {
            $issued = $this->authenticator->loginWithPassword(
                username: $username,
                password: $password,
                ttlSeconds: $this->sessionTtlSeconds,
            );
        } catch (AuthenticationException) {
            return $this->responder->html(
                'login.html.twig',
                [
                    'page_title' => 'Sign in',
                    'username' => $username,
                    'error' => 'Invalid username or password.',
                    'csrf_token' => self::extractCsrfToken($request),
                ],
                401,
            );
        }

        $maxAge = max(
            0,
            $issued->session->expiresAt->getTimestamp() - $issued->session->createdAt->getTimestamp(),
        );

        $secure = $this->resolveSecureFlag($request);
        $cookieHeader = SessionCookie::buildSetCookieHeader(
            name: $this->cookieName,
            value: $issued->plaintextToken,
            maxAgeSeconds: $maxAge,
            path: $this->cookiePath,
            secure: $secure,
        );
        $clearCsrfHeader = CsrfMiddleware::clearCookieHeader(
            path: $this->cookiePath,
            secure: $secure,
        );

        return $this->responder
            ->redirect($this->dashboardPath)
            ->withHeader('Set-Cookie', $cookieHeader)
            ->withAddedHeader('Set-Cookie', $clearCsrfHeader);
    }

    public function logout(ServerRequestInterface $request): ResponseInterface
    {
        $rawToken = $this->extractSessionToken($request);

        if ($rawToken !== null) {
            $this->authenticator->logout($rawToken);
        }

        $clearHeader = SessionCookie::clearCookieHeader(
            name: $this->cookieName,
            path: $this->cookiePath,
            secure: $this->resolveSecureFlag($request),
        );

        return $this->responder
            ->redirect($this->loginPath)
            ->withHeader('Set-Cookie', $clearHeader);
    }

    public function oneTimeLoginForm(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->oneTimeLoginManager === null) {
            return $this->oneTimeLoginErrorResponse(
                'One-time login is currently unavailable. Please sign in with your password.',
                400,
            );
        }

        $rawToken = self::extractRouteParam($request, 'token');
        if ($rawToken === '') {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link is invalid or unavailable. Please sign in normally or request a new link.',
                400,
            );
        }

        try {
            $token = $this->oneTimeLoginManager->peek($rawToken);
        } catch (TokenExpiredException) {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link has expired. Please request a new link.',
                410,
            );
        } catch (TokenRevokedException) {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link has already been used. Please request a new link.',
                410,
            );
        } catch (AuthenticationException) {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link is invalid or unavailable. Please sign in normally or request a new link.',
                400,
            );
        }

        $displayLabel = $this->actorLabelResolver !== null
            ? $this->actorLabelResolver->resolve($token->userId, ActorType::Human->value)
            : $token->userId;

        return $this->responder
            ->html('login_one_time.html.twig', [
                'page_title' => 'One-time sign in',
                'valid' => true,
                'error' => null,
                'token' => $rawToken,
                'csrf_token' => self::extractCsrfToken($request),
                'username' => $displayLabel,
                'expires_at' => $token->expiresAt->format(DateTimeInterface::ATOM),
                'login_path' => $this->loginPath,
                'submit_path' => self::DEFAULT_ONE_TIME_LOGIN_PATH,
            ])
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL)
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function oneTimeLoginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->oneTimeLoginManager === null) {
            return $this->oneTimeLoginErrorResponse(
                'One-time login is currently unavailable. Please sign in with your password.',
                400,
            );
        }

        $form = self::extractFormData($request);
        $rawToken = $form['token'] ?? null;
        $token = is_string($rawToken) ? trim($rawToken) : '';

        if ($token === '') {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link is invalid or unavailable. Please sign in normally or request a new link.',
                400,
            );
        }

        try {
            $redeemed = $this->oneTimeLoginManager->redeem($token, $this->sessionTtlSeconds);
        } catch (TokenExpiredException) {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link has expired. Please request a new link.',
                410,
            );
        } catch (TokenRevokedException) {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link has already been used. Please request a new link.',
                410,
            );
        } catch (AuthenticationException) {
            return $this->oneTimeLoginErrorResponse(
                'This one-time login link is invalid or unavailable. Please sign in normally or request a new link.',
                400,
            );
        }

        $maxAge = max(
            0,
            $redeemed->session->session->expiresAt->getTimestamp() - $redeemed->session->session->createdAt->getTimestamp(),
        );

        $secure = $this->resolveSecureFlag($request);
        $cookieHeader = SessionCookie::buildSetCookieHeader(
            name: $this->cookieName,
            value: $redeemed->session->plaintextToken,
            maxAgeSeconds: $maxAge,
            path: $this->cookiePath,
            secure: $secure,
        );
        $clearCsrfHeader = CsrfMiddleware::clearCookieHeader(
            path: $this->cookiePath,
            secure: $secure,
        );

        $targetPath = $this->resolveSafeRedirectTarget($redeemed->token->redirectPath);

        return $this->responder
            ->redirect($targetPath, 303)
            ->withHeader('Set-Cookie', $cookieHeader)
            ->withAddedHeader('Set-Cookie', $clearCsrfHeader)
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL)
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function oneTimeLoginErrorResponse(string $message, int $status): ResponseInterface
    {
        return $this->responder
            ->html(
                'login_one_time.html.twig',
                [
                    'page_title' => 'One-time sign in',
                    'valid' => false,
                    'error' => $message,
                    'token' => '',
                    'csrf_token' => '',
                    'username' => '',
                    'expires_at' => null,
                    'login_path' => $this->loginPath,
                    'submit_path' => self::DEFAULT_ONE_TIME_LOGIN_PATH,
                ],
                $status,
            )
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL)
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function resolveSafeRedirectTarget(?string $redirectPath): string
    {
        if (
            $redirectPath === null
            || $redirectPath === ''
            || !str_starts_with($redirectPath, '/')
            || str_starts_with($redirectPath, '//')
            || str_contains($redirectPath, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $redirectPath) === 1
        ) {
            return $this->dashboardPath;
        }

        $prefix = rtrim($this->dashboardPath, '/');
        if ($prefix === '' || $redirectPath === $prefix || str_starts_with($redirectPath, $prefix . '/')) {
            return $redirectPath;
        }

        return $this->dashboardPath;
    }

    private static function extractRouteParam(ServerRequestInterface $request, string $name): string
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        if (!is_array($params)) {
            return '';
        }

        $value = $params[$name] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private static function extractCsrfToken(ServerRequestInterface $request): string
    {
        $token = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);

        return is_string($token) ? $token : '';
    }

    private function extractSessionToken(ServerRequestInterface $request): ?string
    {
        $cookies = $request->getCookieParams();
        $raw = $cookies[$this->cookieName] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function resolveSecureFlag(ServerRequestInterface $request): bool
    {
        if ($this->secureCookie !== null) {
            return $this->secureCookie;
        }

        return strtolower($request->getUri()->getScheme()) === 'https';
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
}
