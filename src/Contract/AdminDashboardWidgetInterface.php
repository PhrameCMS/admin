<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;

/**
 * Allows custom modules to contribute permission-filtered KPI cards and/or
 * server-rendered template partial cards (via module template namespaces)
 * to the `/admin` Dashboard.
 *
 * Strictly Twig-free: implementations return template names and plain context
 * arrays rather than concrete template engine types.
 */
interface AdminDashboardWidgetInterface
{
    public const string SERVICE_TAG = 'phrame.admin_dashboard_widget';

    /**
     * Unique widget identifier (e.g. `acme.analytics.overview`).
     */
    public function id(): string;

    /**
     * Display heading rendered for the widget card.
     */
    public function title(): string;

    /**
     * Sort weight (lower numbers render first; ties broken by title then id).
     */
    public function weight(): int;

    /**
     * Optional RBAC permission required to view this widget.
     * Return null to render for all authenticated admin users.
     */
    public function requiredPermission(): ?string;

    /**
     * Optional KPI metric items contributed to the Dashboard KPI grid.
     *
     * Each item's optional `href` is strictly validated as a safe relative `/` path
     * or `http(s)://` URL; unsafe schemes are suppressed.
     *
     * @return list<array{
     *     label: string,
     *     value: string|int|float,
     *     href?: ?string,
     *     link_label?: ?string,
     * }>
     */
    public function kpiItems(ActorInterface $actor, ExecutionContext $context): array;

    /**
     * Optional namespaced Twig partial template (e.g. `@my_module/dashboard/panel.html.twig`)
     * rendered inside a Dashboard card. Return null for KPI-only widgets.
     */
    public function template(): ?string;

    /**
     * Template context passed to {@see self::template()} when non-null.
     *
     * @return array<string, mixed>
     */
    public function templateContext(ActorInterface $actor, ExecutionContext $context): array;
}
