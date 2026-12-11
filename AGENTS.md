# AGENTS.md — `PhrameCMS/admin`

## Repository Role
`phramecms/admin` provides the optional, server-rendered Admin UI (`/admin`) for PhrameCMS built on top of `phramecms/theme` and `phramecms/form`:
- Dynamic, JSON-Schema-driven content CRUD & editorial workflow review (AI drafts → human review & publish)
- Interactive Schema Builder (`entity_type.create`, `bundle.create`, `field_storage.create`, `field_instance.attach`) with `dry_run` previews
- Configuration Sync (`config.diff`, `config.export`, `config.import --dry-run`, `config.rollback`)
- Appearance settings for Admin themes (`admin.settings`) and optional Public Site themes (`site.settings` when `SiteThemeInterface` themes are installed)
- Users, Roles, scoped AI Agent Token governance, and filterable Immutable Audit Log viewer
- Extensible admin navigation (`AdminMenuProviderInterface` tagged `phrame.admin_menu`), dashboard widgets (`AdminDashboardWidgetInterface`), admin themes (`AdminThemeInterface`), and Admin-scoped form widgets (`AdminMarkdownFieldWidget`, `AdminJsonFieldWidget`)

## Architecture & Strict Boundaries
- **Thin Adapter over `OperationBus`**: 100% of CMS reads and mutations MUST execute through `PhrameCms\Core\Operation\OperationBus` as the authenticated `ActorType::Human` actor. NEVER query database tables directly or duplicate validation/RBAC logic!
- **Zero Direct Twig Imports**: `phramecms/admin` has NO direct dependency on `twig/twig`. All template rendering, Twig filter registration (`TemplateFilterProviderInterface`), theme registries (`ThemeRegistry<AdminThemeInterface>`), extension asset registries (`AssetRegistry`), and hardened static asset serving (`StaticAssetResponder`) are delegated to `phramecms/theme`. `Twig\*` MUST NEVER appear anywhere in `admin/src/`.
- **Shared Form Engine (`phramecms/form`)**: All form schema mapping (`SchemaFormMapper`), view building (`FormViewBuilder`), widget contracts (`FieldFormWidgetInterface`, `ContextAwareFieldFormWidgetInterface`, `RepeaterItemFieldFormWidgetInterface`), entity reference option resolution (`EntityReferenceOptionResolver`), and generic form progressive enhancement (`form.js` served at `/admin/assets/ext/form/form.js`) live in `phramecms/form`.
- **Strict DI Surface Isolation**: Admin's theme registry, asset registry, template renderer, form mapper, and form view builder are registered strictly under named `AdminModule::*_SERVICE` IDs with `scope: 'admin'` and MUST NEVER overwrite `ThemeModule`'s `TemplateRendererInterface` alias or `FormModule`'s site-scoped singletons.
- **Browser Security (Non-Negotiable)**:
  - Twig HTML auto-escaping (`autoescape: 'html'`) and `strict_variables: true` MUST remain enabled; NEVER pass untrusted user/AI content through `|raw`.
  - All protected `/admin/*` routes MUST declare `meta['auth'] = 'session'` and use `PhrameCms\User\Http\SessionAuthMiddleware` (with per-session CSRF verification on every `POST`). NEVER share admin session cookies with `/api/v1/*` or `/mcp`.
  - Serve clean self-contained CSS/JS assets from `/admin/assets/*` with zero external CDN requests and strict security headers (`Content-Security-Policy: default-src 'self'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `Cache-Control: no-store` on authenticated HTML).
- **Non-Goals**:
  - Public frontend site routing/rendering (owned by `phramecms/theme` and user site themes/modules)
  - Node.js / npm build steps or external CDN assets

## Dependencies
- `phramecms/core`, `phramecms/routing`, `phramecms/user`, `phramecms/entity`, `phramecms/config` (`^0.2` / `^0.2.1`)
- `phramecms/theme`, `phramecms/form` (`^0.3`)

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Admin\` -> `src/`, tests: `PhrameCms\Admin\Tests\` -> `tests/`.
- All HTTP & rendering tests MUST run in-process via `HttpKernel` + `InMemoryConnection` (zero external DB or live web server required).

## Workflow & Verification
1. Pick issues with `status/ready` + zero open GitHub issue blockers.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>` (or `chore/...`), implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
