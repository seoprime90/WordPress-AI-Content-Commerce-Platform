# PROD-003: implementation blueprint

How to build the core and the first AI request. [Architecture](../architecture.md) and
[AI Control Center](../studios/ai-control-center.md) define *what*; this document defines *how* and
does not repeat them. If they disagree, they win and the difference is raised.
Related: [tasks](PROD-003-task-plan.md), [risks and approvals](PROD-003-risk-register.md),
[verification](PROD-003-technical-verification.md). Signatures below are design, not code.

## 1. Repository and plugin structure

```
plugin/                      everything that ships in the ZIP
  aiw-platform.php           header, requirement guard, autoloader, Action Scheduler, kernel start
  requirements.php           version checks written so old PHP can parse them
  uninstall.php              removes data only if the owner chose to
  LICENSE                    GPL-2.0-or-later
  src/
    Kernel.php               startup order
    Contracts/               public interfaces and data objects
    Core/                    Modules, Container, Permissions, Settings, Jobs, Database,
                             Audit, Logging, Rest, I18n, Privacy
    Gateway/                 Pipeline, Policy, Budget, Usage, Errors
    Gateway/Adapters/WpAiClient/
    Modules/<Name>/          Module.php, Contracts/, internals (added per studio)
  libraries/action-scheduler/  unmodified upstream release with its licence
  assets/src, assets/build   admin scripts and styles; built files are shipped
  languages/                 template and fa_IR translations
tests/                       unit, integration, concurrency, fixtures (never shipped)
tools/                       build and packaging
docs/
```

- **Namespace** `Aiw\`, PSR-4 from `plugin/src/`, loaded by our own small autoloader. Composer is for
  development only; the ZIP has no `vendor/`. Coding standards are configured to allow PSR-4 file names.
- **Folder and text domain** `aiw-platform` are working names. They must be final before the first
  release, because renaming the folder deactivates installed copies (decision D6).
- **Contracts and implementations:** code outside a component depends only on `Aiw\Contracts\*` or a
  module's own `Contracts`. A static-analysis rule enforces it. The WordPress AI Client is referenced
  only under `Gateway/Adapters/WpAiClient/`.

### Startup order
| When | Step |
|---|---|
| File load | Requirement guard. On failure: admin notice and stop. Then autoloader, and `require` Action Scheduler directly in the main file (it registers itself on `plugins_loaded` priority 0, so it cannot be loaded on a later hook) |
| `plugins_loaded` 10 | Kernel builds the container and core services; collects modules (`aiw_register_modules`) |
| `init` 1 | Action Scheduler initialises and fires `action_scheduler_init`; only now may its functions be called |
| `init` 5 | Load translations; run pending migrations if stored versions differ; `register` all modules |
| `init` 25 | `boot` modules (after core registers connectors at 15 and passes keys at 20); collect tasks and jobs |
| `rest_api_init` | Register routes |

Activation does the requirement check, core migrations and capability grants, and nothing that needs
`init` or Action Scheduler: on the activation request the bundled copy is loaded too late to
initialise. Recurring jobs are scheduled on the first normal request afterwards.

### Action Scheduler initialization
- Ready means `action_scheduler_init` has fired (`Action_Scheduler::is_initialized()` confirms it). No
  `as_*` call is made before that. A dispatch that happens earlier writes the job row and schedules it
  from that hook.
- Recurring actions are registered on each normal request from `action_scheduler_init`, only if
  `as_has_scheduled_action()` finds none, with the unique flag.
- A scheduling call that returns `0` has not created an action. The job stays `queued`, and a periodic
  sweep schedules queued jobs that have no pending action. Duplicate actions are harmless because of the claim.
- WP-Cron is used only if Action Scheduler is still not initialised after `init` priority 1.

Sources: [usage](https://actionscheduler.org/usage/) and [API](https://actionscheduler.org/api/).

### Container
`bind(string $id, Closure $factory)`, `get(string $id)`, `has(string $id)`. Services are shared and
built on first use. Only core may bind core ids; a module rebinding one is rejected. No autowiring.

### Translations and RTL
`load_plugin_textdomain` on `init` (we are not hosted on WordPress.org); `wp_set_script_translations`
for JavaScript. One stylesheet using logical properties. Source strings are English; `fa_IR` ships with
the plugin. Stored messages are codes plus data and are translated when shown.

### Action Scheduler and licences
Bundle a tagged upstream release (4.x) unmodified under `libraries/`, record the version, and update it
deliberately. WordPress runs the newest copy present on the site, so we use only documented functions
and test with WooCommerce's copy too. Our files are GPL-2.0-or-later; Action Scheduler is GPL-3.0, so
the ZIP as distributed is GPL-3 and includes both licence texts.

## 2. Core components

Each lists contract, dependencies (D), failure (F), security (S), tests (T), acceptance (A).

### 2.1 Bootstrap and requirements
Checks WordPress and PHP versions and starts the kernel.
`Kernel::start(): void`. **D** none.
**F** Unmet requirement: no other file loads; a notice says why; activation is refused with the same
message. A kernel exception is logged and shows a notice; it never breaks the front end.
**S** No direct file access; notices only to users who can manage plugins.
**T** Unit: version matrix. Integration: activate, deactivate, reactivate, uninstall with and without
data removal. **A** Activating on a supported site changes nothing visible to visitors; on an
unsupported one there is no fatal error.

### 2.2 Module registry
Orders, starts and isolates modules.
```php
interface Module {
    public function id(): string;
    public function apiVersion(): int;              // module API version targeted
    public function requirements(): Requirements;
    public function register(Container $c): void;
    public function boot(Context $context): void;
    public function capabilities(): array;          // capability => default roles
    public function migrations(): array;            // Migration[]
}
interface ModuleRegistry {
    public function add(Module $m): void;
    public function status(string $id): ModuleStatus;  // active | disabled | unavailable | failed, with reason
}
```
**D** container, settings, logger. **F** Unmet requirement, cycle, duplicate id, wrong API version or
any `Throwable` in `register`/`boot` marks that module and its dependants `unavailable` or `failed`;
others continue. **S** Add-on modules are ordinary PHP with full site access; the registry is not a
sandbox. **T** Unit: ordering, cycles, duplicates, failure isolation. Integration: the fixture module
registers, boots, is disabled and re-enabled. **A** A throwing module never takes down another.

### 2.3 Container
As above. **D** none. **F** Unknown id or circular build throws a named exception. **S** No service is
built from request data. **T** Unit. **A** One instance per id; core ids cannot be replaced.

### 2.4 Capabilities and permissions
```php
interface Permissions {
    public function allows(int $userId, string $capability, ?int $objectId = null): bool; // user_can
    public function require(int $userId, string $capability, ?int $objectId = null): void; // throws Forbidden
}
```
**D** none. **F** Unknown user or capability means no. **S** Services never read the current user; the
caller passes the id (REST passes `get_current_user_id()`). Object writes also check the WordPress
capability. Grants happen on activation and when a module is first enabled, and are not re-added after
an owner removes them. **T** Role matrix for every capability; user 0; deleted user. **A** Each route
and job refuses a user without the capability.

### 2.5 Settings
```php
interface Settings {
    public function get(string $module, string $key): mixed;          // schema default if unset
    public function update(string $module, array $values, int $actorId): void;
    public function declare(string $module, Schema $schema): void;
}
```
**D** permissions, audit log. **F** Invalid values are rejected whole; a corrupt stored value reads as
the default and is logged. **S** No secrets; a schema field may not be secret-typed. Writes need
`aiw_manage` or `aiw_manage_ai` and are audited. **T** Sanitizing, defaults, autoload flags.
**A** Invalid input never reaches storage.

### 2.6 Job queue
```php
interface JobQueue {
    public function register(string $type, JobHandler $handler): void;
    public function dispatch(string $type, array $args, ?int $userId, int $delaySeconds = 0): string;
    public function recurring(string $type, int $intervalSeconds): void;
    public function cancel(string $uuid): void;
    public function find(string $uuid): ?JobStatus;
}
interface JobHandler { public function handle(JobContext $job): JobOutcome; } // done | continue(cursor) | retry(delay) | fail
```
**D** database, logger, permissions; Action Scheduler. **Flow:** write the `jobs` row, then schedule
with the uuid as the only argument, following
[Action Scheduler initialization](#action-scheduler-initialization). The runner claims the row with a conditional update from `queued`
to `running`, so a duplicate trigger does nothing.
**F** Handler exception: `failed` with a redacted message, or re-queued up to the maximum attempts. A
job left `running` past its lease is re-queued. Unknown type: `failed`. If Action Scheduler cannot
start, the WP-Cron driver schedules the same uuid.
**S** Re-check capability inside the handler; never set the current user; arguments are ids only.
**T** Claim race, retry limit, lease recovery, cancel, both drivers, removed user.
**A** Each job runs to one final status; a duplicate trigger has no effect.
Job statuses are exactly `queued`, `running`, `succeeded`, `failed`, `cancelled` (**Approved**, D2; see
[ADR-011](../ADRs/ADR-011-workflow-state-and-execution.md)). Handler outcomes map to them: `done` to
`succeeded`, `continue` and `retry` to `queued`, `fail` to `failed`. Approval states for Studio changes
are not part of this milestone.

### 2.7 Audit and logging
```php
interface Logger   { public function log(string $level, string $channel, string $message, array $context = []): void; }
interface AuditLog { public function record(int $actorId, string $action, ObjectRef $object, array $before = [], array $after = []): void; }
interface Redactor { public function redact(mixed $value): mixed; }
```
**D** database. **F** Logging never throws; if the table is unusable it falls back to `error_log` with
the redacted line. A failed audit write **stops** a consequential change.
**S** Everything passes the redactor: authorization headers, keys named like secrets, key-like strings,
URL query strings and credentials. Messages are truncated. Exception traces with arguments are not
stored. Reading needs `aiw_manage`.
**T** Canary secrets in every field, nested arrays and provider error text. **A** No canary reaches
storage, `error_log`, REST or screens.

### 2.8 Database and migrations
```php
interface Migration {
    public function component(): string;   // "core", "gateway", module id
    public function version(): int;
    public function up(SchemaBuilder $db): void;   // additive; safe to run again
    public function verify(SchemaBuilder $db): bool;
}
```
**D** logger. **Rules:** lock with `WP_Upgrader::create_lock`; `dbDelta`, then `verify` checks columns,
indexes and engine before the version is stored. All tables are InnoDB.
**F** Failure keeps the old version and disables that component; a `core` or `gateway` failure blocks
AI requests and shows a notice. No automatic rollback or destructive step. A newer stored version than
the code (downgrade) disables the component without altering data.
**S** Table names are fixed; queries use `$wpdb->prepare`.
**T** Fresh install, upgrade from each release, rerun, interrupted run, lock held, missing privilege.
**A** Running twice changes nothing.

Tables in the first milestone: the five below. `skill_versions` and `skill_test_runs` come with the
Skills module. All have the `{wp}aiw_` prefix and store times in UTC.

| Table | Columns | Indexes |
|---|---|---|
| `jobs` | id, uuid, module, type, args (JSON), user_id, status, attempts, max_attempts, lease_until, cursor, progress, error, created_at, updated_at, finished_at | unique uuid; (status, lease_until); user_id |
| `audit_log` | id, created_at, actor_id, action, object_type, object_id, before (JSON), after (JSON) | created_at; actor_id; (object_type, object_id) |
| `diagnostic_log` | id, created_at, user_id, level, channel, message, context (JSON), expires_at | created_at; (channel, level); expires_at; user_id |
| `ai_requests`, `ai_counters` | See [Ledger](#ledger) | |

### 2.9 REST foundation
A route definition holds method, path, argument schema, capability and handler.
**D** permissions, logger. **F** Domain errors map to stable `aiw_*` codes with HTTP status; unexpected
errors return `aiw_internal` and a reference id, with detail only in the log.
**S** `permission_callback` is mandatory and built from the capability; unknown arguments are rejected;
responses are built field by field. Cookie nonce or application passwords.
**T** Every route: anonymous, wrong role, right role, bad input. **A** No route exists without a
capability.

### 2.10 Internationalization and RTL
`TextNormalizer::normalize(string): string` (Arabic/Persian letters, digits, half-space) and a
`DateDisplay` formatter with a Jalali implementation that needs no PHP extension.
**D** none. **F** Missing translation shows English; invalid date input is rejected, not guessed.
**S** Translated strings are escaped on output.
**T** Normalization table; Jalali round trips including leap years; no untranslated strings.
**A** The same input always normalizes the same way, and normalizing twice changes nothing.

### 2.11 Privacy and retention
Registers the exporter and eraser callbacks described in
[Architecture: Personal data](../architecture.md#personal-data) for the milestone tables and warning
acknowledgements, plus a daily purge. **D** database, jobs. **F** A failed page is reported as not done so WordPress can retry.
**S** Only core's privacy tools call them. **T** Export and erase per table; erase with a pending job
and an open reservation. **A** No user id remains after erasure except where the architecture keeps an
anonymous record. Retention periods are settings; their values are **Proposed** (ADR-021) and must be
approved before any release.

## 3. AI Gateway: first vertical slice

| Part | Knows about | Does not know about |
|---|---|---|
| Gateway (`Gateway/`) | Tasks, policy, budget, ledger, errors | Any provider or the AI Client |
| `ProviderAdapter` | The contract | |
| WordPress AI Client adapter | `wp_ai_client_prompt`, SDK registry | Budgets, policy |
| Fake adapter (`tests/fixtures`) | Scripted responses | Network |
| Future direct adapters | Their API | Unsupported while they need a credential |

### Contracts
```php
interface AiGateway {
    public function run(AiRequest $r): AiResult;          // throws GatewayError
    public function estimate(AiRequest $r): CostEstimate;
    public function isAvailable(string $taskId): bool;    // cached; never a paid check
}
interface TaskRegistry { public function add(TaskDefinition $t): void; public function get(string $id): TaskDefinition; }
interface AdapterRegistry { public function add(ProviderAdapter $a): void; public function get(string $id): ?ProviderAdapter; }
interface ProviderAdapter {
    public function id(): string;
    public function isConfigured(): bool;
    public function incursCost(): bool;                                   // false only for the fake adapter
    public function disclosureId(): ?string;                              // AI Client: 'ai-client'; fake: null
    public function models(): array;                                      // ModelInfo[]
    public function execute(ModelInfo $m, AiRequest $r): ProviderResult;  // throws ProviderError
}
```

Both registries are container services. Core adds the AI Client adapter; a module may add one in
`boot`, which is how the test fixture adds the fake adapter. A filter for third parties comes later.

| Object | Fields |
|---|---|
| `TaskDefinition` | id, module, required capabilities of the model, output kind (text, json), default max output tokens, interactive or background |
| `ModelInfo` | adapter, provider, model, capabilities, price (input and output per million tokens, currency, date) or unknown |
| `AiRequest` | task id, user id (0 = system), instructions, input text, output kind, JSON schema, max output tokens (required), temperature, language, idempotency key, context manifest |
| `ProviderResult` | output, reported model, input, output and thought tokens or unknown, provider request id |
| `ProviderError` | class, HTTP status, **may have been billed**, redacted message |
| `AiResult` | request uuid, output, provider, model, usage, cost, cost source, attempts, warnings, verified = false |

Money is stored as whole **micro-units** of the budget currency, never as floating point.

### Pipeline

| Step | What happens | On failure |
|---|---|---|
| 1 Permission | `aiw_use_ai` for the user id; system requests only from registered maintenance jobs | `aiw_forbidden`, nothing written |
| 2 Task and policy | Task must exist; policy by task, studio, global | `aiw_no_policy` |
| 3 Model | Primary then fallbacks; keep those configured and capable | `aiw_no_model` |
| 3a Warning | If the adapter has a `disclosureId`, the user has acknowledged its current version | `aiw_disclosure_required` with the text; nothing reserved |
| 4 Reserve | If the adapter incurs cost, require a set monthly site budget; estimate worst cost; per-request maximum; atomic reservation, overage lock checked | `aiw_budget_required`, `aiw_overage_lock`, `aiw_budget` or `aiw_rate`; nothing sent |
| 5 Execute | Check the overage lock again, mark `sent`, commit, call adapter | Locked: release, `aiw_overage_lock`. Otherwise step 6 |
| 6 Classify | `ProviderError` class | Table in [AI Control Center](../studios/ai-control-center.md#errors-retries-and-fallback) |
| 7 Settle | Guarded `sent` → `settled` | Left for recovery |
| 8 Record | Usage, latency, manifest; event `aiw_ai_request_completed` or `_failed` | Logged; never changes the result |
| 9 Deliver | Return `AiResult` | |

- **Each attempt** (primary or fallback) has its own reservation and ledger row. The rate count rises
  once per request, with the first attempt.
- **Stored configuration** (options, not autoloaded): `aiw_ai_policy` (global and per task: primary and
  fallback models, parameters, maximum cost), `aiw_ai_prices` (per model: input and output price,
  currency, date), `aiw_ai_budgets` (site monthly, per-user daily, per-user requests per minute).
- **System requests** use user id 0 and count against the site budget only. Erasure also sets the user
  id to 0 and clears the idempotency key.
- **No sleeping in a web request:** the gateway tries the primary and then each fallback once. A
  delayed retry is returned as `retryable` with a delay, and the job handler reschedules.
- **Time:** background tasks set the request timeout explicitly. Interactive tasks stay within the
  host's limit (default 30 s).
- **Results are not stored.** A background caller saves the output to its own record in the same job.
- **Idempotency:** unique `(user_id, idempotency_key, attempt_no)`. A repeated key never calls the
  provider again; it returns `aiw_duplicate` with the first request's uuid and state.
- **Estimate:** one token per input character (deliberately high for Persian and English) plus the
  maximum output tokens, at list price.
- **Unknown usage** (missing or all zero): settle at the reserved amount, source `estimated`.
- **Unknown price:** blocked while a budget applies, unless the administrator allows it.

### Ledger

| `ai_requests` | `ai_counters` |
|---|---|
| id, request_uuid, attempt_no, idempotency_key | scope_type (site, user, rate, lock) |
| user_id, module, task, adapter, provider, model | scope_id (0 for site) |
| state (reserved, sent, settled, released), outcome, error_class, flags | period_key |
| reserved_micros, cost_micros, cost_source | spent_micros, reserved_micros |
| input_tokens, output_tokens, thought_tokens, price_snapshot | request_count, open_overages (lock row) |
| site_period, user_period, context_manifest, latency_ms | updated_at |
| created_at, sent_at, settled_at, expires_at (UTC) | |
| overage_resolved_at, overage_resolved_by, overage_resolution, overage_note | |

Indexes: unique `(request_uuid, attempt_no)`; unique `(user_id, idempotency_key, attempt_no)`;
`(state, expires_at)`; `(user_id, created_at)`; counters unique `(scope_type, scope_id, period_key)`.
Period keys follow the site's time zone.

### Budget currency and missing budget (D3, approved)
- All budgets, prices and costs are US dollars, stored as micro-dollars.
- An adapter whose `incursCost()` is true is refused with `aiw_budget_required` until `aiw_ai_budgets`
  holds a monthly site budget that an administrator explicitly saved. Missing, empty or invalid values
  are "not set", never "unlimited". No default is written on install or upgrade. A saved value of zero
  is a set budget that admits no priced request.
- The check is inside the gateway, so routes, jobs and modules cannot bypass it.
- The fake adapter needs no budget and spends no money. When a budget is set, tests run it through
  the same reservation path.

### Budget overages and the overage lock
A budget limits admission; it is not a guaranteed ceiling on the provider's invoice.
- Actual cost can exceed the reservation (estimate too low, price changed, late reply). Settlement always
  adds the **full** actual or estimated cost, with no limit condition. It is never capped or dropped.
- Any excess over `reserved_micros`, however small, flags the attempt `over_reservation`. A late reply on
  a recovered attempt is treated the same way. The same transaction raises `open_overages` on the lock row
  (`scope_type` lock, scope 0, empty period), and `aiw_budget_locked` is raised.
- While `open_overages` is above zero, **every** request to an adapter that incurs cost is refused with
  `aiw_overage_lock`: all users, providers, fallbacks, retries and background jobs. It is checked when
  reserving and again when marking `sent`. Fixed lock order: lock row, site row, user row.
- Remaining budget, a raised limit, a new month, recovery and reconciliation of counters never clear it.
- It clears only when **each** flagged attempt is resolved by a user with `aiw_manage_ai`:
  `POST /ai/overages/{id}/resolve` with `resolution` = `reconciled` (checked against the provider's
  record) or `override` (accepted without that check) and a required note. The change and its audit
  record are written together; if the audit write fails, the lock stays. Resolving does not alter
  recorded cost. The last resolution raises `aiw_budget_unlocked`.
- Nothing resolves an overage automatically. Flagged, unresolved rows are never purged. Erasure removes
  the resolver's user id.
- Requests already sent are not cancelled; they settle normally and may add further flagged attempts.
- `GET /status` shows the lock, its open attempts and, separately, any budget limit passed
  (`aiw_budget_exceeded`).
- Limit: if the database cannot commit a settlement even after retries, the lock cannot be written
  either. The attempt stays `sent` and recovery charges at least the reserved amount and flags it for
  review.

The transaction is specified in
[Budget reservation](../studios/ai-control-center.md#budget-reservation). Two implementation rules:
- **Silent reconnect.** WordPress retries a query after reconnecting, which would run it outside the
  transaction (`class-wpdb.php`). Read `CONNECTION_ID()` after `START TRANSACTION` and compare before
  `COMMIT`; if it changed, treat the reservation as failed.
- **Reconciliation.** Recovery recomputes each open period's `reserved_micros` from the ledger rows in
  `reserved` or `sent`, under a row lock, so a stray counter update cannot persist.

### WordPress AI Client adapter
1. `isConfigured`: at least one registered provider reports configured; cached, never on page render.
2. `models`: from each configured provider's model directory, joined with our price entries.
3. `execute`: get the exact model from the registry; `wp_ai_client_prompt()` with instructions, text,
   `using_model`, max tokens, temperature, request timeout, JSON schema if asked; call the
   capability-specific `*_result` method.

**Event privacy.** Core's `wp_ai_client_before_generate_result` and `_after_generate_result` actions carry
messages, and the second also the result, to any active plugin. We do not subscribe to them, store their
content or remove other plugins' listeners, and we cannot stop others reading them. This plugin cannot
guarantee confidentiality against other plugins with equivalent WordPress privileges, and no text, label
or document of ours calls AI Client prompts or results private from other site code.

### Warning before submission
- One translatable, versioned text (the wording in
  [AI Control Center](../studios/ai-control-center.md#logging-and-secrets)), in English and Persian.
- `GET /ai/disclosure` returns the text, version and whether the caller has acknowledged it.
  `POST /ai/disclosure/acknowledge` records the caller's own acknowledgement in user meta and the audit
  log. An acknowledgement cannot be made for another user.
- The gateway enforces it (step 3a) for every user request to the AI Client, including background jobs,
  which use the dispatching user's acknowledgement. System requests (user 0) carry no user-submitted
  content; a task that carries any must run as a user.
- The text is also in the setup documentation, the suggested privacy policy text and `GET /status`.
- Screens added later show it next to every input that goes to the AI Client, in addition to the gate.

**Verification:** no acknowledgement means no call to the AI Client and no reservation; after it, the call
proceeds; a new text version blocks again; one user's acknowledgement does not serve another; the fake
adapter needs none; the text returns in both languages; a string review finds no claim of privacy from
other site code; no event content is stored.

4. Map `WP_Error` using the [verified codes](PROD-003-technical-verification.md#error-information);
   also catch `Throwable`.

| Signal | Class | May be billed |
|---|---|---|
| 401, 403 | sign-in or setup | No |
| 429 | rate limited | **Yes**, unless documented evidence for that provider shows otherwise |
| other 4xx, `invalid_argument`, `token_limit` | invalid request | No |
| no model meets requirements (detected before the call) | capability not supported | No |
| `prevented` | sign-in or setup | No |
| 5xx | provider down | Yes |
| network: could not resolve or connect | network | No |
| network: anything else | timeout | Yes |
| anything else | unknown | Yes |

"No" releases the reservation at zero cost; "Yes" settles the reserved amount and flags it. The list of
providers with evidence that a 429 is not billed starts **empty**; adding one needs the source recorded in
the verification document. A retry after a 429 takes its own reservation, so repeated rate limits use up budget.

### Fake adapter
Script per test: success with given usage, no usage, each error class, delay, invalid JSON, and a
**crash point** (stop after reserve, after `sent`, after the provider returns). A second fixture is a
fake *AI Client provider* registered with the SDK, so the real adapter is tested without cost.

## 4. First milestone: core and one AI request

**Included:** sections 1 to 3; policy (global and task), site and user budgets, rate limit; price
entries; the fixture module and fake adapter; the AI Client adapter for text and JSON; privacy
callbacks; these routes.

| Route (`aiw/v1`) | Capability |
|---|---|
| `GET /status` (modules, schema, queue, providers) | `aiw_manage` |
| `GET /ai/models`, `GET`/`PUT /ai/policy`, `PUT /ai/budgets`, `PUT /ai/prices` | `aiw_manage_ai` |
| `POST /ai/test-requests` | `aiw_manage_ai` and `aiw_use_ai` |
| `GET /ai/requests` | `aiw_view_usage` |
| `POST /ai/overages/{id}/resolve` | `aiw_manage_ai` |
| `GET /ai/disclosure`, `POST /ai/disclosure/acknowledge` | `aiw_use_ai` |
| `GET /jobs/{uuid}` | owner of the job or `aiw_manage` |

**Real providers need a budget:** `POST /ai/test-requests` to a real provider fails until
`PUT /ai/budgets` has set the monthly site budget.

**Excluded:** every studio and its screens, admin UI, Skills (only the empty `SkillResolver`),
streaming, embeddings, image, audio and video, direct and OpenAI-compatible adapters, automatic model
selection, provider cool-down, troubleshooting capture, `aiw_register_provider_adapters` for
third parties, and any publishing or product write.

**Proves:** safe install and activation; kernel boot; fixture module registration; permissions; fake
provider at no cost; a request through the gateway; idempotent reservation and settlement; usage
records; safe errors; and a manual request through a real provider when one is configured.

## 5. Testing and quality

| Layer | Approach |
|---|---|
| Unit | PHPUnit without WordPress: ordering, policy, cost, classification, normalization, Jalali |
| Integration | WordPress test suite with a real database; version of PHPUnit that suite supports |
| Database | Our tables need real, non-temporary tables: these tests opt out of the suite's per-test transaction and temporary-table rewriting, and clean up themselves |
| Concurrency | 20 or more separate PHP processes reserving against one budget; same idempotency key; settle twice |
| Interruption | Crash points, then recovery; dropped connection mid-reservation; lock wait timeout |
| Permissions | Role matrix for every route and job; capability removed between dispatch and run |
| Secrets | Canary keys in environment, constants, options, provider errors and URLs; scan database, logs and responses |
| REST | Schema, errors, pagination, nonce and application password |
| Persian and RTL | Catalogue completeness, mirrored layout check on any screen, Persian round trips |
| Static checks | PHPStan with WordPress stubs; WordPress Coding Standards |

**Matrix:** PHP 8.2, 8.3, 8.4, 8.5; WordPress 7.0 and latest; MySQL 8.4 and MariaDB 10.11 and 11.4;
with and without WooCommerce (including its Action Scheduler copy). Containers in CI are fine; the
plugin itself needs none.

**Shared hosting:** tested with 30-second limit and 128 MB memory, WP-Cron only, no persistent object
cache, and no `GET_LOCK` or CLI dependency.

**Merge gate:** all tests and static checks pass; no secret finding; migration rerun is clean.
