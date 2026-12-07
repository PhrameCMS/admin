<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Hexagonal response rendering contract for PhrameCMS Admin UI controllers.
 *
 * Strictly Twig-free so custom admin modules can depend on this interface
 * without coupling to any concrete template engine.
 */
interface AdminResponderInterface
{
    /**
     * Renders a template into an HTML PSR-7 response with active theme context.
     *
     * @param array<string, mixed> $context
     */
    public function html(string $template, array $context = [], int $status = 200): ResponseInterface;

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
    ): ResponseInterface;

    /**
     * Renders an error page with the given HTTP status code.
     */
    public function error(
        ServerRequestInterface $request,
        int $status,
        string $title,
        string $message,
    ): ResponseInterface;

    /**
     * Renders a standardized 403 Forbidden error page.
     */
    public function forbidden(
        ServerRequestInterface $request,
        string $message = 'You do not have permission to perform this action.',
        string $title = 'Permission Denied',
    ): ResponseInterface;

    /**
     * Creates a redirect response with no-store cache headers.
     */
    public function redirect(string $location, int $status = 302): ResponseInterface;
}
