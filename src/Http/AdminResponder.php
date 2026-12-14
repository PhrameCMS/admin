<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminResponderInterface;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Internal\AdminLoggedExceptionScope;
use PhrameCms\Admin\Internal\AdminLogPathSanitizer;
use PhrameCms\Admin\Navigation\AdminMenuBuilder;
use PhrameCms\Admin\Theme\AdminSettingsResolver;
use PhrameCms\Admin\Theme\DefaultAdminTheme;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Theme\Asset\AssetRegistry;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface;
use PhrameCms\Theme\ThemeRegistry;
use PhrameCms\User\Http\BearerAuthMiddleware;
use PhrameCms\User\Http\SessionAuthMiddleware;
use PhrameCms\User\Model\UserSession;
use PhrameCms\User\Security\ActorLabelResolver;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

final readonly class AdminResponder implements AdminResponderInterface
{
    public const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    public const string DEFAULT_BRAND_NAME = 'PhrameCMS';
    public const string LOG_CHANNEL = 'admin';

    private AdminThemeInterface $theme;
    private string $brandName;

    /**
     * @param ThemeRegistry<SiteThemeInterface>|null $siteThemeRegistry
     */
    public function __construct(
        private TemplateRendererInterface $renderer,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private AdminMenuBuilder $menuBuilder,
        ?AdminThemeInterface $theme = null,
        string $brandName = self::DEFAULT_BRAND_NAME,
        private ?AdminSettingsResolver $settingsResolver = null,
        private ?ActorLabelResolver $actorLabelResolver = null,
        private ?AssetRegistry $assetRegistry = null,
        private ?LoggerChannelFactoryInterface $loggerFactory = null,
        private ?ThemeRegistry $siteThemeRegistry = null,
    ) {
        $this->theme = $theme ?? new DefaultAdminTheme();
        $trimmedBrand = trim($brandName);
        $this->brandName = $trimmedBrand !== '' ? $trimmedBrand : self::DEFAULT_BRAND_NAME;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function html(string $template, array $context = [], int $status = 200): ResponseInterface
    {
        return $this->renderHtmlResponse($template, $context, $status, currentPath: null);
    }

    /**
     * Renders an authenticated admin page wrapped with shared layout context
     * (navigation filtered by actor permissions, actor identity, CSRF token,
     * optional breadcrumbs, optional topbar page actions, and active theme).
     *
     * @param array<string, mixed> $context
     * @param list<array{label: string, href?: ?string}> $breadcrumbs
     * @param list<array{label: string, href: string, variant?: string, icon?: ?string}> $pageActions
     */
    public function renderPage(
        ServerRequestInterface $request,
        string $template,
        string $pageTitle,
        array $context = [],
        int $status = 200,
        array $breadcrumbs = [],
        array $pageActions = [],
    ): ResponseInterface {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        $actor = $actorAttr instanceof ActorInterface ? $actorAttr : null;

        $sessionAttr = $request->getAttribute(SessionAuthMiddleware::SESSION_ATTRIBUTE);
        $session = $sessionAttr instanceof UserSession ? $sessionAttr : null;

        $currentPath = $request->getUri()->getPath();

        $shared = [
            'page_title' => $pageTitle,
            'current_path' => $currentPath,
            'csrf_token' => $session !== null ? $session->csrfToken : '',
            'actor' => $actor !== null ? [
                'id' => $actor->id(),
                'type' => $actor->type()->value,
                'display_name' => $this->resolveActorDisplayName($actor),
            ] : null,
            'nav_groups' => $actor !== null ? $this->menuBuilder->buildForActor($actor, $currentPath) : [],
            'breadcrumbs' => $breadcrumbs,
            'page_actions' => $pageActions,
            'has_public_site' => $this->siteThemeRegistry !== null && !$this->siteThemeRegistry->isEmpty(),
        ];

        $routeAttr = $request->getAttribute(HttpKernel::ROUTE_ATTRIBUTE);
        $route = $routeAttr instanceof Route ? $routeAttr : null;

        return $this->renderHtmlResponse(
            $template,
            array_merge($shared, $context),
            $status,
            currentPath: $currentPath,
            route: $route,
        );
    }

    public function error(
        ServerRequestInterface $request,
        int $status,
        string $title,
        string $message,
    ): ResponseInterface {
        $actorAttr = $request->getAttribute(BearerAuthMiddleware::ACTOR_ATTRIBUTE);
        $isAuthenticated = $actorAttr instanceof ActorInterface;

        return $this->html(
            'error.html.twig',
            [
                'page_title' => $title,
                'status_code' => $status,
                'error_title' => $title,
                'error_message' => $message,
                'back_path' => $isAuthenticated ? '/admin' : '/admin/login',
                'back_label' => $isAuthenticated ? 'Back to Dashboard' : 'Back to Sign In',
            ],
            $status,
        );
    }

    public function forbidden(
        ServerRequestInterface $request,
        string $message = 'You do not have permission to perform this action.',
        string $title = 'Permission Denied',
    ): ResponseInterface {
        $resolvedMessage = trim($message) !== ''
            ? $message
            : 'You do not have permission to perform this action.';
        $resolvedTitle = trim($title) !== ''
            ? $title
            : 'Permission Denied';

        return $this->error(
            request: $request,
            status: 403,
            title: $resolvedTitle,
            message: $resolvedMessage,
        );
    }

    public function redirect(string $location, int $status = 302): ResponseInterface
    {
        return $this->responseFactory
            ->createResponse($status)
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderHtmlResponse(
        string $template,
        array $context,
        int $status,
        ?string $currentPath,
        ?Route $route = null,
    ): ResponseInterface {
        [$themeContext, $activeThemePaths] = $this->resolveThemePresentation($currentPath);
        $mergedContext = array_merge(['theme' => $themeContext], $context);

        try {
            $body = $activeThemePaths !== null && $this->renderer instanceof ThemeAwareTemplateRendererInterface
                ? $this->renderer->renderWithThemePaths($template, $mergedContext, $activeThemePaths)
                : $this->renderer->render($template, $mergedContext);
        } catch (Throwable $exception) {
            if ($this->loggerFactory !== null) {
                $logContext = [
                    'exception' => $exception,
                    'template' => $template,
                ];
                if ($currentPath !== null) {
                    $logContext['http_path'] = AdminLogPathSanitizer::sanitize($currentPath, $route);
                }
                if ($route !== null) {
                    $logContext['route'] = $route->name;
                }

                $this->loggerFactory->channel(self::LOG_CHANNEL)->error(
                    'Failed to render admin template.',
                    $logContext,
                );
                AdminLoggedExceptionScope::markLogged($exception);
            }

            throw $exception;
        }

        return $this->responseFactory
            ->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE)
            ->withBody($this->streamFactory->createStream($body));
    }

    /**
     * @return array{
     *     0: array{
     *         id: string,
     *         label: string,
     *         brand_name: string,
     *         color_scheme: string,
     *         accent: string,
     *         stylesheets: list<string>,
     *         scripts: list<string>,
     *         variables: array<string, mixed>,
     *     },
     *     1: list<string>|null,
     * }
     */
    private function resolveThemePresentation(?string $currentPath = null): array
    {
        if ($this->settingsResolver !== null) {
            $settings = $this->settingsResolver->settings();
            $theme = $this->settingsResolver->resolveTheme($settings);
            $brandName = $settings->brandName;
            $colorScheme = $settings->colorScheme;
            $accent = $settings->accent;
            $activeThemePaths = $theme->templatePaths();
        } else {
            $theme = $this->theme;
            $brandName = $this->brandName;
            $colorScheme = AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME;
            $accent = AdminSettingsSchemaProvider::DEFAULT_ACCENT;
            $activeThemePaths = null;
        }

        $stylesheets = $theme->stylesheets();
        $scripts = $theme->scripts();

        if ($this->assetRegistry !== null && $currentPath !== null) {
            foreach ($this->assetRegistry->stylesheetsForPath($currentPath) as $url) {
                if (!in_array($url, $stylesheets, true)) {
                    $stylesheets[] = $url;
                }
            }

            foreach ($this->assetRegistry->scriptsForPath($currentPath) as $url) {
                if (!in_array($url, $scripts, true)) {
                    $scripts[] = $url;
                }
            }
        }

        return [
            [
                'id' => $theme->id(),
                'label' => $theme->label(),
                'brand_name' => $brandName,
                'color_scheme' => $colorScheme,
                'accent' => $accent,
                'stylesheets' => $stylesheets,
                'scripts' => $scripts,
                'variables' => $theme->variables(),
            ],
            $activeThemePaths,
        ];
    }

    private function resolveActorDisplayName(ActorInterface $actor): string
    {
        if ($this->actorLabelResolver !== null) {
            return $this->actorLabelResolver->resolveActor($actor);
        }

        if ($actor instanceof DisplayableInterface) {
            $label = trim($actor->displayLabel());
            if ($label !== '') {
                return $label;
            }
        }

        return $actor->id();
    }
}
