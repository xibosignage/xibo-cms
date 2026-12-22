# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**Xibo** is an open-source Digital Signage platform (AGPL-3.0 licensed). The CMS is the web-based content management system that runs alongside display player software for managing digital signage networks.

- **Current Version**: 4.4.0-alpha (PHP 8.1+, Node 12+)
- **Repository**: https://github.com/xibosignage/xibo-cms
- **Documentation**: https://xibosignage.com/docs

## Technology Stack

- **Backend**: PHP 8.4 with Slim 4 framework (MVC)
- **Database**: MySQL 8.4 with Phinx migrations
- **Frontend (legacy)**: JavaScript/jQuery with Bootstrap 4, webpack (in `ui/`)
- **Frontend (new)**: React 18 + TypeScript + Vite + TanStack React Table + Tailwind CSS (in `frontend/`)
- **Dependency Injection**: PHP-DI 7.0
- **Testing**: PHPUnit 10.5 (currently limited test suite)
- **Logging**: Monolog 2.10
- **API**: REST API with OAuth2 Server (OpenAPI/Swagger documented)
- **Caching**: Stash with Memcached support
- **Containerization**: Docker Compose (multi-stage builds for production)

## Build & Development Setup

### Prerequisites

- Git, Docker, Composer, Node 12+, npm, Docker Compose
- For local development without Docker: PHP 8.1+, MySQL 8.0+

### Initial Setup

```bash
# Clone and enter repository
git clone <repo> xibo-cms
cd xibo-cms

# Install PHP dependencies (via Docker recommended for consistency)
docker run --interactive --tty --volume $PWD:/app --volume ~/.composer:/tmp composer install

# Install Node dependencies and build webpack assets
npm install webpack -g
npm install
npm run build

# Create writable directories (for development only, not production-safe)
mkdir -p cache library
chmod 777 cache library

# Bring up Docker containers
docker compose -f docker-compose.dev.yml up --build -d

# Login with: xibo_admin / password
```

### Key Build Commands

**PHP/Composer**:
```bash
# Install/update PHP dependencies
composer install
composer update

# Run PHP CodeSniffer linting
composer phpcs
# (Uses: vendor/xibosignage/support/src/Standards/xibo_ruleset.xml)
```

**JavaScript/Webpack**:
```bash
# Development build (unminified, with source maps)
npm run build

# Production build (minified)
npm run publish

# Local development with custom config
npm run local

# Run Cypress E2E tests
npm test
npm run cypress:open
```

**React Frontend** (`frontend/`):
```bash
cd frontend

# Start Vite dev server on port 5173 (requires Docker PHP app running at http://localhost)
npm run dev

# Production build — outputs to frontend/dist/ (deployed to web/app/)
npm run build

# Type-check only (no emit)
npm run typecheck

# Lint (ESLint)
npm run lint

# Format (Prettier)
npm run format

# Unit tests (Vitest)
npm test
npm run test:watch
```

The Vite dev server proxies all routes except the SPA's own base (`import.meta.env.BASE_URL`, `/app/`) to `http://localhost` (the Docker PHP app). When developing the React frontend, Docker must be running. The proxy uses `changeOrigin: true`, so the PHP app sees requests as coming from `localhost` regardless of the Vite origin. Note: `/app/` is only the internal *asset* base (where the built JS/CSS live under `web/app/` and where the dev server mounts) — user-facing URLs are clean (`/design/layout`), served by PHP rendering the SPA shell (`views/app-spa.twig`) via the Slim NotFound handler. Built asset URLs are made install-root-aware at runtime via `vite.config.ts`'s `experimental.renderBuiltUrl` (which resolves chunks against `window.__XIBO_ASSET_BASE__`, injected by the shell as `rootUri + 'app/'`), so sub-folder/alias installs work.

**Database Migrations** (via Phinx):
```bash
# In container or local PHP environment
vendor/bin/phinx migrate -c phinx.php
vendor/bin/phinx status -c phinx.php

# Migrations located in: db/migrations/
# Config: phinx.php (reads database connection from web/settings.php)
```

**Testing**:
```bash
# Run PHPUnit (currently only XMDS test suite enabled)
vendor/bin/phpunit --configuration phpunit.xml

# Tests located in: tests/
# Bootstrap: tests/Bootstrap.php
# Only suite: tests/Xmds/ (XMDS API tests)
```

**API Documentation**:
```bash
# Generate Swagger/OpenAPI docs (with containers running)
docker compose -f docker-compose.dev.yml exec web sh -c "cd /var/www/cms; vendor/bin/swagger lib -o web/swagger.json"

# Swagger UI available at: http://localhost:8080 (in docker-compose.dev.yml)
```

**Translations**:
```bash
# Clear cache and regenerate locale files
docker compose -f docker-compose.dev.yml exec web sh -c "cd /var/www/cms; rm -R ./cache"
docker compose -f docker-compose.dev.yml exec web sh -c "cd /var/www/cms; php bin/locale.php"

# Extract translation strings
find ./locale ./cache ./lib ./web -iname "*.php" -print0 | xargs -0 xgettext --from-code=UTF-8 -k_e -k_x -k__ -o locale/default.pot
```

## Architecture Overview

### Directory Structure

```
lib/
  ├── Controller/         # 60+ REST API controllers (Slim 4 routes)
  ├── Entity/             # Data models with traits (EntityTrait, TagLinkTrait, etc.)
  ├── Factory/            # Data access objects, entity instantiation (BaseFactory pattern)
  ├── Service/            # Business logic services (interfaces + implementations)
  ├── Widget/             # Extensible widget/module system
  │   ├── Definition/     # Widget definitions and data types
  │   ├── Provider/       # Data providers for widgets
  │   ├── Validator/      # Widget-specific validators
  │   └── Render/         # Widget render templates
  ├── Middleware/         # Slim middleware (authentication, validation)
  ├── Helper/             # Utility classes (environment, sanitizers, image processing)
  ├── Listener/           # Event listeners (Symfony EventDispatcher)
  ├── Twig/               # Twig template extensions
  ├── Storage/            # Storage service interfaces
  ├── Connector/          # Data connector system
  ├── Validation/         # Validation rules
  ├── Event/              # Event classes
  ├── OAuth/              # OAuth2 implementation
  ├── Report/             # Reporting system
  ├── XTR/                # Xibo Task Runner integration
  ├── Xmds/               # XMDS (XML Management Distribution Service) API
  ├── routes.php          # API route definitions
  └── routes-web.php      # Web interface route definitions

web/
  ├── index.php           # Entry point (loads container via index.php in web/)
  ├── xmds.php            # XMDS API endpoint
  ├── settings.php        # Configuration (database, etc.)
  ├── api/                # API resources (minimal, mostly routed through lib/routes.php)
  ├── dist/               # Compiled webpack assets (JS/CSS bundles)
  ├── theme/              # Twig templates for web UI
  ├── install/            # Installation wizard
  ├── pwa/                # ChromeOS player, extracted here when the image is built (gitignored; only
  │                       #   index.php, the getResource/getData entry point, is tracked). CE builds
  │                       #   drop this folder
  └── swagger.json        # Generated API documentation

ui/
  ├── src/
  │   ├── layout-editor/  # Layout editor (Vue-like architecture)
  │   ├── playlist-editor/
  │   ├── campaign-builder/
  │   ├── pages/          # Admin pages
  │   ├── core/           # Shared frontend utilities
  │   └── helpers/
  └── bundle_*.js         # Webpack entry points for different features

modules/
  ├── assets/             # Compiled widget JavaScript/CSS
  ├── src/                # Webpack source for widget rendering
  └── vendor/             # Third-party widget modules

custom/
  ├── README.md           # Custom module development guide
  └── {namespace}/        # User/custom modules (auto-loaded as Xibo\Custom\*)

db/migrations/            # Phinx database migrations (timestamp-based naming)

tests/
  ├── Bootstrap.php       # PHPUnit bootstrap
  ├── Xmds/               # XMDS API tests (only active test suite)
  └── resources/          # Test fixtures (layout seeds used by SeedDatabaseTask)

docker/                   # Docker entrypoint scripts and configurations
containers/db/            # Dev compose (docker-compose.dev.yml) MySQL data volume (DO NOT SEARCH — large binary files)

frontend/
  ├── src/
  │   ├── app/            # App root, routing config
  │   ├── components/     # Shared React components (DataTable, MediaCell, etc.)
  │   ├── context/        # React context providers
  │   ├── hooks/          # Custom hooks (useOwner, useKeydown, useTableState, etc.)
  │   ├── pages/          # Page components (Design/, Displays/, Library/)
  │   │   ├── Design/
  │   │   │   ├── Layouts/          # Layout list page + LayoutPreviewer, LayoutInfoPanel
  │   │   │   ├── Campaigns/        # Campaign list page
  │   │   │   └── Templates/        # Template list page
  │   │   ├── Displays/
  │   │   └── Library/Media/
  │   ├── services/       # RTK Query API slices (layoutsApi, etc.)
  │   ├── types/          # TypeScript interfaces (Layout, Campaign, Media, Tag, etc.)
  │   └── utils/          # Shared utilities
  └── vite.config.ts      # Vite build config; compiled output goes to frontend/dist/ (deployed to web/app/)
```

### Core Design Patterns

**Dependency Injection via PHP-DI**:
- Entry point loads container via `ContainerFactory::create()` in `web/index.php`
- All services registered in `lib/Dependencies/` and `lib/Factory/ContainerFactory.php`
- Controllers receive dependencies via constructor injection

**Entity + Factory Pattern**:
- Entities (in `lib/Entity/`) represent domain models
- Each entity has a corresponding Factory (in `lib/Factory/`) for CRUD operations
- Factories use `StorageServiceInterface` (database abstraction)
- Base classes: `BaseFactory` and `EntityTrait`

**Service Layer**:
- Business logic encapsulated in Services (`lib/Service/`)
- Interfaces defined alongside implementations
- Examples: `ConfigServiceInterface`, `LogServiceInterface`, `MediaServiceInterface`

**Event-Driven Architecture**:
- Symfony EventDispatcher used throughout
- Event listeners in `lib/Listener/` namespace
- Examples: `DisplayGroupLoadEvent`, `TriggerTaskEvent`

**Middleware Stack** (Slim 4):
- Authentication, authorization, feature checks, layout locking
- Located in `lib/Middleware/`
- Applied globally or per-route
- Slim 4 processes middleware in **LIFO order** — the last `$app->add()` call is the outermost layer. `addErrorMiddleware()` must be called before any middleware that needs to wrap error responses (e.g. CORS headers must be added after `addErrorMiddleware` so they appear on error responses too).
- **Never use `echo` in a controller** — Slim's `ResponseEmitter` skips `emitHeaders()` entirely if `headers_sent() === true`. An `echo` that flushes the output buffer before the emitter runs silently drops all PSR-7 headers (including CORS, auth, etc.). Always write to `$response->getBody()->write(...)` instead.

**Preview App — Separate Slim 4 Entrypoint** (`web/preview/index.php`):
- Completely separate from the main web app; `.htaccess` routes `/preview/*` here
- Has its own DI container setup, middleware stack, and route definitions
- `CorsPreviewMiddleware` is registered as the outermost middleware (after `addErrorMiddleware`) so CORS headers are present on all responses including errors — requests to the preview app from sandboxed iframes (`Origin: null`) depend on this
- Private routes (XLF, widget resources, downloads) are protected by `TokenAuthMiddleware` via `X-PREVIEW-JWT` header (JWT) or `X-Amz-Signature` query param (signed URL)
- Public routes (player bundle, module assets) have no auth middleware

**Widget/Module System**:
- Widgets are pluggable modules extending a base widget interface
- Each widget has definition, validation, provider, and render logic
- Custom modules can be placed in `custom/` folder (auto-loaded via PSR-4)
- Widget metadata in XML files in `modules/` directory

**Widget Data Sync Pipeline** (non-obvious):
- `WidgetSyncTask` (`lib/XTR/WidgetSyncTask.php`) is the background task that keeps widget data fresh
- Per-widget flow: `decorateWithCache()` → `fetchData()` → `processDownloads()` → `saveToCache()` → `finaliseCache()`
- `WidgetDataProviderCache` (`lib/Widget/Render/WidgetDataProviderCache.php`) wraps the data provider with a Stash cache and a **distributed lock** (held for the full sync cycle including downloads) to prevent concurrent regeneration of the same widget's data
- Remote images queued via `DataProvider::addImage()` → `MediaFactory::queueDownload()` are stored as `mediaType='module'` using `createModuleFile()`. Their library path is `LIBRARY_LOCATION/{name}` (not `{mediaId}.ext`), and `isSaveRequired` checks file existence and filesize at this path
- `MediaFactory::processDownloads()` uses a Guzzle Pool (concurrency 5). The `on_headers` callback rejects oversized files early (when `Content-Length` is present); the `progress` callback aborts mid-stream when `Content-Length` is absent but bytes received exceed the limit. Both throw into the `rejected` path which calls `delete(['rollback' => true])` to remove the DB record and library file

**REST API**:
- Routes defined in `lib/routes.php` (80+ endpoints)
- OpenAPI/Swagger annotations in source code
- OAuth2-protected by default
- JSON response format

### Database Schema

- Migrations use **Phinx** (PHP migration framework)
- Config in `phinx.php` (reads database settings from `web/settings.php`)
- Migrations located in `db/migrations/` (timestamp-prefixed)
- Initial schema: `20180130073838_install_migration.php` (88KB, full DB schema)
- Subsequent migrations apply incremental changes

**Key Entities**:
- `display`, `display_group`, `display_profile` — Display hardware management
- `layout`, `region`, `playlist`, `widget` — Content structure
- `media`, `media_file` — Digital assets
- `user`, `user_group`, `permission` — Access control
- `schedule`, `schedule_detail` — Display scheduling
- `dataset`, `dataset_column`, `dataset_data` — Dynamic data
- `campaign`, `action` — Campaign management
- `connector` — Data connectors (APIs, files, databases)
- `audit_log` — Activity logging
- `report_*` — Reporting tables

### Configuration

**Settings Files**:
- `web/settings.php` — Database connection, encryption keys, API keys (generated on first run)
- `web/settings-custom.php` — Optional overrides (not in repo)
- Environment variables used in Docker deployments

**Key Settings**:
- Database: `$dbhost`, `$dbname`, `$dbuser`, `$dbpass`
- Encryption: `$apiKeyPaths`, `$encryptionKey` (RSA keypair for API)
- Cache: Memcached configuration, cache drivers
- Mail: SMTP settings, authentication
- Features: Feature flags, plugin settings

### Frontend Architecture

**React Frontend** (new — `frontend/`):

The newer admin pages are built in React and served at clean root URLs (e.g. `/design/layout`, `/design/campaign`, `/displays/displays`). They are compiled by Vite (output to `frontend/dist/`, deployed to `web/app/` — the physical asset location; `base: '/app/'`) and their HTML shell is rendered by PHP (`views/app-spa.twig` via `ViteManifest`) from the Slim NotFound handler, so legacy PHP routes take precedence and any unmatched route falls through to the SPA. Two runtime-derived, distinct bases (both from values the PHP shell injects, `frontend/src/config/publicPath.ts`): the React Router `basename` = the install root (`<meta name="public-path">`, `/` or `/cms/`); the **asset base** = install root + `app/` (`window.__XIBO_ASSET_BASE__`), used for code-split chunks and locale fetches. `ViteManifest` prefixes entry-point URLs with the install root too, so everything resolves on sub-folder/alias installs.

Key patterns:
- Pages live in `frontend/src/pages/{Section}/{PageName}/`
- Each page has a `{Page}.tsx` (component), `{Page}Config.tsx` (column defs + actions), and a `hooks/` subfolder for data fetching
- Column definitions use TanStack React Table `ColumnDef<T>[]`
- Thumbnails are rendered via `MediaCell` (`components/ui/table/cells/MediaCell.tsx`) — pass `onPreview` to make them clickable
- Preview modals (e.g. `LayoutPreviewer`) receive the full row object and should use the `previewUrl` property returned by the API (includes a JWT token), not hardcoded URL patterns
- TypeScript types for API responses live in `frontend/src/types/`; add new API-returned fields there when the backend adds them
- API calls use RTK Query service files in `frontend/src/services/`

**Webpack Bundles** (from `webpack.config.js`):
- `vendor.bundle.js` — Third-party libraries (jQuery, Bootstrap, etc.)
- `xibo.bundle.js` — Core Xibo UI utilities
- `datatables.bundle.js` — DataTables grid library
- `layoutEditor.bundle.js` — Layout editor application
- `playlistEditor.bundle.js` — Playlist editor
- `campaignBuilder.bundle.js` — Campaign builder
- `systemTools.bundle.js` — Admin tools
- `templates.bundle.js` — Handlebars templates
- `codeEditor.bundle.js` — Code editor (CodeMirror)
- `wysiwygEditor.bundle.js` — Rich text editor (CKEditor 5)
- Individual bundles for widgets (audio, calendar, clock, countdown, dataset, etc.)

**Template Engine**:
- Twig 3.11 for server-side rendering (in `web/theme/`)
- Handlebars for client-side templates (in modules)
- CodeMirror for code editing with language support

### Testing Strategy

Only **XMDS API tests** exist in `phpunit.xml` (`tests/Xmds/`). The integration test suite was removed entirely (unmaintained, never run in CI) — don't recreate a `tests/integration/` directory expecting it to still exist.

**Test Bootstrap** (`tests/Bootstrap.php`):
- Sets up test environment
- Loads container (may use test-specific configuration)

**E2E Testing**:
- Cypress configured in `package.json`
- Tests in `cypress/` directory
- Run via `npm test` or `npm run cypress:open`

## Common Development Tasks

### Adding a New API Endpoint

1. Create a Controller method in `lib/Controller/` (extends `Base`)
2. Add route definition in `lib/routes.php` (include OpenAPI annotation for Swagger)
3. Create/use Factory and Entity classes for data access
4. Inject dependencies (logger, user, storage) via constructor
5. Return JSON response via `$this->render()` or `Response`

### Adding a Database Migration

1. Run: `vendor/bin/phinx create MigrationName -c phinx.php`
2. Edit generated file in `db/migrations/`
3. Implement `up()` and `down()` methods
4. Check it follows the migration rule below (only add; removals over two releases)
5. Test: `vendor/bin/phinx migrate -c phinx.php`

### Creating a Custom Widget/Module

1. Create module class in `custom/` extending appropriate base
2. Implement `installOrUpdate()` method with widget metadata
3. Create Twig templates in `custom/{module-name}/`
4. Register in `modules.json` descriptor file
5. Module auto-loads via PSR-4 namespace `Xibo\Custom\`

### Debugging Issues

- **Logs**: Database logs written via `DatabaseLogHandler`, file logs via Monolog
- **Cache**: Clear via `rm -rf cache/` (development only)
- **Settings**: Check `web/settings.php` for configuration issues
- **Migrations**: Check `db/migrations/` for pending migrations
- **Webpack**: Run `npm run build` to recompile assets (required after UI changes)

## Important Notes for Code Changes

- **PHP Code Style**: Enforced via PHPCS with xibosignage/support ruleset; run `composer phpcs` before committing
- **Database Changes**: Always add Phinx migration, never modify tables directly. The CMS can serve new code before its migrations have run, and a rollback runs the old code on the new schema, so every migration must be safe both ways:
  - Migrations only add: new tables, nullable columns (or columns with a default), setting rows the code falls back on when they are missing
  - Removals and renames take two releases: first release stops using the old column or table, a later release drops it
  - New code must not write values the old schema can't hold (e.g. a longer string into a column a migration widens)
  - A migration that adds a setting row sets `userSee`/`userChange` on the row if it already exists (Settings can save it before the migration runs), instead of skipping it
  - Check this in the review of any PR that adds a migration
- **Frontend Changes**: Require `npm run build` (or `npm run publish` for production)
- **API Documentation**: Use OpenAPI annotations (`@SWG\*`) in controller methods
- **Event Publishing**: Use `EventDispatcherInterface` for loose coupling
- **Entity Validation**: Use `Respect\Validation` library (see `lib/Validation/`)
- **Error Handling**: Throw appropriate exceptions from `lib/Support/Exception/`
- **Testing**: Update or add tests in `tests/Xmds/` (other test suites commented out pending refactoring)
- **Semgrep**: Run `semgrep --config .semgrep/rules.yml lib/ web/` locally before committing changes that touch HTTP egress or filesystem code. The rules are designed to be zero-false-positive on `develop`.

## Security-sensitive patterns

These are the architectural defences the May 2026 security sweep established, plus the choke-points future contributors need to respect when extending the relevant subsystems. Each defence works **at a boundary**, not at every callsite — per-callsite escaping is unnecessary by design.

### HTTP egress — must go through SafeClient

All outbound HTTP **must** be made through `Xibo\Helper\Guzzle\SafeClient::getSafeClient()`. Never call `new GuzzleHttp\Client(...)` directly — it bypasses `SsrfProtectionMiddleware` (scheme allow-list, IP blocklist, DNS-rebind pinning via `CURLOPT_RESOLVE`, redirect cap).

`SafeClient` is safe for every call site: literal URLs, admin-settable URLs, DB-sourced URLs, connector responses. The safety checks are no-ops on safe URLs. The Semgrep rule `xibo-raw-guzzle-client` in `.semgrep/rules.yml` enforces this — a PR adding raw `new Client()` will fail the lint.

**Internal services on the local network (XMR, on-premise data sources, etc.)** need `SafeClient::getSafeClientForInternal()` instead of `getSafeClient()`. The default `getSafeClient()` rejects RFC-1918 / IPv6 ULA destinations (because `allow_local_network` defaults to `false`) — calls to a Docker-network or LAN address will throw. The `*ForInternal` variant force-enables `allow_local_network` for the SsrfProtectionMiddleware config while keeping the always-block list (loopback `127/8`, AWS metadata `169.254/16`, Alibaba metadata `100.100.100.200`, `0.0.0.0/8`, IPv6 loopback, AWS IPv6 metadata) and the other defences active. Use it for fixed-purpose internal connections only — never for user/admin-settable URLs. Custom connectors under `custom/` that talk to on-premise data sources should override `ConnectorTrait::getClient()` to use `getSafeClientForInternal()`, or call it directly at the egress site.

The `allow_local_network` config flag (default `false`, set only via `web/settings.php` / `web/settings-custom.php` — not via any admin UI) opens *all* `SafeClient::getSafeClient()` calls to RFC-1918 destinations globally. Production deployments should leave it at the default and use `getSafeClientForInternal()` per-call where needed.

### DataSet SQL — boundary sanitizer at `DataSet::getData()`

The DataSet pipeline assembles WHERE-clause fragments from multiple sources (clause-builder in `DataSetDataProviderListener::buildFilterClause`, raw filter on the `DataSet` entity, RSS feed clause-builder in `DataSetRss::getFeed`). **All paths converge at `DataSet::getData()`** in `lib/Entity/DataSet.php`, which calls `Sql::sanitizeFragment()` on the assembled filter and keyword fragments before they're concatenated into the final SQL.

Per-callsite escaping is not the security defence and must not replace the choke-point. The clause builders do escape their values with `Sql::escapeLiteral()`, but only so values like `O'Brien` produce valid SQL. When extending the DataSet pipeline:

- **For SQL fragments** (filter, keyword, formula strings that become part of WHERE/SELECT): use `Xibo\Widget\Definition\Sql::sanitizeFragment($input, $context)` (throws on disallowed keywords). The formula path is the only callsite that uses the bare `Sql::cleanup()` because it intentionally silently skips offending columns rather than failing the query.
- **For SQL identifiers** (table names, column names that have to be concatenated because PDO can't bind them): use `Sql::validateIdentifier($id, $context)` — a regex check against `^[A-Za-z_][A-Za-z0-9_]*$` that throws on non-conforming input. Required for any trait or factory method that accepts table/column names as parameters.

### Widget HTML — sandbox model, not output-escape

Widget options of type `code`, `richText`, and the `embedded` widget's `embedHtml`/`embedScript`/`embedStyle`/`embedJavaScript` fields are **intentionally** raw — the `embedded` widget exists specifically to allow users to embed arbitrary HTML/CSS/JS. The defence is **iframe sandbox isolation**, not output escaping.

Every widget-render context wraps the rendered output in `<iframe sandbox="allow-scripts">` (without `allow-same-origin`), giving the content a null opaque origin. Scripts inside cannot reach the parent CMS's cookies, localStorage, or DOM. Verified consistent across `views/notification-form-show.twig`, `views/module-html-preview.twig`, `views/dataset-data-connector-page.twig`, `views/notification-interrupt.twig`, `ui/src/core/xibo-cms.js`, `ui/src/templates/viewer-layout-preview.hbs`.

The preview app (`web/preview/index.php`) also sends `Content-Security-Policy: sandbox allow-scripts` on every routed response (`Csp` middleware, `$sandbox = true`; error responses come from the error middleware outside it and don't get the header, which is fine as they hold no widget HTML), so a preview URL opened top-level (the campaign preview's full-screen link, the mini player's new-tab button, a pasted signed URL) is still null-origin. Don't remove it.

When extending widget rendering:

- **Do not** try to escape widget HTML options — that would break the legitimate use case.
- **Do** ensure new render contexts apply `sandbox="allow-scripts"` (no `allow-same-origin`).
- **Do not** add `allow-same-origin` to any existing sandbox attribute.
- **Do not** render widget HTML directly into the parent CMS DOM — always inside a sandboxed iframe.

### Library file paths — must go through LibraryFile::resolve

XMDS file-read/write sinks (`web/xmds.php`, `lib/Xmds/Soap*.php`) route every `$libraryLocation . $relativePath` concatenation through `Xibo\Helper\LibraryFile::resolve()`. The helper does a string-level traversal check and a realpath-prefix verification for existing files. Defended today by upstream sanitizers; the boundary check at the sink catches future regressions.

When adding new library-file callsites: always use `LibraryFile::resolve($libraryLocation, $relativePath)` rather than concatenating directly.

## Deployment

Production deployments use **Docker** with multi-stage builds:
- Stage 1: Composer installs PHP dependencies
- Stage 2: Webpack builds frontend assets
- Stage 3: Debian-based image with Apache, PHP, and pre-built artifacts

See `Dockerfile`, `Dockerfile.dev`, and `Dockerfile.ci` for different build targets.

The root `docker-compose.yml` + `.env.template` are the **production** install for end users (they replace the retired `xibo-docker` repo and ship to CE). The compose file pins `ghcr.io/xibosignage/xibo-cms:stable`; `release-archive.yml` packages them with `INSTALL.md` as `xibo-docker-<version>.tar.gz/.zip` (files at the archive root, so it extracts over an existing install) with the image pinned to the release version. Keep the `image: ghcr.io/xibosignage/xibo-cms:stable` line intact (the release step fails if it can't find it to rewrite). Keep the `cms-*` service names: the image's default `CMS_QUICK_CHART_URL` (`http://cms-quickchart:3400`) and the docs' proxy exceptions (`cms-xmr,cms-quickchart`) depend on them. Keep README.md's install/upgrade/migration sections and `INSTALL.md` in sync with any change. The production file is project `xibo` and the dev file is project `xibo-dev` (top-level `name:`), so the two never share containers.

The development environment is `docker-compose.dev.yml` (always pass `-f docker-compose.dev.yml`) and includes:
- MySQL 8.4 (port 3315)
- Memcached
- Xibo XMR (message router) on port 9505
- Swagger UI on port 8080
- Web server on port 80

## Repository Branches

- `develop` — Active development (4.4.x bug fixes)
- `master` — Current stable release (4.4)
- `release43`, `release42`, `release33` — Older release branches
- Feature/bugfix branches follow pattern: `bugfix/*`, `feature/*`

## Additional Resources

- **API Reference**: Generated Swagger at `/swagger.json` (requires running containers)
- **Developer Docs**: https://xibosignage.com/docs/developer/extend
- **Community Forum**: https://community.xibo.org.uk/c/dev
- **Contributing**: See CONTRIBUTING.md in parent repository
