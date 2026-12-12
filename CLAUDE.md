# wave-networks-core — CLAUDE.md

How this codebase works. Everything needed to build on it is in this file and the files it points to.

## What this repo is
Standalone auth and user admin for Wave Networks. Knows nothing about
plans, billing, or business domain. Child apps are separate repos deployed
as siblings in the same webroot, reaching this repo via ../admin/include/common.php

**Core is shared by every app — only put here what helps ALL of them.** Before
adding code to core, ask: would every app benefit? If only one app needs it (its
debug endpoints, its API scope, its analytics events, its tables), it belongs in
that app's repo, using a core extension point (e.g. `api-scopes.json`,
`credentials.json`, the child cron glob). If no extension point exists, add a
generic one to core rather than the app-specific thing itself. App names in
comments and examples are fine; app-specific behaviour is not.

## Folder layout (critical)
The repo root is admin/ — deployed into public_html/admin/.
public_html/ is the webroot but is not a repo.
Child apps are separate repos deployed as siblings of admin/ inside public_html/.
One exception: ../files/ is created by the installer one level
above public_html/ and is never in this repo.

## Path reference (critical — all paths relative to repo root)
admin/auth/*.php          -> include: ../include/common_auth.php
admin/app/index.php       -> include: ../include/common.php
admin/api/index.php       -> include: ../include/common_api.php
admin/views/*.php         -> included BY admin/app/index.php (never directly)
admin/snippets/*.php      -> included by views and auth pages
(child-app)/app/index.php -> include: ../include/common.php (child's own bootstrap)
(child-app)/include/common.php -> include: ../../admin/include/common.php (core)
vendor/autoload.php       -> from admin/*: ../vendor/autoload.php

## ACTION FILES — TWO INVOCATION METHODS
Action files are auto-included via glob in common.php / common_api.php / common_auth.php.
They run on EVERY request before views render. No routing config needed.

CORRECT: Add action files to admin/include/actions/
  Authenticated: admin/include/actions/memberActions/yourFeatureActions.php
  Public API:    admin/include/actions/apiActions/yourFeatureActions.php
  Auth flow:     admin/include/actions/loginActions/yourFeatureActions.php

Two ways to invoke an action:
  1. Plain form POST: <form method="post"> on any view page (no action attr).
     common.php runs the action, sets session flash, view re-renders. No JS needed.
     Preferred for settings forms, file uploads, any full-page action.
  2. AJAX: POST to admin/api/index.php via apiPost() from bs-init.js.
     Returns JSON. Use for inline UI updates (mark read, delete row, live search).

WRONG:
  - Creating new endpoint files in admin/api/
  - Creating custom routing systems
  - Pointing <form action=""> at admin/api/index.php (navigates to raw JSON)

See: admin/include/actions/CLAUDE.md for full action file rules.

## DATABASE MIGRATIONS — TWO-STEP PROCESS
EVERY migration requires BOTH steps or it WILL NOT RUN:

Step 1: Create the SQL file
  Main DB:  db_migrations/main/{version}.sql  (e.g. 1.1.sql)
  Shard DB: db_migrations/shard/{version}.sql

Step 2: UPDATE VERSION IN admin/include/common.php
  Main DB migration:  change $db_version = X.X;
  Shard DB migration: change $shard_version = X.X;

THIS STEP IS FREQUENTLY FORGOTTEN — DO NOT SKIP IT.
See: db_migrations/CLAUDE.md for full migration rules.

### Schema audit — the ledger is not proof (apiSchemaAudit, scope monitoring:read)
db_version records that a file RAN, not that its statements took. apiSchemaAudit
(include/common/schemaAuditFunctions.php) replays each migration set up to the
DB's ledger version through a conservative parser and diffs it against
information_schema, for core main + shards and every sibling child app
(public_html/<dir>/db_migrations + config/config.php) main + shards. READ-ONLY.
Per DB: drift (missing tables/columns/indexes, narrower types, ENUM values
missing), info (extra tables/columns, wider types), uncertain (tables touched by
an unparsed statement), and per migration set: unparsed + runner_skipped +
legacy_runner_skipped.
  legacy_runner_skipped = statements the PRE-5.0 run_migration() silently skipped
  because their text, COMMENTS INCLUDED, contained COMMIT / ROLLBACK / START
  TRANSACTION (e.g. "autocommit", "committed", a column `committed_count`) while
  the ledger still bumped. This is what dropped one app's import-batch table and
  a reminder column. Drift rows they explain carry legacy_runner_skipped: true.
  Fixed in core 5.0 (runner skips only exact transaction control, logged);
  repair already-migrated DBs with a new idempotent migration (core: main/5.0).
  runner_skipped = what the CURRENT runner skips beyond transaction control;
  always expected empty.
  migration_failure = the loop (wn_migrate_pending) stopped at this failed file;
  the ledger stays at the last success. Child apps call it through
  wn_child_migrate()/wn_child_migrate_shards() and declare targets once in
  include/migration_versions.php (the audit reads that file first).

## Owner and agent accounts (task #2779)
`user.is_owner` / `user.is_agent` (main/7.2) are set ONLY by `php admin/scripts/set-owner.php` over SSH —
never an admin-UI toggle, never an API action. An agent (automation) account is never owner. A gate that
needs a person calls `wn_is_human_session()`; owner-only calls `wn_is_owner_session()`
(include/common/ownerFunctions.php): both read the DB, and refuse service-key requests and agent accounts.
Test: `php tests/owner-gate-test.php`. The #2980 sign-in fixes (TOTP replay, owner/agent protection,
token revoke + idle expiry, stale session privileges) run on in-memory SQLite in
`php tests/auth-hardening-test.php` (needs composer install; deploy.yml runs it).

## Shard routing architecture
Main DB (wncore_main): auth only. user table holds user_id, email,
  password, shard_id, role flags. Never holds profile or app data.

Shard DBs (wncore_shard_1, wncore_shard_2): profile + child app data.
  user_profile table keyed by user_id from main DB.

Login flow:
  1. SELECT user_id, password, shard_id FROM user WHERE email = ?
  2. Verify → store user_id + shard_id in $_SESSION
  3. prime_shard($_SESSION['shard_id']) → open shard connection
  4. Load user_profile from shard

All subsequent requests: shard_id from session, prime_shard() → zero lookups.

New user: SELECT shard_id, COUNT(*) as cnt FROM user GROUP BY shard_id
          ORDER BY cnt ASC LIMIT 1 → assign least-loaded shard.

Email change: UPDATE user SET email=? on main DB only. Shard untouched.
shard_id NEVER changes after registration.

## Config file loading
common.php loads: __DIR__ . '/../config/config.php'
Falls back to getenv() for Docker/CI.
config.php is gitignored. config.sample.php is committed as reference.
$files_location uses __DIR__-relative path: __DIR__ . '/../../../files/' (resolves to one level above public_html).
$shardConfigs array maps shard names to connection details.

## Reverse proxy + proxy sign-in (include/common/proxyFunctions.php)
Off unless configured (config.sample.php has every setting; env names are the upper-case forms).
- `$trusted_proxies`: bootstrap (step 2f) applies that proxy's X-Forwarded-Proto/Host/Port/For to
  $_SERVER, so existing HTTPS/HTTP_HOST/REMOTE_ADDR readers just work. Other peers' headers ignored.
  Read the visitor IP as REMOTE_ADDR; the proxy's own address is WN_PEER_ADDR.
- `$proxy_auth_user_header`: login.php signs in the user the proxy names (match by email),
  login_method 'proxy', no core TOTP. HTTP_ header forms only trusted from a trusted proxy.
  Required by default: password/code/register/SAML/OAuth doors closed (common_auth.php 7a).
  Session remembers `proxy_auth_id`; common.php drops it if the proxy names someone else.
  Logout continues to `$proxy_auth_logout_url`, or the proxy SSO signs them straight back in.
- Test: `php tests/proxy-functions-test.php`.

## User homedir system
create_home_dir_id($user_id) called ONCE on registration.
Stores absolute bucketed path in user_profile.homedir on the SHARD.
All subsequent access uses user_profile.homedir directly — no recomputation.
Files live at ../files/home/ (one level above webroot, absolute path in config).
Child apps use create_namespaced_dir($id, $namespace) for their own trees.

## Sensitive folders — protected by .htaccess deny (NOT above-webroot)
vendor/
db_migrations/
cron/
tests/
include/
config/
views/
snippets/

## View and snippet paths
Views: admin/views/ — loaded by admin/app/index.php via include()
Snippets: admin/snippets/ — included by views and auth pages
Branding uploads (logos, favicons, PWA icons) are stored in $files_location/branding/
  (outside webroot) and served via admin/branding.php proxy with .htaccess rewrite.
  URL pattern: /admin/branding/filename — e.g. /admin/branding/branding_logo.svg

## Docker vs shared hosting
Docker:  All config via environment variables. FILES_LOCATION=/var/files/
         Source COPIED into image at build time (no bind mounts).
         Single MySQL server hosts all databases. Config auto-generated
         from env vars by entrypoint on first start.
Hosting: admin/config/config.php with __DIR__-relative $files_location.
         ../files/ is auto-created on first request by bootstrap.

### Docker naming convention
Admin is always started through a child app's docker-compose.yml (not standalone).
All 6 databases live on a single MySQL server, namespaced by child app name:
  {child_app}_admin_main, {child_app}_admin_shard_1, {child_app}_admin_shard_2
  {child_app}_main, {child_app}_shard_1, {child_app}_shard_2
This ensures multiple child apps on the same machine never collide.
See child-app CLAUDE.md Docker section for full naming table.

## Email queue system
Main DB stores: email_settings (SMTP config, throttle limits, allowed senders)
                email_queue (pending/sent/failed messages)

Sending: queue_email($to, $subject, $body, $opts) inserts into email_queue.
         cron/cron.php processes the queue respecting throttle limits.
         Child apps call queue_email() after including common.php — no SMTP config needed.
         Threaded replies: opts 'headers' => ['Message-ID'=>…, 'In-Reply-To'=>…, 'References'=>…]
         (queue_email stores them in email_queue.headers_json, main 6.1; send_email_now honours
         them too). Allowlisted names only, CR/LF refused — wn_email_clean_headers().

Admin UI: views/email.php — SMTP settings, throttle config, allowed senders, queue log.
Helpers: include/common/emailFunctions.php, emailQueueFunctions.php
Actions: include/actions/memberActions/emailSettingsActions.php

Throttle limits (configurable in admin):
  per_minute, per_hour, per_day — checked before each send batch.

Allowed senders: email_allowed_senders table. Only listed addresses can appear
  in the From header. Default from/reply-to configured in email_settings.

## Notification system
Main DB: notification_category (slug, name, icon, is_system, default_frequency)
Shard DB: notification (per-user), notification_preference, push_subscription

Key functions (available to child apps via common.php):
  send_notification($user_id, $shard_id, $category_slug, $title, $body, $opts)
  broadcast_notification($category_slug, $title, $body, $opts)
  register_notification_category($slug, $name, $desc, $opts)

Web Push: VAPID keys in config. Service worker at admin/sw.js.
  Realtime notifications send push immediately.
  Daily/weekly batched by cron/push_digest.php.

Helpers: include/common/notificationFunctions.php, pushFunctions.php
Actions: include/actions/memberActions/notificationActions.php,
         notificationAdminActions.php

## Cron jobs
All cron scripts: CLI-only, bootstrap via include/common_readonly.php.
common_readonly.php loads config + DB + helpers but NO actions, NO session guard.

Scripts:
  cron/cron.php                  — every minute: email queue + scheduled tasks
  cron/sync_users.php            — migration sync from external DB
  cron/push_digest.php           — daily push digest (weekly on Mondays)
  cron/cleanup_notifications.php — monthly: prune old notifications + stale subscriptions

Subdirectories (cron/minutes/, days/, weeks/, months/) hold task scripts
executed by cron.php on their respective intervals:
  minutes/{N}  every N minutes        days/{N}  ONCE every N days (days/1 = daily)
  weeks/{dow}  ONCE on that weekday   months/{m} ONCE on the 1st of month m
Each day/week/month period runs once (cron_once(): a marker per schedule in
$files_location/cron_state/, taken under a lock so overlapping minute runs never double up).
Before 2026-10-20 days/{N} meant "day N of the month" and re-ran every minute that day;
cron/minutes/60/repair_action_summary.php repairs the duplicated action-log roll-up rows from
that period. A job that must not double-count still guards itself; the runner's guarantee is
"once per period", not "exactly at midnight".

Daily (cron/days/1/):
  cleanup_error_log.php        — deletes error_log entries older than 30 days
  cleanup_expired_tokens.php   — deletes forgot tokens > 7 days, api_key > 90 days
  cleanup_device_table.php     — deletes anonymous device rows (user_id NULL/0)
                                 whose last_used/created is older than
                                 DEVICE_CLEANUP_DAYS (default 30). NEVER deletes
                                 user-linked rows. Also prunes login_history
                                 older than LOGIN_HISTORY_CLEANUP_DAYS
                                 (default 365, min 30). OPTIMIZEs device only
                                 when >1000 rows pruned.

Monthly (cron/months/1/):
  purge_deleted_users.php      — deletes read notifications > 90 days, orphaned devices

## Shared assets provided to child apps
Child apps reference core's CSS and JS via ../../admin/assets/ (never copy).

CSS: assets/css/style.css         — sidebar, navbar, layout, collapse behavior
     assets/css/bs-theme-overrides.css — dark/light mode Bootstrap overrides

JS:  assets/js/bs-init.js         — apiPost() AJAX helper, Bootstrap init
     assets/js/sidebar.js         — sidebar collapse/expand, mobile toggle, localStorage
     assets/js/color-mode.js      — dark/light mode toggle with localStorage
     assets/js/notifications.js   — notification bell polling, dropdown, mark-read, Web Push

Child apps add their own JS on top (modal.js, theme.js, toast.js, search.js, etc.)

## Child app integration
Child apps are separate repos deployed as siblings: public_html/your-app/
Each child app has its own include path (your-app/include/) with its own
common.php, helpers, actions, views, config, and db_migrations.

Bootstrap: your-app/include/common.php includes ../../admin/include/common.php
  which provides auth, session, helpers, shard routing, $db.
Child app then opens its own $child_db connection to its own database.

IMPORTANT: Child apps do NOT define APP_MIGRATION_DIR or set $db_version
  before including core's common.php. Admin runs its own migrations first.
  Child app runs its own migration functions afterward against $child_db.
Child apps start their own $child_db_version and $child_shard_version at 1.0.
Child apps create their own DB ($child_db) — never write to core tables.
Child apps have their own shard DBs ($childShardConfigs), separate from admin's.
Child apps route to shard via: child_prime_shard($_SESSION['shard_id'])
  (shard_id is already in session from core's login — no extra lookup)

Child apps can use core services after including common.php:
  queue_email($to, $subject, $body)           — send email via core's queue
  send_notification($uid, $shard, ...)        — create user notification
  register_notification_category($slug, ...)  — register app-specific categories

Reference implementation: github.com/WaveNetworks/child-app
  Demonstrates: glassmorphism SCSS theme, D3.js dashboard charts, DataTables,
  live search, AJAX modals, offcanvas panel, toasts, notifications, Docker env.

See: CHILD_APP_SPEC.md for full child app structure and patterns.

## Error logging system
Custom error/exception/shutdown handlers capture all PHP errors to the DB.
errorHandler.php registers three handlers via set_error_handler, set_exception_handler,
register_shutdown_function. Errors are classified: FATAL, ERROR, WARNING, INFO.
Falls back to error_log() if DB is unavailable or log_error_to_db() not yet loaded.
In production, errors are suppressed from display. In development (ENVIRONMENT=development),
errors render to screen.

DB table: error_log (main DB). Columns: error_id, level, message, file, line,
  stack_trace, context_json, source_app, page, request_uri, request_method,
  user_id, ip_address, user_agent, php_version, memory_usage, resolved_at,
  resolved_by, created.

log_error_to_db() deduplicates per-request via md5(file:line:message).
Detects source_app from file path (regex matches directory name before include/views/etc).
context_json captures: GET params, POST action name, session user info, memory stats.

Admin view: views/error_log.php (admin-only, page=error_log).
  Filterable by level, source_app, status (open/resolved), free-text search.
  Paginated, expandable detail rows with stack trace and context JSON.

Member actions (include/actions/memberActions/errorLogActions.php):
  getErrorLogs    — paginated list with filters, stats, sources
  deleteErrorLog  — delete single entry by error_id
  clearErrorLogs  — bulk delete older than N days (default 30)
  resolveErrorLog — mark resolved (sets resolved_at + resolved_by)
  unresolveErrorLog — reopen

API actions (include/actions/apiActions/errorLogApiActions.php):
  Authenticated via service API key (Bearer token). Scope-gated.
  apiGetEmailSettings / apiSetEmailSettings (scope: email:admin, on the monitoring key) — the admin
    outbound mail account over the API (emailSettingsApiActions.php, task #2809): smtp_host/port/user/
    pass (empty = keep, sealed at rest)/encryption, from_email (added as the default allowed sender),
    from_name, reply_to. Get never returns the password (has_password only).
  apiGetErrorLogs     — list (scope: error_log:read)
  apiGetErrorLog      — single entry (scope: error_log:read)
  apiResolveErrorLog  — resolve (scope: error_log:write). Accepts resolution_reason,
                        resolution_notes, resolution_ref (commit sha or task id).
  apiUnresolveErrorLog — reopen (scope: error_log:write)
  apiGetErrorStats    — dashboard stats + source list (scope: error_log:read)
  apiListFixedErrorsSince — fixed-error announcements since a cursor (scope: error_log:read).
                        Params: since_event_id (cursor), source_app, limit. Returns a
                        privacy-safe projection (date + page + ready-to-show message +
                        affected user ids), a count, and next_cursor. NEVER the stack trace.

### Crediting every user a bug hit (migration 5.5)
error_log de-duplicates by error_hash and keeps only the FIRST user_id, so a bug that
hit 300 people would otherwise know only one. Three pieces close that gap:
  error_occurrence_user (main) — one row per (error_hash, user_id), UNIQUE(error_hash,
    user_id), written by log_error_to_db for logged-in users only (cheap idempotent
    upsert in its own guard — it never fails the request or the de-duplicated log row).
  error_log.resolution_ref — a link to the fix (commit sha or task id).
  error_fixed_event (main) — a durable announcement queue. resolve_error_log() writes one
    row (INSERT IGNORE, idempotent per error_id) ONLY when the resolution is 'fixed' AND
    carries a resolution_ref — nothing shipped means nothing to credit. The resolving
    request is admin's and never loads a child app, so this mirrors user_deletion_event:
    child apps POLL it via apiListFixedErrorsSince and credit/notify from their own cron.
    Privacy: the event stores the affected user ids + the DATE and PAGE only. Users are
    ever shown just "A problem you ran into on <date> on the <page> page is now fixed."
    — never the stack trace, file, or line. Helpers: record_error_fixed_event(),
    get_fixed_error_events_since() in errorLogFunctions.php.

Cron: cron/days/1/cleanup_error_log.php — deletes entries older than 30 days.

Child app benefit: errors from child apps are captured automatically because
  errorHandler.php is loaded via common.php. source_app is auto-detected from
  the file path, so child app errors appear in the admin error log tagged by app name.

Helpers: include/common/errorHandler.php, include/common/errorLogFunctions.php

## User action logging system
Captures every authenticated action and view as the canonical source of truth for
automated testing, security auditing, and product analytics. One write path, many
consumers — do NOT add a parallel logging table for any new use case. Extend this.

### Purpose (why this exists)
1. **Testing source-of-truth** — integration suites assert user journeys by
   reading the log, not by scraping HTML. Every feature is reachable because
   its action shows up here.
2. **Security event source** — failed logins, permission denials, admin
   actions, and unusual session patterns are all derived from the same rows.
3. **Product analytics input** — feature usage, funnel conversion, and
   retention are all driven by aggregates of this table.

### Schema split (CRITICAL — the anti-pattern guard)
Per-user row-level data lives on the user's SHARD. Shared/aggregate/anonymous
data lives on MAIN. Do NOT put per-user log tables on main — you will defeat
shard isolation and lose per-tenant data locality.

| Table | DB | Purpose |
|---|---|---|
| user_action_log | SHARD | Raw per-user action rows (24h rolling for normal users) |
| user_action_summary | SHARD | Per-user rolled-up counts (kept forever) |
| device_action_log | MAIN | Pre-login / anonymous device actions (7d rolling) |
| feature_metric_daily | MAIN | Cross-user daily feature aggregates (kept forever) |
| use_case | MAIN | Test infrastructure — named user journeys. `audience` (main 6.6): `user` = journeys an app's E2E scenarios register, the source of the help-desk user manual; `admin`; `internal` = static code inventory (default). `manual_section` = its manual chapter |
| use_case_test_run | MAIN | Test infrastructure — per-run pass/fail records |

Rule of thumb: if a column is `user_id`, it belongs on a shard. If it's
`device_id` or a cross-user count, it belongs on main. Test infra is shared
across users, so use_case* live on main.

### Automatic logging — no per-action work required
Helper: `log_user_action($action_name, $result, $params, $duration_ms)` in
`include/common/actionLogFunctions.php`. Called automatically from
`admin/include/common.php` after every action dispatch and after every view
render. New action files and views are logged for free — you add nothing.

### Redaction (default-deny)
Policy lives in `include/common/actionLogPolicy.php`. By default NO request
params are logged. To record safe params for a new action, add an entry to
`ACTION_LOG_PARAM_ALLOWLIST` keyed by the action name. Never allowlist
passwords, tokens, API keys, payment info, or free-text fields that may
contain PII. When in doubt, leave the action unlogged for params — the
action name + timestamp + result is usually enough.

### Retention
- **Normal users** — raw rows on shard: 24h rolling, deleted by daily cron.
- **Anonymous / pre-login** — raw rows on main (device_action_log): 7d rolling.
- **Test accounts** (`user.is_test_account = 1`) — raw rows kept forever so
  automated suites can assert on historical journeys. TTL sweepers must
  exclude these rows.
- **Summary tables** (user_action_summary, feature_metric_daily) — kept forever.

### Cleanup cron
`cron/days/1/cleanup_action_log.php` runs daily and does three jobs in order:
1. TTL-delete raw rows older than their retention window (skipping test accounts).
2. Roll per-shard summaries into `user_action_summary`.
3. Aggregate cross-shard counts into `feature_metric_daily` on main.

### Device tracking
Every request creates or updates a row in the `device` table via bootstrap.
- **Anonymous device_id** — minted at first request, persisted in the
  `wn_device` cookie, and carried across login so pre-login journeys link
  to the eventual authenticated user.
- **Cordova / mobile clients** — send the `X-Wn-Device` header instead of
  the cookie; bootstrap honors it the same way.

### Adding a new logged feature — checklist
1. Write the action file as usual — logging is automatic.
2. If you need to record a safe param, add it to `ACTION_LOG_PARAM_ALLOWLIST`
   in `actionLogPolicy.php`. Do not touch `log_user_action()` itself.
3. If the feature needs a cross-user aggregate metric, extend the roll-up
   in `cleanup_action_log.php` — do NOT add a new table on main.
4. If it's per-user analytics, extend `user_action_summary` on the shard.

## Service API keys
Programmatic API access for external tools and agents. Separate from the
remember-me api_key table used for device cookies.

DB table: service_api_key (main DB). Columns: service_key_id, key_name,
  key_prefix, key_hash, scopes (JSON array), created_by, created_at,
  last_used_at, revoked_at, revoked_by.

Key format: wn_sk_ + 58-char random hash. Only the bcrypt hash is stored.
The full key is returned once at creation and never shown again.
Validation: prefix lookup (first 12 chars) narrows candidates, then bcrypt verify.
last_used_at updated on each successful validation.

Scopes: JSON array of scope strings. get_available_scopes() = core_available_scopes()
  (scopes every app can use) + child_declared_scopes(). Do NOT add an app-specific
  scope to core_available_scopes(): the app declares it in `api-scopes.json` at its
  repo root, e.g. {"scopes": {"myapp_debug:read": "Read myapp diagnostics"}}.
  Core scopes win on a name collision; names must match `word:word`.
  The monitoring server's key (the one holding monitoring:write) is kept at
  monitor_key_scopes() automatically on each validation — add a pipeline scope
  THERE, never by hand-editing keys per deployment. An APP-specific pipeline scope
  goes in the app's api-scopes.json as `"monitor_key": ["scope:name"]` (must also be
  declared under "scopes"; core scopes are ignored) — child_monitor_key_scopes().
  media:write → apiUploadMedia (base64; type sniffed from bytes). The admin media
  library is for site-wide admin assets (brand art, archived citations), NOT
  user-generated content, which stays in the app's per-user storage.
  require_api_scope($scope) checks the current key's scopes and sets $_SESSION['error']
  if missing. API action files call this before processing.

Authentication: Bearer token in Authorization header. common_api.php extracts
  the token, calls validate_service_api_key(), populates global $_SERVICE_API_KEY.
  A service-key call with no device cookie / X-Wn-Device header creates NO device row (a
  server is not a device).

Admin view: views/api_keys.php (admin-only, page=api_keys).
  Lists keys with name, prefix, scopes, created/last-used timestamps, status.
  Create modal with name + scope checkboxes. Key revealed once after creation.
  Revoke button (soft delete via revoked_at).

Member actions (include/actions/memberActions/serviceApiKeyActions.php):
  createServiceApiKey — name + scopes[] required, returns full_key once
  revokeServiceApiKey — sets revoked_at, cannot be undone
  getServiceApiKeys   — list all keys (never returns key_hash)

Helpers: include/common/serviceApiKeyFunctions.php

## MCP server
JSON-RPC 2.0 over stdio server for AI agent integration.
Located at: admin/mcp/server.php

Does NOT include common.php — wraps the admin HTTP API via cURL.
Authenticates using a service API key (Bearer token).

Environment variables:
  WN_API_URL — Admin API endpoint (default: http://localhost/admin/api/index.php)
  WN_API_KEY — Service API key with scopes for the tools you need (see below)

### MCP tools exposed

Error log tools (scopes: error_log:read, error_log:write):
  list_errors     — paginated error list. Params: page, per_page, level, source_app, search, status
  get_error       — single error entry. Params: error_id (required)
  resolve_error   — mark resolved. Params: error_id (required)
  unresolve_error — reopen. Params: error_id (required)
  get_error_stats — dashboard stats (no params)

Feedback tools (scopes: feedback:read, feedback:write, feedback:admin):
  list_feedback          — paginated feedback list. Params: page, per_page, feedback_type, source_app, status, search, user_id, change_request_id
  get_feedback           — single feedback entry. Params: feedback_id (required)
  get_feedback_stats     — feedback counts by status/type + source apps (no params)
  list_change_requests   — paginated change request list. Params: page, per_page, status, request_type, priority, search
  get_change_request     — single change request with grouped feedback. Params: change_request_id (required)
  create_change_request  — create new CR. Params: title (required), request_type (required: change|addition), description, priority, source_app
  update_change_request  — update CR fields. Params: change_request_id (required), title, description, status, priority, request_type
  group_feedback         — link feedback to a CR. Params: feedback_id (required), change_request_id (required)

### Tool → apiAction mapping
  list_errors → apiGetErrorLogs, get_error → apiGetErrorLog,
  resolve_error → apiResolveErrorLog, unresolve_error → apiUnresolveErrorLog,
  get_error_stats → apiGetErrorStats, list_feedback → apiListFeedback,
  get_feedback → apiGetFeedback, get_feedback_stats → apiGetFeedbackStats,
  list_change_requests → apiListChangeRequests, get_change_request → apiGetChangeRequest,
  create_change_request → apiCreateChangeRequest, update_change_request → apiUpdateChangeRequest,
  group_feedback → apiGroupFeedback

### Available API scopes (from get_available_scopes())
  error_log:read  — Read error logs
  error_log:write — Resolve/unresolve error logs
  users:read      — Read user list
  costs:write     — Record cost entries (COGS, CAC, support)
  costs:read      — Read cost data and reports
  feedback:read   — Read user feedback
  feedback:write  — Submit and manage feedback
  feedback:admin  — Manage change requests and feedback status
  stripe:read     — Read Stripe transactions, revenue, and LTV data
  stripe:write    — Record Stripe transactions

Not all scopes have MCP tools yet — cost and stripe APIs exist as apiActions
but are not wired into server.php. Add handlers to server.php as needed.

### Claude Desktop / Claude Code config
  "mcpServers": { "wave-networks-admin": {
    "command": "php",
    "args": ["/path/to/admin/mcp/server.php"],
    "env": { "WN_API_URL": "https://YOUR_HOST/admin/api/index.php", "WN_API_KEY": "wn_sk_..." }
  }}

  Replace YOUR_HOST with whichever deployment you're targeting
  (e.g. app1.example.com, app2.example.com — each has its own
  admin DB and its own service_api_key table).

Logs to stderr via mcp_log(). Warns if WN_API_KEY is unset.

## Theme management
Bootswatch themes + registered custom themes. Theme stored in cookie (wn_theme)
so PHP can render correct stylesheet on first paint — no FOUC.

Built-in themes: 25 Bootswatch themes (cerulean, cosmo, cyborg, darkly, flatly,
  journal, litera, lumen, lux, materia, minty, morph, pulse, quartz, sandstone,
  simplex, sketchy, slate, solar, spacelab, superhero, united, vapor, yeti, zephyr).
  Default: sandstone. Loaded from jsDelivr CDN.

Custom theme registration (for child apps):
  register_theme($slug, $name, $css_path, $opts)
  $opts: sidebar_mode (dark|glass), created_by_app, is_active
  DB table: registered_theme (main DB). Columns: slug (unique), name, css_path,
    sidebar_mode, created_by_app, is_active. Uses ON DUPLICATE KEY UPDATE.
  Child apps call register_theme() at bootstrap to add app-specific themes.

Theme resolution: get_active_theme() reads wn_theme cookie, validates against
  Bootswatch allowed list + registered_theme table. Falls back to sandstone.
  get_theme_css_url($prefix, $webroot_prefix) returns CDN URL for Bootswatch
  or relative path for registered themes.

JS: assets/js/theme.js
  Populates <select id="themeSelector"> from Bootswatch API + registered themes
  (registered themes passed via data-registered-themes attribute as JSON).
  On change: saves to localStorage + cookie, swaps stylesheet link href.
  Custom themes appear under a "Custom" separator in the dropdown.
  Falls back gracefully if Bootswatch API is down or theme CSS fails to load.

Helpers: include/common/themeFunctions.php, include/common/themeRegistrationFunctions.php

## GDPR compliance system
Admin core provides all GDPR infrastructure. Child apps consume it via shared
helper functions loaded through common.php. All GDPR data lives in the admin
main DB so it's shared across all child apps.

### Database tables (main DB, migrations 2.5 + 2.6)

**consent_version** — versioned legal documents
| Column | Type | Notes |
|--------|------|-------|
| version_id | INT PK AUTO_INCREMENT | |
| consent_type | VARCHAR(50) | e.g. terms_of_service, privacy_policy, marketing_email |
| version_label | VARCHAR(50) | e.g. "1.0", "2.0" |
| effective_date | DATE | When this version takes effect |
| document_url | VARCHAR(500) NULL | Link to full document |
| summary | TEXT NULL | Short description shown to users |
| content | LONGTEXT NULL | Full legal text (for inline display) |
| is_active | TINYINT(1) DEFAULT 1 | Whether this version is current |
| created | DATETIME | |

Seeded with 5 initial types: terms_of_service, privacy_policy, marketing_email,
cookie_analytics, cookie_marketing (all version 1.0).

**user_consent** — immutable audit log of consent events
| Column | Type | Notes |
|--------|------|-------|
| consent_id | BIGINT PK AUTO_INCREMENT | |
| user_id | INT UNSIGNED | |
| consent_type | VARCHAR(50) | |
| consent_version_id | INT NULL | FK to consent_version |
| action | ENUM('granted','withdrawn') | |
| ip_address | VARCHAR(45) NULL | |
| user_agent | VARCHAR(512) NULL | |
| created | DATETIME | |

NEVER update or delete rows — this is an append-only audit trail.

**account_deletion_request** — GDPR Article 17 right to erasure
| Column | Type | Notes |
|--------|------|-------|
| request_id | INT PK AUTO_INCREMENT | |
| user_id | INT UNSIGNED | Uniqueness enforced in application code |
| reason | TEXT NULL | Optional user-provided reason |
| status | ENUM('pending','completed','cancelled') | |
| requested_at | DATETIME | |
| cancel_before | DATETIME | 30 days after requested_at |
| cancelled_at | DATETIME NULL | Set when request is cancelled |
| completed_by | VARCHAR(50) NULL | Who completed the deletion |
| completed_at | DATETIME NULL | |

**data_export_request** — GDPR Article 20 data portability
| Column | Type | Notes |
|--------|------|-------|
| export_id | INT PK AUTO_INCREMENT | |
| user_id | INT UNSIGNED | |
| format | ENUM('json','csv') DEFAULT 'json' | |
| status | ENUM('pending','processing','ready','expired') | |
| file_path | VARCHAR(500) NULL | Server path to export file |
| file_size | INT UNSIGNED NULL | |
| requested_at | DATETIME | |
| completed_at | DATETIME NULL | |
| expires_at | DATETIME NULL | 7 days after completion |

**login_history** — tracks every login attempt (migration 2.6)
| Column | Type | Notes |
|--------|------|-------|
| history_id | BIGINT PK AUTO_INCREMENT | |
| user_id | INT UNSIGNED | |
| ip_address | VARCHAR(45) NULL | |
| user_agent | VARCHAR(512) NULL | |
| browser | VARCHAR(100) NULL | Parsed from user agent |
| login_method | ENUM('password','oauth','remember_me','saml','2fa') | |
| status | ENUM('success','failed') | |
| created | DATETIME | |

**device table upgrades** (migration 2.6) — added columns:
  user_id INT UNSIGNED, browser VARCHAR(100), last_used DATETIME, idx_user_id

### Helper functions

Helpers: include/common/gdprFunctions.php
  record_consent($user_id, $consent_type, $action, $version_id) — append to audit log
  get_consent_status($user_id, $consent_type) — latest status: 'granted', 'withdrawn', or null
  get_all_consent_statuses($user_id) — all types with current status
  get_consent_history($user_id) — full audit trail with version labels
  get_latest_consent_version($consent_type) — latest version row for a type
  get_all_consent_versions() — all types with their latest versions
  request_account_deletion($user_id, $reason) — creates pending request, 30-day cancel_before
  cancel_account_deletion($user_id) — cancels pending request
  get_pending_deletion($user_id) — returns active pending deletion or null
  request_data_export($user_id, $format) — creates export request (blocks duplicates)
  get_latest_export($user_id) — latest export request
  build_export_data($user_id, $shard_id) — collects user data from admin main+shard
  complete_data_export($export_id, $file_path, $file_size) — marks ready, 7-day expiry

Helpers: include/common/loginHistoryFunctions.php
  record_login($user_id, $method, $status) — insert login_history row
  get_login_history($user_id, $limit, $offset) — paginated history
  count_login_history($user_id) — total count
  check_reconsent_needed($user_id) — checks if user must re-accept terms_of_service
    or privacy_policy; returns array of types needing re-consent with version info

Helpers: include/common/deviceFunctions.php (rewritten for session management)
  parse_browser_name($ua) — extracts browser name from user agent
  register_device($cookie_id, $user_id) — stores browser, last_used
  touch_device($device_id) — updates last_used timestamp
  get_user_devices($user_id) — lists all devices with api_key join
  revoke_device($device_id, $user_id) — deletes device + api_key (user-scoped)
  revoke_all_other_devices($user_id, $current_cookie_id) — revokes all except current

### Login flow integration
loginActions.php modifications:
  LOGIN: records login history (success/failed), registers device with user_id,
    calls check_reconsent_needed() → redirects to auth/consent.php if needed.
  REGISTER: validates agree_terms checkbox, records consent for ToS + Privacy Policy.
  VERIFY 2FA: records login history, checks re-consent.

### Re-consent flow
When consent_version gets a new row for terms_of_service or privacy_policy,
check_reconsent_needed() detects users who haven't accepted the latest version.
On next login, they're redirected to auth/consent.php which displays updated
policies and requires acceptance before entering the app.

Auth pages: auth/consent.php (admin), auth/consent.php (child-app — same UI,
  child-app template). Action: consentActions.php → acceptReconsent.

### Legal documents: versioned Privacy Policy / Terms (main 5.3)
include/common/legalFunctions.php. Admin › Settings › Privacy & Terms (views/legal.php) edits a
DRAFT (consent_version_draft) in markdown per app (app_slug = child dir, '' = whole site);
publishing inserts a NEW consent_version row (label, effective_date — today or scheduled —
summary = "what changed", requires_reacceptance, published_by/_at, content_sha256). A published
row is NEVER updated or deleted (scripts/legal-versioning-probe.php fails the deploy on any
UPDATE/DELETE of consent_version, bar the one start-over below). In force = newest published + effective, app's own before ''.
Public: /admin/legal/privacy|terms[/v/<label>] (legal.php; forwards to the app's own page).
Child extension point: legal.json at the app root ({"privacy_policy": {"path": "privacy",
"default": "legal/privacy_policy.md"}, ...}) — public path + text seeded as 1.0.
Acceptance: user_consent.source + ip_hash; wn_legal_pending() = what check_reconsent_needed()
returns; actions getLegalStatus / acceptLegalUpdate; assets/js/legal-notice.js shows the
one-time notice (web + device shell via build_shell map). Render with wn_legal_render_public().
API: include/actions/apiActions/legalApiActions.php, scopes legal:read / legal:write
(on the monitoring key): apiGetLegalDocument (in force + history + draft), apiSaveLegalDraft (staff then
publish from the admin page), apiResetLegalHistory (confirm=<type>:<app>): wn_legal_reset_history() deletes
every version of ONE app's document and publishes the given text as 1.0, re-acceptance off. It is the only
code allowed to delete consent_version rows (legal-versioning-probe); acceptances stay in user_consent, so
earlier acceptors get the one-tap 'first' notice. The whole-site ('') document can't be reset.
More documents (2026-10-20): an app or sub-admin declares them in its legal.json "documents"
({"beta_agreement": {"title", "word", "path", "default"}}). Versioned, seeded, edited on Privacy & Terms
(tab shown for that app only) and served at <mount>/<path> exactly like the core two, but NOT account
documents (wn_legal_account_types() = privacy + terms only): never in sign-up, the notice or the gate;
the declaring app asks for it where it applies. wn_legal_app()'s fallback skips sub-admins (beta/ sorted
before the app's own folder and became "the app" for admin pages and the device API).

### Child app usage
Child apps get all GDPR functions for free via common.php include chain.
Child apps build their own Privacy & Data UI (views/privacy.php) calling
the shared helper functions. Child apps add app-specific data to exports
(items, preferences, history) on top of admin's build_export_data() base.

**An API refusal is never silent.** `require_api_scope()` answers 401 when there is no service
key and 403 when the key lacks the scope, naming the scope (never the key), and `api/index.php`
keeps that status instead of flattening it to 400. An action name the deployment does not
dispatch is refused by name with 404 (`wn_refuse_unknown_action()` in
`include/common/apiDispatchFunctions.php`, reading the same action files the glob includes).
Before 2026-09-18 both cases answered `200 {"error":"","results":[]}` — identical to "nothing
found", so a caller could not tell a refusal from an empty result. `scripts/api-envelope-probe.php`
(in the deploy, portable with `--root`) holds every endpoint to it.

**One clock: UTC.** PHP runs in UTC (`date_default_timezone_set('UTC')` in `include/bootstrap.php`
and `common_readonly.php`) and every database connection is opened with
`PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'"`, so `NOW()`, `CURRENT_TIMESTAMP`,
every `DEFAULT CURRENT_TIMESTAMP` column and every `date('Y-m-d H:i:s')` mean the same thing. A
stored datetime is UTC whoever wrote it; a person's own zone is applied only when showing or
reading a time (see an app's own timezone helper). `include/common/clockFunctions.php` holds the
helpers (`wn_clock_init_pdo`, `wn_clock_pdo_options`, `wn_clock_check`) and
`scripts/clock-probe.php` (in the deploy, and portable with `--root`) fails the build on a
connection opened without it. Until 2026-09-18 MySQL used the host's local zone while PHP used
UTC, so SQL-written and PHP-written timestamps disagreed by the zone offset. Rows written before the
change are in the old local zone and were left alone, so timestamps from 2026-09-18 until the
next DST end read an hour earlier than the rows above them.

**Encrypted backups (off until a key is set).** `include/common/backupFunctions.php` +
`scripts/wn-backup.php` + `cron/minutes/60/backup.php`. Once a day (`$backup_hour_utc`, default 10;
catch-up if the newest is over 36h old) the cron spawns `wn-backup.php run`, which streams EVERY
database this deployment owns (admin main, `$shardConfigs`, each sibling child app's main + shards,
every shard_config row, the same list as db_size_known_databases()) plus `$files_location`
(minus `sessions/` and symlinks) into ONE file encrypted to a backup PUBLIC key: X25519 sealed box
for a per-file key + crypto_secretstream frames, plaintext never on disk. The host can write a
backup and never read one. Key: `$backup_public_key` in config.php or `<backup dir>/backup.pub`;
backup dir = `$backup_dir` or `backups/` beside `files/` (above public_html, 0700); newest
`$backup_keep_local` (3) kept; each `.wnbk` has a plain `.json` manifest (table row counts, file
count, ciphertext sha256, no user data) so a puller checks it without decrypting. The PRIVATE key
lives with the owner only — never on a host, never on a key server.
`wn-backup.php stream --pub B64` writes the same encrypted stream to STDOUT (manifest as the last
STDERR line, "WNBK-MANIFEST {json}") and nothing to the host's disk, so a backup puller can start
it over SSH on hosts whose cron kills long jobs.
Each database's connection is retried (5s, 20s, 60s) on connection-level errors, since a shared MySQL
server can refuse one briefly mid-run; the final error names the database.
`wn-backup.php keygen|verify|restore` run anywhere with php + sodium, no app config. Runs log to
cron_log (`job = backup`); failures go to the error log. Test: `tests/backup-roundtrip-test.sh`
(Docker MariaDB, needs pdo_mysql).

**Schema drift watches itself.** `cron/minutes/60/schema_audit.php` runs `schema_audit_run()`
once a day over core main + shards and every child app on the deployment (the same engine as
the `apiSchemaAudit` API action), writes the summary to `cron_log` (`job = schema_audit`, read
with the `listCronRuns` admin action) and, when a database drifts, is unreadable or has a
failed migration, writes an ERROR to the error log where admin and monitoring already look. A
"table doesn't exist" line in an application log should no longer be how drift is discovered.

**Erasing a user's child-app data (every child app with per-user rows must do this).**
Users are deleted from admin (deleteUser), from admin's hourly cron (30-day self-delete,
cron/minutes/60/process_account_deletions.php) and similar paths that never load a child
app, so an in-request `register_delete_user_data_hook()` alone misses them. Every
`delete_user_data()` records a `user_deletion_event` row (main 5.1); each child app:
```php
register_user_deletion_purge('myapp', 'myapp_purge_user');     // include/common/*.php
process_user_deletion_events('myapp', 'myapp_purge_user');     // cron, every few minutes
```
The purge is `function(int $user_id, ?string $shard_id)`, must be idempotent (it also runs
in-request when the app is loaded), and its result is kept per app in
`user_deletion_event_app` (failed ones retry up to 20 times). An app deployed later still
catches up. For rows owned by ids deleted before events existed, call
`record_missing_user_deletions($ids)`, which records events only for ids no longer in `user`.

### Admin compliance actions
Action file: include/actions/memberActions/userComplianceActions.php
  adminResetPassword     — reset user password with optional email notification
  adminRevokeSession     — revoke a single device session for a user
  adminRevokeAllSessions — revoke all device sessions for a user
  adminCancelDeletion    — cancel a pending account deletion request

Admin UI: views/user_edit.php — 5-tab compliance dashboard (Profile, Consent,
  Login History, Sessions, Data & Deletion) accessed from Users list.

## Test account
Test user: the account named by `$test_account_email` in config (or `TEST_ACCOUNT_EMAIL`), default **test@temporarydemo.com** (`user.is_test_account = 1`). An install that already has a flagged test account keeps using it.

Seed script: `admin/scripts/create_test_user.php` (idempotent, CLI-only, bootstraps
via `common_readonly.php`). Run once per deployed admin host after migration 3.4
reaches it. See `admin/scripts/README.md` for run instructions.

The `is_test_account` flag has two semantic exemptions:
  - **Infinite action log retention** — action log TTL sweepers must exclude
    rows where the actor is a test account (see Phase1-T4 redaction policy).
  - **Re-consent exemption** (T8) — `check_reconsent_needed()` must skip test
    accounts so automated suites never trip the consent interstitial.

Rules:
  - NEVER store real PII against this user. It exists solely for automated
    end-to-end suites and Phase 3 service-impersonation flows.
  - The password is a discarded random 64-char hex — this user is never
    reached via a real password login.
  - Treat it as a normal user for every other invariant (shard assignment,
    homedir, consent audit log, notifications, etc.).

## Versioning & update checks
Version constants defined in include/definition.php:
  WN_ADMIN_VERSION — current admin core version (e.g. '1.0.0')
Child apps define WN_CHILD_APP_VERSION in their own definition.php.

Semantic versioning: MAJOR.MINOR.PATCH. Bump the constant + create a git tag
on each release (e.g. git tag -a v1.0.0 -m "Initial release").

Update check system:
  Helpers: include/common/updateCheckFunctions.php
    check_for_updates($force = false) — queries https://subtheme.com/api/versions
      Caches result to config/.update_check_cache.json (24h TTL).
      Returns stale cache if API unreachable.
    fetch_version_api($url) — cURL with file_get_contents fallback
    fetch_changelog($component, $fromVersion) — full changelog with diffs

  Action: include/actions/memberActions/updateCheckActions.php
    checkForUpdates — AJAX action, force-refreshes update check (admin only)

  Dashboard: views/dashboard.php auto-checks on load (cached, cheap).
    Shows dismissible alert banner when outdated with version comparison,
    release dates, and migration badges. Links to subtheme.com/docs/changelog.

  Settings: views/settings.php — System Info card shows Admin Version and
    Child App Version. Updates card with "Check for Updates" button (AJAX).

Public API (no auth): https://subtheme.com/api/versions
  No params — lightweight version summary for both components
  ?component=admin — full admin changelog with diffs
  ?component=child-app — full child-app changelog with diffs
  ?component=admin&from=1.0.0 — changes since version 1.0.0

Changelog generation: generate_changelog.php (in public_html/ root, not admin/)
  CLI script run locally before deploy. Reads git tags and history from each
  sub-repo (admin/, child-app/), outputs JSON to site/api/versions/data/.
  Usage: php generate_changelog.php [admin|child-app]

## Branding settings
Admin UI: views/settings.php — branding tab.
Form field names (important for programmatic updates):
  logo          — Logo file upload (navbar, login page)
  logo_dark     — Dark mode logo variant
  favicon       — Favicon file upload
  site_name     — Display name shown in navbar and page titles
  site_short_name — Short name for PWA manifest and browser tabs
  site_description — Site description for meta tags
  theme_color   — Hex color for PWA manifest and browser chrome

Storage: auth_settings table in main DB (row setting_id = 1).
API (scope branding:admin, on the monitoring key; brandingApiActions.php, nokemo task #2816):
  apiGetBranding — the row (no files) + is_default (site_name still core's 'Admin').
  apiSetBranding — site_name, site_short_name, site_description, theme_color (= light),
    theme_color_dark, background_color_light/dark; files as base64 logo_b64+logo_name,
    logo_dark_b64+logo_dark_name, favicon_b64+favicon_name (same 2 MB / type /
    branding_validate_asset rules as saveBranding; PWA icons regenerated). Omitted = kept.
    only_if_default=1 changes nothing once an admin has named the site (data.skipped).
  nokemo's provisioning runner seeds every new app from its repo (scripts/app_branding.py).
Access: get_branding() returns all values. Available to child apps and
  websites via common_auth.php (no session required).

## Active coding rules — follow when writing any code in this repo

DO:
- Escape out of PHP for HTML — never echo HTML from within PHP strings
- Use <?= $var ?> shorthand for output, always h() for user-supplied data
- Use sanitize($val, SQL) for any DB value not already sanitized
- Flat if($_POST['action'] == 'x') blocks in action files — no dispatcher
- Collect validation errors in $errs array before setting $_SESSION['error']
- Always set $_SESSION['success'] when an action completes successfully
- New helpers go in admin/include/common/ — glob picks them up automatically
- New actions go in admin/include/actions/[memberActions|apiActions|loginActions]/
- Migration files: decimal versioning (1.0, 1.1, 2.0), no START TRANSACTION/COMMIT (runner handles it)
- Update $db_version or $shard_version in common.php WITH EVERY MIGRATION
- Use IF NOT EXISTS in CREATE TABLE statements (makes migrations rerunnable)
- Asset paths: relative not absolute (../admin/assets/ from child, assets/ from admin)
- __DIR__-based paths for all includes (never relative paths like ../../)

DO NOT:
- Edit vendor/ ever
- Write to core DB tables (user, device, api_key, etc.) from child app code
- Echo HTML strings from PHP — escape out instead
- Use absolute asset paths
- Skip h() or sanitize() for any output
- Add business domain logic (plans, billing, coaching) to this repo
- Create a new $db PDO connection — use the global $db set in common.php
- Store credentials anywhere except admin/config/config.php (gitignored), or a p3sig
  bundle in key-server mode (include/common/runtimeSecretFunctions.php)
- Create new API endpoint files — use action files instead
- Edit existing migration files — always create a new version
- Manually update the db_version table — the migration system handles it
- Set $_SESSION['error'] immediately on first validation failure (collect all errors first)

## Template pattern
<?php if ($someCondition) { ?>
<div class="something"><?= h($userData['field']) ?></div>
<?php } ?>

## Action file pattern
if ($_POST['action'] == 'addUser') {
    $errs = array();
    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!$_POST['email'])      { $errs['email'] = 'Email required.'; }
    if (count($errs) <= 0) {
        // do the thing
        $_SESSION['success'] = 'User added.';
        $data['user_id'] = $newId; // optional: return data to JS
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

## API response format (from admin/api/index.php)
{
  "error":   "",
  "success": "Action completed.",
  "info":    "",
  "warning": "",
  "results": { /* $data array */ }
}

## Migration file template
-- Migration X.X for [Main/Shard] Database
-- Brief description of changes
-- ⚠️ REMINDER: Update admin/include/common.php $db_version = X.X;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";
-- SQL here

Note: Do NOT wrap DDL (CREATE TABLE, ALTER TABLE, DROP TABLE) in
START TRANSACTION / COMMIT — MySQL DDL causes implicit commits.
The migration runner handles transactions automatically and gracefully
skips commit if DDL already auto-committed. Migration failures are
logged to the admin error_log DB table as WARNING level.

## Specialized sub-CLAUDE.md files
db_migrations/CLAUDE.md            — migration version rules (read before any DB work)
admin/include/actions/CLAUDE.md    — action file patterns (read before any API work)
