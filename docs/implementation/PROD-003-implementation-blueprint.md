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
`init` or Action Scheduler. On the activation request the bundled copy loads after `plugins_loaded`
and, if no other copy is present, initialises at once; we still call nothing then. Recurring jobs are
scheduled on the first normal request afterwards.

### Action Scheduler initialization
- Ready means `action_scheduler_init` has fired (`ActionScheduler::is_initialized()` confirms it). No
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
an owner removes them. Each role and capability
pair is recorded as pending, added to the role, then marked granted once the saved role holds it; a later
check on normal requests only finishes pending pairs and grants unrecorded ones (updates, other sites of a
network, new modules, roles added later). Object checks accept only `edit_post`, `publish_post` and
`edit_product` on an existing object (`publish_post` also needs `edit_post`); a plugin capability is never combined with an object id. The two options cannot be written atomically: if a
run stops after saving the role and the capability is removed before the plugin loads again, it is granted
once more. Multisite: super admins pass every known capability, and uninstall cleans only the current site. **T** Role matrix for every capability; user 0; deleted user. **A** Each route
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
the default and is logged. Schema shape and storage: [ADR-023](../ADRs/ADR-023-settings-contract.md). **S** No secrets; a schema field may not be secret-typed. Writes need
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
interface JobHandler { public function handle(JobContext $job): JobOutcome; } // done | continue(cursor) | retry(delay) | defer(delay) | fail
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
`succeeded`, `continue`, `retry` and `defer` to `queued`, `fail` to `failed`. Approval states for Studio changes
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
**D** logger. **Rules:** lock and version commit as in [ADR-024](../ADRs/ADR-024-database-migrations.md); `dbDelta`, then `verify` checks columns,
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
| Future direct adapters ([ADR-016](../ADRs/ADR-016-hybrid-providers.md), Approved) | Their API | Outside this milestone; unsupported while they need a credential |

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
| 4 Reserve | If the adapter incurs cost, refuse early when the execution lock is held; require a set monthly site budget; estimate worst cost; per-request maximum; atomic reservation, spending lock checked | `aiw_busy`, `aiw_budget_required`, `aiw_spending_lock`, `aiw_budget` or `aiw_rate`; nothing sent |
| 5 Execute | Costed: acquire the [execution lock](#one-real-request-at-a-time), mark `sent` with its deadline, commit, verify, call adapter | Not acquired or not verified: release the reservation, `aiw_busy` or `aiw_spending_lock`; nothing sent. Otherwise step 6 |
| 6 Classify | `ProviderError` class | Table in [AI Control Center](../studios/ai-control-center.md#errors-retries-and-fallback) |
| 7 Settle | Guarded `sent` → `settled` | Retry, then fail closed ([spending lock](#overages-unresolved-attempts-and-the-spending-lock)) |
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
  provider again; it returns `aiw_duplicate` with the first request's uuid and state. An attempt that was
  `released` never reached the provider, so its key is free again (a job deferred on `aiw_busy` can run).
- **Estimate:** one token per input character (deliberately high for Persian and English) plus the
  maximum output tokens, at list price.
- **Unknown usage** (missing or all zero): settle at the reserved amount, source `estimated`.
- **Failed reply with token counts** (refused or unreadable): charge the reservation, or their cost if that
  is higher, which counts as an overage.
- **Unknown price:** blocked while a budget applies, unless the administrator allows it.

### Ledger

| `ai_requests` | `ai_counters` |
|---|---|
| id, request_uuid, attempt_no, idempotency_key | scope_type (site, user, rate, lock) |
| user_id, module, task, adapter, provider, model | scope_id (0 for site) |
| state (reserved, sent, unresolved, settled, released), outcome, error_class, flags | period_key |
| reserved_micros, cost_micros, cost_source | spent_micros, reserved_micros |
| input_tokens, output_tokens, thought_tokens, price_snapshot | request_count, holder_attempt_id, holder_token, held_since (lock row) |
| site_period, user_period, context_manifest, latency_ms | updated_at |
| created_at, sent_at, settled_at, expires_at (UTC) | |
| costed, blocking, block_reason, resolved_at, resolved_by, resolution, resolution_note | |

Indexes: unique `(request_uuid, attempt_no)`; unique `(user_id, idempotency_key, attempt_no)`;
`(state, expires_at)`; `(blocking)`; `(user_id, created_at)`; counters unique `(scope_type, scope_id, period_key)`.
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

### One real request at a time
**Product Owner decision (D10).** For V1, at most **one** cost-incurring request is in flight on the whole
site. It applies to every user, module, provider, fallback, retry and job. The fake adapter never takes
the lock.

**Mechanism.** One row in `ai_counters` (`scope_type` lock, scope 0, empty period) is the execution lock.
It is data in InnoDB, so it survives a killed process or a lost connection. No `GET_LOCK` (released when
a connection dies), no file, transient or object cache. It needs only a conditional `UPDATE` and row
locks, available on every supported MySQL and MariaDB.

- **Created** by the migration only. A missing or unreadable row refuses all costed requests. A repair
  recreates it only while no costed attempt is `sent`.
- **Acquire**, in the transaction that marks the attempt `sent`: lock the row, confirm nothing is
  blocking, then `SET holder_attempt_id, holder_token, held_since WHERE holder_attempt_id = 0` (exactly one
  row must change), and set the attempt `sent` with its deadline (request timeout plus 60 s).
- **Verify** after `COMMIT`: read the row again. Call the provider only if the token is ours, the
  connection did not change and the send-by time (10 s after acquisition) has not passed. Otherwise do
  not call; an owner that knows it never sent releases the attempt at zero cost.
- **Ownership:** the attempt id plus a random token held only by the sending process.
- **Release** only in the same transaction that either settles the attempt or moves it to `unresolved`
  (or blocks it). There is no expiry, no timeout release and no "steal".
- **Busy:** the request is refused with `aiw_busy` (HTTP 503 with `Retry-After`), its reservation is
  released and nothing is sent. No process sleeps or waits holding a request open.
- **Potentially paid checks:** a provider availability check that may cost money runs only while holding
  the lock. A provider is assumed to have one until shown otherwise (AIW-701, AIW-803).

**Stale lock and crash recovery.** A lock is stale when its attempt is past the deadline and still `sent`.
Recovery (scheduled, and before every costed admission) then, **in one transaction**, moves the attempt to
`unresolved`, charges the reserved amount provisionally, sets `blocking = 1` and clears the holder. The
site stays closed because of the blocking row, until an administrator resolves it. If that transaction
fails, the lock is still held. A holder pointing to a missing or already finished attempt also refuses;
it is turned into a blocking item and resolved the same way, with a note.

**Throughput trade-off.** Real requests run one after another, so the site's ceiling is about
3600 ÷ average seconds per request, per hour. At 20 s that is under 180 an hour, and 500 bulk items take
close to three hours or more. Order is not guaranteed, interactive users can be told to try again, one
slow call delays everyone, and one stranded call stops all real AI work until an administrator acts.
Long media generation would block text work; this must be revisited before the Media and bulk features.

**Queueing.** A job that gets `aiw_busy` returns `defer`: back to `queued` with a random delay of 5 to 60
seconds, without using up an attempt. A job still waiting after 24 hours (configurable) fails with that
reason. A job refused by the spending lock fails, since it needs an administrator. WP-Cron granularity can
lower job throughput further.

### Overages, unresolved attempts and the spending lock
A budget limits admission. **Actual provider charges can exceed our estimates and reservations**, and the
invoice is the provider's.

| `block_reason` | When | Money |
|---|---|---|
| `over_reservation` | Actual or estimated cost exceeds `reserved_micros` by any amount, including on a late reply | Full cost added to `spent`, never capped or dropped |
| `unrecorded_outcome` | A costed `sent` attempt was never settled: settlement failed, the process died, or its deadline passed | State `unresolved`; reserved amount charged **provisionally** (`cost_source` = `provisional`), which is not evidence of the real cost |

**Recorded "may have been billed" outcomes** (429 by default, timeouts, unclear network failures, server
errors) settle at the reserved amount, are never treated as free, and release the execution lock. They do
**not** block by themselves. A retry or fallback makes its own reservation and takes the lock again. The
provider may still be working on a request we have stopped waiting for.

**Admission.** Recovery runs first. A costed request is then refused with `aiw_spending_lock` if any row
has `blocking = 1` or a check fails, and with `aiw_busy` if the execution lock is held. Both are checked
when reserving and again when acquiring. Lock order: lock row, site row, user row.

**When settlement fails:** retry the transaction; then try one small statement setting `blocking = 1`. If
both fail, nothing else needs to be written: the execution lock was committed before the call and stays
held, so no other real request can start. Return the output to the caller with a warning.

**Late reply** on an `unresolved` attempt: records the reported cost and corrects `spent` once; the row
stays blocking. A late reply after resolution that raises the cost above the reservation blocks again.

**Resolution**, one attempt at a time, by a user with `aiw_manage_ai`:
`POST /ai/reconciliations/{id}/resolve` with a required note and either
- `resolution` = `reconciled` and `final_cost_micros` from the provider's record (required for
  `unrecorded_outcome`, optional for `over_reservation`); `spent` is adjusted by the difference once; or
- `resolution` = `override`: accept the recorded or provisional amount without provider proof.

An `unrecorded_outcome` cannot be resolved until five minutes after its deadline, so a slow process is not
still calling. The state becomes `settled`, `blocking = 0`, and the audit record (old and new cost, reason,
resolution, note, actor) is written in the same transaction; if it fails, the block stays. Real requests
resume only when **no** row is blocking and the execution lock is free. Remaining budget, raised limits,
new months, counter reconciliation and recovery never clear a block. Blocking rows are never purged;
erasure removes the resolver's user id. Events: `aiw_budget_locked`, `aiw_budget_unlocked`; a passed limit
raises `aiw_budget_exceeded`. `GET /status` shows the lock holder, its age and all blocking attempts.

**No marker file.** An earlier draft wrote a file in `uploads` when the database write failed. The held
lock makes it unnecessary, so it was removed: nothing is stored in the web root, and file permissions,
symlinks, `.htaccess` and shared storage do not affect this guarantee.

**What the guarantee covers.** It covers requests this plugin sends, on one primary database. It does not
cover other plugins using the same keys, or retries inside a provider plugin (to be checked, AIW-701). It
relies on the database keeping committed data: a database crash with relaxed durability settings
(`innodb_flush_log_at_trx_commit` not 1) or a restore from backup can lose the record of a call. The status
route warns about the setting; after a restore an administrator should check the provider's usage.

The transaction is specified in
[Budget reservation](../studios/ai-control-center.md#budget-reservation). Two implementation rules:
- **Silent reconnect.** WordPress retries a query after reconnecting, which would run it outside the
  transaction (`class-wpdb.php`). Read `CONNECTION_ID()` after `START TRANSACTION` and compare before
  `COMMIT`; if it changed, treat the reservation as failed.
- **Reconciliation.** Recovery recomputes each open period's `reserved_micros` from the ledger rows in
  `reserved` or `sent` (moving an attempt to `unresolved` takes its amount out of `reserved`), under a row lock, so a stray counter update cannot persist.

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
**crash point** (stop after reserve, after `sent`, after the provider returns). Test-only database fault
injection can fail the lock acquisition, settlement commit, block write and recovery independently. A costed
variant of the script runs through the fake AI Client provider, so lock tests spend nothing. A second fixture is a
fake *AI Client provider* registered with the SDK, so the real adapter is tested without cost.

## 4. First milestone: core and one AI request

**Included:** sections 1 to 3; policy (global and task), site and user budgets, rate limit; price
entries; the fixture module and fake adapter; the AI Client adapter for text and JSON; privacy
callbacks; these routes.

| Route (`aiw/v1`) | Capability |
|---|---|
| `GET /status` (modules, schema, queue, providers) | `aiw_manage` |
| `GET /ai/models`, `GET`/`PUT /ai/policy`, `GET`/`PUT /ai/budgets`, `PUT /ai/prices` | `aiw_manage_ai` |
| `POST /ai/test-requests` | `aiw_manage_ai` and `aiw_use_ai` |
| `GET /ai/requests` | `aiw_view_usage` |
| `POST /ai/reconciliations/{id}/resolve` | `aiw_manage_ai` |
| `GET /ai/disclosure`, `POST /ai/disclosure/acknowledge` | `aiw_use_ai` |
| `GET /jobs/{uuid}` | owner of the job or `aiw_manage` |

**Real providers need a budget:** `POST /ai/test-requests` to a real provider fails until
`PUT /ai/budgets` has set the monthly site budget.

The `PUT` routes replace the whole setting and audit the change. A test request runs the platform task
`core.test` (studio `core`), so the ordinary policy, warning and budget rules apply to it.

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
| Spending lock | See [failure-injection tests](#failure-injection-tests-for-the-execution-and-spending-locks) |
| Persian and RTL | Catalogue completeness, mirrored layout check on any screen, Persian round trips |
| Static checks | PHPStan with WordPress stubs; WordPress Coding Standards |

### Failure-injection tests for the execution and spending locks
| # | Scenario | Must be true |
|---|---|---|
| F1 | 20 processes send costed requests at once | Never more than one `sent`; the others get `aiw_busy` with nothing sent or left reserved |
| F2 | Release or settle with another attempt's id or token | Lock and attempt unchanged |
| F3 | Lock row missing, unreadable, or verification read fails | No provider call |
| F4 | Process killed after acquisition, before and after the call | Lock stays; no second call before, at or after the deadline |
| F5 | F4, then recovery | Attempt `unresolved`, provisional charge once, lock freed only together with the block; still refused |
| F6 | Database unavailable during settlement, then restored | Lock still held or block set; no call admitted until resolution |
| F7 | Settlement and block write fail, database otherwise up | Lock stays held; every costed request refused |
| F8 | Recovery transaction fails part way, runs twice or concurrently | Lock held or block set, never neither; charged once |
| F9 | Uploads directory missing or read-only | No effect on either lock; no file written |
| F10 | Other user, fallback, retry, job, raised budget or new month while locked | All refused or deferred; nothing sent |
| F11 | Recorded 429, timeout and 5xx | Settled as may be billed, lock released, no block; next attempt reserves and acquires again |
| F12 | Fake requests while the lock is held or blocked | Work in parallel, never touch the lock, spend nothing |
| F13 | Two blocking attempts, resolve one | Still refused; resolving the last reopens |
| F14 | Resolution without note or capability, too early, or with a failing audit write | Rejected; still blocked |
| F15 | Late reply before and after resolution | Cost corrected once; block kept or restored |
| F16 | Busy job deferred repeatedly | Attempts not consumed; fails after the maximum wait |
| F17 | Paid availability check while a request is in flight | Not run |
| F18 | Connection replaced during acquisition | No provider call; lock free or held, never a call without it |

**Matrix:** PHP 8.2, 8.3, 8.4, 8.5; WordPress 7.0 and latest; MySQL 8.4 and MariaDB 10.11 and 11.4;
with and without WooCommerce (including its Action Scheduler copy). Containers in CI are fine; the
plugin itself needs none.

**Shared hosting:** tested with 30-second limit and 128 MB memory, WP-Cron only, no persistent object
cache, and no `GET_LOCK` or CLI dependency.

**Merge gate:** all tests and static checks pass; no secret finding; migration rerun is clean.
