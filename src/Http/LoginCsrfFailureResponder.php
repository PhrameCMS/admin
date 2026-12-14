<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Internal\AdminCsrfRejectionScope;
use PhrameCms\Routing\Contract\CsrfFailureResponderInterface;
use PhrameCms\Routing\Http\ProblemDetails;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Renders a browser-friendly 403 HTML error page for Admin login/one-time CSRF failures
 * when the request prefers text/html, while preserving RFC 9457 application/problem+json
 * for JSON/API/non-HTML clients.
 */
final readonly class LoginCsrfFailureResponder implements CsrfFailureResponderInterface
{
    public const string HTML_ERROR_TITLE = 'Forbidden';
    public const string HTML_ERROR_MESSAGE = 'Your sign-in session or security token expired. Please try again.';
    public const string BACK_LABEL = 'Back to Sign In';
    public const string REFERRER_POLICY_NO_REFERRER = 'no-referrer';

    private const string Q_VALUE_PATTERN = '/\Aq\s*=\s*(1(?:\.0{1,3})?|0(?:\.[0-9]{1,3})?)\z/i';

    public function __construct(
        private AdminResponderInterface $responder,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private string $loginPath = AuthController::DEFAULT_LOGIN_PATH,
    ) {}

    public function respond(ServerRequestInterface $request): ResponseInterface
    {
        AdminCsrfRejectionScope::markRejected();

        if (self::prefersHtml($request)) {
            return $this->responder
                ->html(
                    'error.html.twig',
                    [
                        'page_title' => self::HTML_ERROR_TITLE,
                        'status_code' => 403,
                        'error_title' => self::HTML_ERROR_TITLE,
                        'error_message' => self::HTML_ERROR_MESSAGE,
                        'back_path' => $this->loginPath,
                        'back_label' => self::BACK_LABEL,
                    ],
                    403,
                )
                ->withHeader('Cache-Control', CsrfMiddleware::CACHE_CONTROL_NO_STORE)
                ->withHeader('Referrer-Policy', self::REFERRER_POLICY_NO_REFERRER);
        }

        $path = $request->getUri()->getPath();
        $problem = new ProblemDetails(
            type: CsrfMiddleware::FORBIDDEN_TYPE,
            title: 'Forbidden',
            status: 403,
            detail: 'Invalid or missing CSRF token.',
            instance: $path !== '' ? $path : null,
        );

        return (new ProblemDetailsResponder($this->responseFactory, $this->streamFactory))
            ->createResponse($problem, ['Cache-Control' => CsrfMiddleware::CACHE_CONTROL_NO_STORE]);
    }

    private static function prefersHtml(ServerRequestInterface $request): bool
    {
        $accept = trim($request->getHeaderLine('Accept'));
        if ($accept === '') {
            return false;
        }

        $htmlQuality = 0.0;
        $jsonQuality = 0.0;

        foreach (explode(',', $accept) as $rawRange) {
            $parts = explode(';', trim($rawRange));
            $mediaType = strtolower(trim($parts[0]));

            $quality = self::parseQuality($parts);
            if ($mediaType === 'text/html') {
                $htmlQuality = max($htmlQuality, $quality);
            } elseif ($mediaType === 'application/json' || $mediaType === 'application/problem+json') {
                $jsonQuality = max($jsonQuality, $quality);
            }
        }

        return $htmlQuality > 0.0 && $htmlQuality >= $jsonQuality;
    }

    /**
     * @param list<string> $parts
     */
    private static function parseQuality(array $parts): float
    {
        for ($i = 1, $count = count($parts); $i < $count; $i++) {
            $param = trim($parts[$i]);
            if (preg_match(self::Q_VALUE_PATTERN, $param, $matches) === 1) {
                return (float) $matches[1];
            }
        }

        return 1.0;
    }
}
