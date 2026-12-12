<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Admin (`phramecms/admin`)

Server-rendered Admin UI module for **PhrameCMS** mounted at `/admin`, built on top of `phramecms/theme` and `phramecms/form`.

Provides a zero-Node, pure-PHP editorial and AI-governance control plane built strictly as a thin adapter over Core's `OperationBus`:

- **Authentication & One-Time Login** — CSRF-protected session login (`/admin/login`), single-use One-Time Login token flow (`GET /admin/login/one-time/{token}`, `POST /admin/login/one-time`), logout (`/admin/logout`), and self-service account password management (`/admin/account`)
- **Dashboard** (`/admin`) — Content/bundle overview, drafts awaiting review, recent AI Agent activity, denied RBAC attempts, and permission-filtered custom widgets
- **Content & Workflow** (`/admin/content`) — Dynamic CRUD forms auto-generated from live JSON Schemas via `phramecms/form` (all 12 built-in field types: `boolean`, `color`, `datetime`, `email`, `entity_reference`, `float`, `integer`, `json`, `slug`, `string`, `text`, `url` + multi-value cardinality), bulk actions, revision history & restore (Human vs. AI Agent attribution), and 1-click workflow transitions
- **Proposals Review Queue** (`/admin/proposals`, optional via `phramecms/proposal`) — Inspect structured diffs of AI-authored change proposals (`/admin/proposals/{id}`) and approve or reject them with human review attribution
- **Schema Builder** (`/admin/schema`) — Create and manage Entity Types, Bundles, Field Storages, and Field Instances (attach, detach, reorder) with `dry_run` previews
- **Appearance** (`/admin/appearance`) — Manage Admin themes/branding (`admin.settings`) and, when public `SiteThemeInterface` themes are installed, Public Site themes (`site.settings`)
- **Config & Snapshots** (`/admin/config`) — Inspect `config.diff`, preview `config.import` (`dry_run`), export to `config/sync/`, and roll back snapshots
- **Access & AI Governance** — Manage Users (`/admin/users`), Roles (`/admin/roles`), scoped AI Agent Tokens with ready-to-copy MCP client snippets (`/admin/agent-tokens`), and filter the immutable Audit Log (`/admin/audit`)

## Installation

```bash
composer require phramecms/admin
```

Optionally install `phramecms/proposal` to enable the `/admin/proposals` review queue:

```bash
composer require phramecms/proposal
```

## Quick Start

Register `AdminModule` in your PhrameCMS `Kernel` alongside its required modules, boot the kernel, and dispatch incoming PSR-7 requests through `HttpKernel`:

```php
<?php

declare(strict_types=1);

use PhrameCms\Admin\AdminModule;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ServerRequestInterface;

$kernel = new Kernel([
    new DatabaseModule('sqlite:' . __DIR__ . '/var/phrame.sqlite'),
    new ConfigModule(),
    new RoutingModule(),
    new UserModule(),
    new EntityModule(),
    new ThemeModule(),
    new FormModule(),
    new AdminModule(
        cacheDir: __DIR__ . '/var/cache/twig-admin',
        templateOverridePaths: [__DIR__ . '/templates/admin'],
        assetsOverrideDir: __DIR__ . '/assets/admin',
        brandName: 'My CMS',
    ),
]);
$kernel->boot();

/** @var HttpKernel $httpKernel */
$httpKernel = $kernel->container()->get(HttpKernel::class);

/** @var ServerRequestInterface $request */
$response = $httpKernel->handle($request);
```

## Architecture, Encapsulation & Public Contracts

`phramecms/admin` has zero direct `twig/twig` dependency. All template rendering, Twig filter scoping (`TemplateFilterProviderInterface`, tag `phrame.template_filter_provider`), theme registries, extension asset registries, and hardened static asset serving are delegated to `phramecms/theme` (`PhrameCms\Theme\Contract\TemplateRendererInterface`), and all schema-driven form mapping, view building, and field widget contracts (`FieldFormWidgetInterface`, tag `phrame.field_widget`) live in `phramecms/form`.

Downstream modules can extend the Admin UI through 6 public, Twig-free contracts in `PhrameCms\Admin\Contract\*`:

| Contract | DI Service Tag / Binding | Purpose |
| :--- | :--- | :--- |
| `AdminMenuProviderInterface` | `phrame.admin_menu` | Contributes permission-filtered navigation items (`AdminMenuItem`) to the Admin sidebar |
| `AdminDashboardWidgetInterface` | `phrame.admin_dashboard_widget` | Contributes permission-filtered KPI cards and/or template partial cards to `/admin` |
| `AdminThemeInterface` | `phrame.admin_theme` | Registers custom Admin UI themes discovered by `AdminModule::THEME_REGISTRY_SERVICE` |
| `AdminTemplateNamespaceProviderInterface` | `phrame.admin_template_namespace` | Exposes module template namespaces (e.g. `@my_module/...`) to the Admin renderer |
| `AdminAssetProviderInterface` | `phrame.admin_asset_provider` | Registers module/widget CSS & JS assets served under `/admin/assets/ext/{namespace}/{file}` |
| `AdminResponderInterface` | Service alias (`AdminResponder`) | Renders Admin HTML pages (`renderPage`, `html`), error/403 pages, and `no-store` redirects for custom admin controllers |

Custom admin routes can use `PhrameCms\Admin\Routing\AdminRoute::get()` / `AdminRoute::post()` so `SessionAuthMiddleware` and CSRF protection are applied consistently under `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE`.

## Requirements

- PHP `^8.5`
- `phramecms/core`, `phramecms/routing`, `phramecms/user`, `phramecms/entity`, `phramecms/config`, `phramecms/theme`, `phramecms/form`
- PSR interfaces: `psr/clock`, `psr/container`, `psr/http-factory`, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`
- Optional (`suggest`): `phramecms/proposal` for the `/admin/proposals` review queue

## Verification

All checks run in-process via `HttpKernel` and `InMemoryConnection` (no external database or web server required):

```bash
composer check
```

`composer check` runs:
- `composer lint` — PHP syntax checks across `src/` and `tests/`
- `composer stan` — PHPStan max-level static analysis
- `composer cs:check` — PER-CS / PHP-CS-Fixer style check (`composer cs:fix` to auto-fix)
- `composer test` — PHPUnit unit & integration test suite

## License

MIT
