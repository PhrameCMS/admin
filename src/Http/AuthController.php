<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Exception\AuthenticationException;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Security\SessionManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AuthController
{
    public const string DEFAULT_DASHBOARD_PATH = '/admin';
    public const string DEFAULT_LOGIN_PATH = '/admin/login';
    public const string DEFAULT_COOKIE_PATH = '/admin';

    public function __construct(
        private SessionAuthenticatorInterface $authenticator,
        private AdminResponder $responder,
        private int $sessionTtlSeconds = SessionManager::DEFAULT_TTL_SECONDS,
        private string $cookieName = SessionCookie::DEFAULT_NAME,
        private string $cookiePath = self::DEFAULT_COOKIE_PATH,
        private ?bool $secureCookie = null,
        private string $dashboardPath = self::DEFAULT_DASHBOARD_PATH,
        private string $loginPath = self::DEFAULT_LOGIN_PATH,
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
            'csrf_token' => '',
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
                    'csrf_token' => '',
                ],
                401,
            );
        }

        $maxAge = max(
            0,
            $issued->session->expiresAt->getTimestamp() - $issued->session->createdAt->getTimestamp(),
        );

        $cookieHeader = SessionCookie::buildSetCookieHeader(
            name: $this->cookieName,
            value: $issued->plaintextToken,
            maxAgeSeconds: $maxAge,
            path: $this->cookiePath,
            secure: $this->resolveSecureFlag($request),
        );

        return $this->responder
            ->redirect($this->dashboardPath)
            ->withHeader('Set-Cookie', $cookieHeader);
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
