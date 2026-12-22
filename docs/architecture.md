# Architecture

A modular monolith: one plugin, a small core, and one module per studio.
`aiw_` is the technical prefix for stored data, hooks and capabilities ([ADR-012](decisions.md)).

```
Studio modules:  Content  Keyword  Product  Media  Publishing  Skills  AI Control  Analytics
                    |  (core contracts and WordPress hooks only)  |
Core:            Modules · Permissions · Settings · Jobs · Audit/Logs · REST · i18n · AI Gateway
                    |
Platform:        WordPress · WP AI Client · Connectors · Action Scheduler · WooCommerce (optional)
```

## 1. Bootstrap and lifecycle
- The main file only checks requirements (WordPress 7.0, PHP 8.2), loads the autoloader and
  Action Scheduler, and starts the kernel. The check itself runs on old PHP and shows a notice.
- No Composer packages are needed at run time except Action Scheduler, shipped in the ZIP.
- WooCommerce is optional, so it is not declared as a required plugin.

| Stage | Behaviour |
|---|---|
| Activate | Check requirements, install tables, add capabilities, schedule cleanup |
| Every request | Register modules, then boot those that are available and enabled |
| Update | Compare stored schema versions and run pending migrations (activation does not fire on update) |
| Deactivate | Unschedule jobs; keep all data |
| Uninstall | Remove data only if the owner switched on "delete data on uninstall" |

## 2. Modules

```php
interface Module {
    public function id(): string;                        // "skills"
    public function requirements(): Requirements;        // modules, plugins, WordPress version
    public function register(Container $services): void; // bind services; no side effects
    public function boot(Context $context): void;        // add hooks, routes, screens, tasks
    public function capabilities(): array;               // capability => default roles
    public function migrations(): array;                 // ordered schema steps
}
```

- Built-in modules are listed by the kernel; add-ons join through the `aiw_register_modules` filter and declare the module API version they target.
- Two passes: all modules `register`, then all `boot`, in dependency order.
- A missing requirement, dependency cycle or startup exception disables that module with a visible reason.
- The container is deliberately tiny (`bind`, `get`, `has`), not a framework.
- A module may use core contracts and another module's published `Contracts` namespace, never its internals or tables.

**Core contracts:** `AiGateway`, `JobQueue`, `Logger`, `AuditLog`, `Settings`, `SkillResolver`.
`SkillResolver` is implemented by the Skills module; when it is off, core returns an empty result,
so Content and Product still work.

**No workflow engine.** Each module owns its own states; see
[ADR-011](ADRs/ADR-011-workflow-state-and-execution.md).

## 3. Permissions
Custom capabilities are checked, never role names.

| Capability | Allows | Default roles |
|---|---|---|
| `aiw_manage` | Modules and general settings | Administrator |
| `aiw_manage_ai` | Providers, policies, limits | Administrator |
| `aiw_view_usage` | Site-wide usage and cost | Administrator |
| `aiw_use_ai` | Start AI requests (spends money) | Administrator, Editor, Shop manager |
| `aiw_manage_skills` | Create, activate, disable Skills | Administrator |
| `aiw_import_products` | Prepare imports | Administrator, Shop manager |
| `aiw_approve_product_changes` | Apply product changes | Administrator, Shop manager |
| `aiw_debug_capture` | Switch on and read troubleshooting capture | Administrator |

Object actions also require the WordPress or WooCommerce capability (`edit_post`, `edit_product`).
Other studios add their capabilities when specified.

## 4. Events
Events are ordinary WordPress actions; we add no event bus.
- Name `aiw_<area>_<past_tense>`, for example `aiw_ai_request_completed`, `aiw_skill_version_activated`, `aiw_job_failed`.
- One argument: a read-only event object (id, time, user, data). Fields are only ever added.
- Listeners are optional observers: an operation must be correct with none attached.
- Changing behaviour is done through a small set of documented filters, not events.

## 5. Background jobs

```php
interface JobQueue {
    // $userId is the person who started the work; null only for system maintenance.
    public function dispatch(string $type, array $args, ?int $userId, int $delaySeconds = 0): string; // job uuid
    public function recurring(string $type, int $intervalSeconds): void;   // system maintenance only
    public function cancel(string $uuid): void;
}
```

- Driver 1: Action Scheduler. Driver 2: WP-Cron, used only if Action Scheduler cannot start.
- Action Scheduler is itself usually triggered by WP-Cron, so the fallback does not help a site
  whose cron is broken. Site Health reports a stalled queue and suggests a real server cron.
- Arguments hold ids, not large data or secrets. Handlers are safe to run twice.
- Large work is split into batches with a saved cursor and a time budget of about 20 seconds.
  A single AI call can take longer; its timeout follows the host limit.
- Retries are counted by us, with growing delays and a fixed maximum.

**Identity and permissions**
- The initiating user's id is stored on the job for attribution and audit.
- A job does not sign in as that user or change WordPress's current user. Permissions are checked
  explicitly against the stored id (`user_can`), and the author or actor is passed explicitly.
- Capabilities are checked when the job runs and again before each sensitive batch. A removed
  user or lost capability stops the job and records why.
- Before applying an approved change (publishing, product, price, stock, SKU), the job confirms that
  the approval still exists, the approver still has the capability, the approved content matches its
  stored checksum, and the target has not changed since approval. Otherwise it stops and asks again.

## 6. Settings
- One option per module (`aiw_<module>_settings`), registered with a schema and sanitizer.
- Large or rarely used options are not autoloaded. Personal preferences go in user meta.
- We store no provider keys (see AI Control Center).

## 7. Database install and upgrades
- Each module has its own integer schema version and ordered migrations.
- Migrations are additive and forward-only, safe to re-run, and protected by a lock.
- Large data backfills run as jobs.
- A failed migration disables that module and reports it. Destructive changes need owner approval.

## 8. Data model
WordPress storage is used where it fits: options (settings, AI policies, model overrides),
a private post type `aiw_skill`, post meta (which AI request and Skill versions produced a
draft), user meta, transients (discovery cache). Products are read and written only through
WooCommerce's own data classes, which keeps high-performance order storage compatibility.

| Table (`{wp}aiw_…`) | Owner | Holds | Key columns / indexes | Default retention |
|---|---|---|---|---|
| `jobs` | Core | Job status shown to users | uuid, module, type, status, progress, cursor, initiating user, error | 30 days after finish |
| `audit_log` | Core | Who changed what | time, user, action, object, safe before/after | 12 months |
| `diagnostic_log` | Core | Technical problems and troubleshooting capture | time, level, channel, message, context, expires_at | 14 days; capture 24 hours |
| `ai_requests` | AI Gateway | One row per attempt, no prompt text | request uuid, attempt, time, user, module, task, provider, model, status, error class, units, cost, currency, price snapshot, latency, Skill manifest | 13 months |
| `ai_counters` | AI Gateway | Atomic budget and rate counters | unique(scope, period), spent, reserved, count | Rolling |
| `skill_versions` | Skills | Immutable Skill versions | unique(skill, version), body, metadata, checksum, author | Kept |
| `skill_test_runs` | Skills | Test results | skill version, user, input, output, checks, request uuid | 30 days |

Action Scheduler owns its own tables. Keyword, import and media tables are designed with their studios.
Only the owner writes to a table. Times are stored in UTC. Stored user ids are covered by
WordPress personal data export and erase.

## 9. Logging, secrets and privacy
- Levels error, warning, info, debug (debug off by default).
- **Secrets:** one redactor runs before anything is written to logs, audit records, job errors, events
  or REST errors. It removes authorization headers, the values of configured Connector keys and
  key-like strings. Provider error text is truncated and treated as untrusted.
- **Prompts and outputs are not logged.** (Skill test runs are stored results, not logs; see
  [Skills Studio](studios/skills.md#test-data-privacy-and-retention).)
- WordPress Site Health shows requirements, cron and queue health, provider configuration and migration state.

**Troubleshooting capture** of prompts and outputs:

| Rule | Value |
|---|---|
| Activation | Explicit, by a user with `aiw_debug_capture`, with a warning; recorded in the audit log |
| Active window | 1 hour, then off by itself |
| Retention | Deleted 24 hours after each entry is written; expired entries are never shown, even if cleanup is late |
| Access | `aiw_debug_capture` only; a notice shows while capture is on |
| Limits | Redacted like all logs; not exported or included in support files; can be deleted at any time |

## 10. REST API
- Namespace `aiw/v1`. Every route has a `permission_callback` and an argument schema.
- Cookie with nonce for the admin screens; application passwords for trusted tools.
- Errors are `WP_Error` with stable codes. Lists are paginated with the standard total headers.
- Long work returns `202` with a job uuid. Requests that cost money accept an idempotency key.
- Secrets are never returned. Breaking changes need `v2`.
- Admin screens use WordPress's own UI components, shipped already built.

## 11. Internationalization and RTL
- English source strings, one text domain, Persian translation shipped for PHP and JavaScript.
- CSS uses logical properties (start/end) so right-to-left needs no second stylesheet.
- Interface language and content language are chosen separately.
- Jalali is a display and input format; storage stays Gregorian UTC. It must not rely on optional PHP extensions.
- One shared normalizer handles Persian/Arabic letters, digits and half-spaces for search and matching.

## 12. Security boundaries
| Boundary | Rule |
|---|---|
| Browser to server | Capability, nonce, schema validation, output escaping |
| AI output | Untrusted: sanitized before saving, never executed, never applied without approval |
| Imported files, web pages, Skills | Data only. They cannot change permissions, policy or limits |
| Outbound calls | HTTPS with safe remote requests; custom endpoints set only by administrators |
| AI actions | V1 gives models no tools and no ability to act on the site |
| Keys | Stored and supplied only by WordPress Connectors; never logged or sent to the browser |
| Privacy | Screens state which content is sent to which provider |

Limit to state openly: any other active plugin can read keys and data on the same site.

## 13. Performance boundaries
- No AI calls, remote calls or heavy queries while a visitor loads a page.
- Admin assets load only on our screens. Module code loads only when needed.
- Log and usage tables are indexed, paginated and purged on schedule.
- Imports run in resumable batches. Media is generated by outside services; the server only downloads and saves results, within upload and memory limits.
- Target hosting: shared hosting with about 30-second request limits.

## 14. Testing strategy
- Unit tests for resolution, policy, limits, cost and matching logic; integration tests on real WordPress and database.
- A fake provider adapter used only by tests, so automated runs cost nothing. A small manual suite uses real providers.
- Matrix: PHP 8.2 to current, WordPress 7.0 and current, with and without WooCommerce, MySQL and MariaDB.
- Coding standards and static analysis on every change. Every route gets a permission test.
- Persian and right-to-left checks on every screen; upgrade tests from the previous release.
- A marker key is planted and then searched for in every table, log, response and page.
- Jobs: a user who loses a capability, or a target changed after approval, stops the job.
