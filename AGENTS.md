# AGENTS.md — `PhrameCMS/admin`

## Repository Role
`phramecms/admin` provides the optional, server-rendered **Twig** Admin UI (`/admin`) for PhrameCMS:
- Dynamic, JSON-Schema-driven content CRUD & editorial workflow review (AI drafts → human review & publish)
- Interactive Schema Builder (`entity_type.create`, `bundle.create`, `field_storage.create`, `field_instance.attach`) with `dry_run` previews
- Configuration Sync (`config.diff`, `config.export`, `config.import --dry-run`, `config.rollback`)
- Users, Roles, scoped AI Agent Token governance, and filterable Immutable Audit Log viewer
- Extensible admin navigation (`AdminMenuProviderInterface` tagged `phrame.admin_menu`)

## Architecture & Strict Boundaries
- **Thin Adapter over `OperationBus`**: 100% of CMS reads and mutations MUST execute through `PhrameCms\Core\Operation\OperationBus` as the authenticated `ActorType::Human` actor. NEVER query database tables directly or duplicate validation/RBAC logic!
- **Hexagonal Twig Encapsulation**: `twig/twig` (`^3.30`) is strictly an internal rendering engine behind `PhrameCms\Admin\Contract\TemplateRendererInterface` (`PhrameCms\Admin\Bridge\TwigTemplateRenderer`). `Twig\*` types MUST NEVER appear in `PhrameCms\Admin\Contract\*`.
- **Browser Security (Non-Negotiable)**:
  - Twig HTML auto-escaping (`autoescape: 'html'`) and `strict_variables: true` MUST remain enabled; NEVER pass untrusted user/AI content through `|raw`.
  - All protected `/admin/*` routes MUST declare `meta['auth'] = 'session'` and use `PhrameCms\User\Http\SessionAuthMiddleware` (with per-session CSRF verification on every `POST`). NEVER share admin session cookies with `/api/v1/*` or `/mcp`.
  - Serve clean self-contained CSS/JS assets from `/admin/assets/*` with zero external CDN requests and strict security headers (`Content-Security-Policy: default-src 'self'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `Cache-Control: no-store` on authenticated HTML).
- **Non-Goals**:
  - Public frontend site theming/rendering (PhrameCMS remains headless for public sites)
  - Node.js / npm build steps or external CDN assets

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core`, `phramecms/routing`, `phramecms/user`, `phramecms/entity`, `phramecms/config` via `https://git.itsup.dk/PhrameCMS/*.git`
- `twig/twig` (`^3.30`, internal template engine behind `TemplateRendererInterface`)

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Admin\` -> `src/`, tests: `PhrameCms\Admin\Tests\` -> `tests/`.
- All HTTP & rendering tests MUST run in-process via `HttpKernel` + `InMemoryConnection` (zero external DB or live web server required).

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>` (or `chore/...`), implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
