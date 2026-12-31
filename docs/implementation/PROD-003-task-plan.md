# PROD-003: task plan for the first milestone

Design and rules: [blueprint](PROD-003-implementation-blueprint.md). Risks and decisions:
[risk register](PROD-003-risk-register.md). Implementation of this milestone was authorized on 22 December 2026 (decision D1).

**30 tasks.** Effort is relative: S 12, M 15, L 3. Risk: Critical 3, High 10, Medium 12, Low 5.
A task's owner is the one party accountable for it. No extra agents are planned.

## Dependency overview

Longest chain (13 tasks): AIW-101 → AIW-102 → AIW-201 → AIW-203 → AIW-401 → AIW-402 → AIW-501 → AIW-502 → AIW-503 → AIW-801 → AIW-802 → AIW-803 → AIW-904.

- After AIW-102, module, database and AI Client proof work can proceed in parallel.
- AIW-701 is deliberately early: a refuted assumption changes the adapter before it is built.
- Two changes from the suggested stage order: tooling comes first, and redaction comes before the database because migrations must log safely.

## Stage 1. Plugin skeleton and bootstrap

### AIW-101 Plugin skeleton and requirement guard
Owner: Claude Code · Depends on: none · Risk: Medium · Effort: S · Status: Done (PR #3, merged)

- **Work:** Layout, header, guard, autoloader, licence, uninstall entry.
- **Accept:** Activates on WordPress 7.0 with PHP 8.2; refuses older versions with a message and no fatal error.
- **Test:** Activation tests on supported and unsupported versions.
- **Evidence:** activation smoke tests on WordPress 7.0 and latest (supported) and on PHP 7.4, PHP 8.1 and WordPress 6.9 (unsupported).

### AIW-102 Test harness, static checks and CI
Owner: Claude Code · Depends on: AIW-101 · Risk: Medium · Effort: M · Status: Done (PR #3, merged)

- **Work:** PHPUnit unit and integration suites, non-temporary table support, coding standards, PHPStan, matrix.
- **Accept:** Pipeline runs green on the full matrix with an empty plugin.
- **Test:** A deliberately failing check fails the pipeline.
- **Evidence:** all 24 integration combinations passed at commit 595c06c; `tools/verify-gates.sh` shows each gate failing on bad input.

### AIW-103 Bundle Action Scheduler
Owner: Claude Code · Depends on: AIW-101 · Risk: Medium · Effort: S · Status: Done (PR #5, merged)

- **Work:** Vendor a tagged release, require it from the main file, include licences, record version, readiness check on action_scheduler_init.
- **Accept:** Initialises alone and beside WooCommerce's copy; no as_ call happens before it is ready, including on activation.
- **Test:** Integration tests with and without WooCommerce, early dispatch and activation.
- **Evidence:** Action Scheduler 4.2.0 in `plugin/libraries/`, checksum held by `BundledLibraryTest`;
  `ActionSchedulerTest` (early work waits, newest copy runs); activation smoke alone and in the two
  WooCommerce CI jobs (10.8.0 and 11.4.0).

## Stage 2. Module lifecycle and contracts

### AIW-201 Core contracts and container
Owner: Claude Code · Depends on: AIW-102 · Risk: Low · Effort: S · Status: Done (PR #4, merged)

- **Work:** Interfaces, data objects and the small container.
- **Accept:** Core ids cannot be replaced; one instance per id.
- **Test:** Unit tests; static rule for dependency direction.
- **Evidence:** `ServiceContainerTest`, `ContractsTest` and `DependencyRuleTest`; `KernelContainerTest` in the
  integration suite; `composer deps` in CI, proven to fail by `tools/verify-gates.sh`.
- **Left to later tasks:** `Logger` and `Redactor` (AIW-203). Only the Skill resolver has an implementation.
- **R23 (closed):** the blueprint did not define the shapes of `Settings\Schema`, `Settings\SettingField` and
  `Database\SchemaBuilder`. [ADR-023](../ADRs/ADR-023-settings-contract.md) settles the settings contracts;
  [ADR-024](../ADRs/ADR-024-database-migrations.md) settles `SchemaBuilder` and the migration design.

### AIW-202 Module registry and fixture module
Owner: Claude Code · Depends on: AIW-201 · Risk: Medium · Effort: M · Status: Done (PR #6, merged)

- **Work:** Ordering, two-pass start, isolation, enable and disable, test fixture module.
- **Accept:** Fixture registers and boots; a throwing or cyclic module is disabled with a reason.
- **Test:** Unit and integration tests.
- **Evidence:** `ModuleRunnerTest` and `ModuleRegistryTest` with `tests/fixtures/FixtureModule.php`.
- **Choices to check:** a second module using a taken id is refused and the first keeps running. A failed
  module reports `failed`, one that cannot run `unavailable`; reasons hold the error class and place, never
  its message. Switches live in `aiw_disabled_modules`; no screen or route changes them yet.

### AIW-203 Redactor and logger contract
Owner: Claude Code · Depends on: AIW-201 · Risk: High · Effort: S · Status: Done (PR #7, merged)

- **Work:** Redaction rules and a logger that works before tables exist.
- **Accept:** No canary secret survives redaction.
- **Test:** Canary unit tests, nested data and URLs.
- **Evidence:** `SecretRedactorTest`, `ErrorLogLoggerTest` and `LoggingTest`; `Logger` and `Redactor` added to
  the contracts with the blueprint's signatures.
- **Limit:** a secret with no telling name that looks like an ordinary word cannot be recognised. Callers
  still must not pass secrets to logs; AIW-902 reviews this.

## Stage 3. Permissions and settings

### AIW-301 Capabilities and permission service
Owner: Claude Code · Depends on: AIW-202 · Risk: High · Effort: S · Status: Done (PR #8, merged)

- **Work:** Grants, checks by explicit user id, object checks.
- **Accept:** Role matrix matches the architecture; removed grants are not re-added.
- **Test:** Role and object permission tests.

### AIW-302 Settings service
Owner: Claude Code · Depends on: AIW-301 · Risk: Low · Effort: M · Status: Done (PR #9, merged)

- **Work:** Schema-checked per-module options.
- **Accept:** Invalid values never stored; secret fields impossible.
- **Test:** Sanitizer and default tests.
- **Review point (R23), done:** `Settings\Schema`, `Settings\SettingField` and `SettingType` are settled by
  [ADR-023](../ADRs/ADR-023-settings-contract.md), approved by the Product Owner.

## Stage 4. Database and migrations

### AIW-401 Migration manager
Owner: Claude Code · Depends on: AIW-201, AIW-203, AIW-102 · Risk: High · Effort: M · Status: Done (PR #11, merged)

- **Work:** Versions, lock, verify, failure handling, downgrade guard.
- **Accept:** Rerun is a no-op; a failed step disables only its component.
- **Test:** Fresh, upgrade, rerun, interrupted and locked cases.
- **Review point (R23), done:** the provisional `Database\SchemaBuilder` is replaced as approved in
  [ADR-024](../ADRs/ADR-024-database-migrations.md), which also sets the lock and version design.
- **Evidence:** `MigrationRunnerTest`, `SchemaStateCasTest`, `SchemaBuilderTest` and `MigrationProcessTest` in the
  integration suite; `CreateStatementTest` in the unit suite.
- **Left to later tasks:** no platform table exists yet (AIW-402, AIW-403). Nothing refuses AI requests on a
  schema state until the gateway reads `SchemaStatus`, and there is no status route yet.

### AIW-402 Core tables
Owner: Claude Code · Depends on: AIW-401 · Risk: Medium · Effort: S · Status: Done (PR #12, merged)

- **Work:** jobs, audit_log, diagnostic_log.
- **Accept:** Columns, indexes and InnoDB verified.
- **Test:** Migration tests on MySQL and MariaDB.
- **Schema:** `core` version 1 in `Core/Database/CoreTables.php`. Column types, lengths, nullability and
  defaults approved by the Product Owner on 26 December 2026. No foreign keys, `CHECK` or `ENUM`.
- **For later tasks:** `before` (audit_log) and `cursor` (jobs) are reserved words; quote them or use `%i`.
  Times are UTC and written by PHP. JSON columns are `longtext`, so the writer validates them.
  WordPress turns strict SQL mode off, so an omitted `NOT NULL` column gets an empty or zero value
  instead of an error: writers set every required column themselves.
- **Uninstall:** the three tables are dropped only when "delete data on uninstall" is on.
- **Evidence:** `CoreTablesTest` and `MigrationProcessTest` in the integration suite; the activation smoke test;
  the full CI matrix on PR #12.
- **Known limit:** neither `dbDelta` nor `SchemaBuilder` compares nullability, so a hand-altered column that
  differs only in that passes verification.

### AIW-403 Ledger tables
Owner: Claude Code · Depends on: AIW-401 · Risk: High · Effort: S · Status: Done (PR #14, merged)

- **Work:** ai_requests and ai_counters, including the unresolved state, blocking fields and the execution lock row.
- **Accept:** Unique indexes and InnoDB verified.
- **Test:** Migration and constraint tests.
- **Evidence:** merge commit `9cb78d93de15b7f7aff8b0d5356ad13335577b8a`; `LedgerTablesTest` and all 18 CI
  checks passed.
- **Binding on later tasks:** AIW-603 marks an attempt `sent` only in the transaction that takes the lock row,
  and validates text lengths itself (WordPress turns off strict mode, so the database would truncate).
  AIW-604 recovery must run while the `gateway` component is not ready, and with the lock row missing:
  that is how a `sent` attempt that blocks the lock repair gets resolved. It must also make the `gateway`
  step due again, or the repair waits for the runner's next retry (up to a day).

## Stage 5. Jobs, audit, logging and platform services

### AIW-501 Diagnostic and audit storage
Owner: Claude Code · Depends on: AIW-402, AIW-203, AIW-301 · Risk: Medium · Effort: S · Status: Done (PR #16, merged)

- **Work:** Persist logs and audit records. Bind `AuditLog` as a core service so settings changes are audited.
- **Accept:** Failed audit write stops the change; logging never throws.
- **Test:** Failure injection and canary tests.

### AIW-502 Job queue with two drivers
Owner: Antigravity, reviewed by Claude Code · Depends on: AIW-402, AIW-103, AIW-501, AIW-301 · Risk: High · Effort: L · Status: Done (PR #26, merged)

- **Work:** Claim, retry, defer, lease, cancel, identity rules, sweep, deferred scheduling until Action Scheduler is ready.
- **Accept:** Only the five approved statuses (D2); each job reaches one final status; duplicate trigger has no effect.
- **Test:** Race, retry, defer and maximum wait (F16), lease, both drivers, early dispatch, failed scheduling call, removed user.

### AIW-503 REST foundation
Owner: Claude Code · Depends on: AIW-301, AIW-501, AIW-502 · Risk: Medium · Effort: M · Status: Done (PR #31, merged)

- **Work:** Route definitions, errors, status and job routes.
- **Accept:** No route without a capability; stable error codes.
- **Test:** Route permission matrix.

### AIW-504 Internationalization and RTL base
Owner: Claude Code · Depends on: AIW-101 · Risk: Low · Effort: M · Status: Done (PR #32, merged)

- **Work:** Text domain, fa_IR files including the AI Client warning, normalizer, Jalali formatter.
- **Accept:** Persian strings load; normalization is repeatable.
- **Test:** Unit tests and catalogue check.

### AIW-505 Privacy callbacks and purge jobs
Owner: Claude Code · Depends on: AIW-403, AIW-502 · Risk: High · Effort: M · Status: Done (PR #33, merged)

- **Work:** Export, erase, user deletion and purge for milestone tables and warning acknowledgements.
- **Accept:** No user id left except anonymous records; unresolved overages are never purged; retention values configurable.
- **Test:** Export and erase per table, pending job and open reservation.

## Stage 6. AI Gateway and fake adapter

### AIW-601 Task registry and fake adapter
Owner: Claude Code · Depends on: AIW-202 · Risk: Low · Effort: M · Status: Done (PR #21, merged)

- **Work:** Task definitions, scripted fake adapter with crash points.
- **Accept:** Every error class and crash point can be produced.
- **Test:** Fixture self-tests.

### AIW-602 Policy, model and price resolution
Owner: Claude Code · Depends on: AIW-601, AIW-302 · Risk: Medium · Effort: M · Status: Done (PR #23, merged)

- **Work:** Task, studio, global precedence; configured and capable filter; US dollar price entries.
- **Accept:** Each precedence case selects the expected model.
- **Test:** Unit table tests.

### AIW-603 Budget reservation and settlement
Owner: Antigravity, reviewed by Claude Code · Depends on: AIW-403, AIW-201 · Risk: Critical · Effort: L · Status: Done (PR #24, merged)

- **Work:** Transaction, fixed lock order, guarded states, rate limit, idempotency, connection check, required budget for costed adapters, overage settlement, site-wide execution lock, spending lock and audited resolution.
- **Accept:** Never admits above budget; costed requests are refused with no budget set; actual cost above reservation is recorded in full once and locks all costed requests despite remaining budget, until each blocking attempt is resolved with a note and audit record; never more than one costed attempt is sent (F1 to F3, F10, F12 to F14, F18).
- **Test:** Parallel processes, rollback, duplicate, missing-budget, overage, lock-before-send, month rollover, raised limit and failed-audit tests.

### AIW-604 Recovery and reconciliation
Owner: Claude Code · Depends on: AIW-603, AIW-502 · Risk: Critical · Effort: M · Status: Done (PR #29, merged)

- **Work:** Failed settlement handling, stale lock recovery, unresolved state, recovery before admission, late replies, counter reconciliation.
- **Accept:** Every crash point ends in a correct ledger; a killed process or failed write never lets another costed request start; recovery frees the lock only together with a block; provisional charge applied once (F4 to F9, F15).
- **Test:** Failure injection F4 to F9 and F15, crash points, dropped connection.

### AIW-605 Gateway pipeline and error handling
Owner: Claude Code · Depends on: AIW-602, AIW-603, AIW-301, AIW-501 · Risk: High · Effort: L · Status: Done (PR #27, merged)

- **Work:** The nine steps and warning gate, attempts, fallback, events, usage records.
- **Accept:** Fallback, refusal, unknown usage and overage cases pass with the fake adapter; a 429 settles as possibly billed; fake works without a budget; unacknowledged users are refused before any reservation; a lock stops fallback; busy releases the reservation; recorded may-be-billed errors do not block (F11); paid checks only under the lock (F17).
- **Test:** Integration tests per error class.

## Stage 7. WordPress AI Client adapter proof

### AIW-701 Prove AI Client behaviour
Owner: Claude Code · Depends on: AIW-102, AIW-103 · Risk: High · Effort: M · Status: Done (PR #17, merged)

- **Work:** Fake AI Client provider; prove exact model, usage, errors, timeout, background call, events, one HTTP call per generation and no hidden paid check.
- **Accept:** Each experiment recorded as confirmed or refuted in the verification document.
- **Test:** Automated tests on 7.0 and latest.

### AIW-702 WordPress AI Client adapter
Owner: Claude Code · Depends on: AIW-605, AIW-701 · Risk: High · Effort: M · Status: Done (PR #19, merged; not yet wired, see AIW-605)

- **Work:** Implement the adapter, error mapping, warning identifier and the event privacy rules.
- **Accept:** Passes the contract tests on both versions; 429 maps to possibly billed; nothing from AI Client events is stored.
- **Test:** Contract, mapping and event-content tests.

## Stage 8. First end-to-end AI request

### AIW-801 Milestone REST routes
Owner: Claude Code · Depends on: AIW-503, AIW-605, AIW-702 · Risk: Medium · Effort: M · Status: Done (PR #34, merged)

- **Work:** Models, policy, budgets, prices, test request, usage, reconciliation resolution, warning and acknowledgement.
- **Accept:** Administrator can configure and run a request; others cannot; a real adapter is refused until a budget is set and the warning acknowledged; only aiw_manage_ai can resolve a blocking attempt, with a note.
- **Test:** REST tests.

### AIW-802 End-to-end automated scenario
Owner: Claude Code · Depends on: AIW-801, AIW-604, AIW-505 · Risk: Medium · Effort: S · Status: Done (PR #35, merged)

- **Work:** Install, configure, request, record, erase.
- **Accept:** Scenario passes on the whole matrix.
- **Test:** The scenario itself.

### AIW-803 Manual test with a real provider
Owner: Product Owner · Depends on: AIW-802 · Risk: Medium · Effort: S · Status: Done on the Product Owner's attestation (31 December 2026; [runbook](AIW-803-manual-test.md))

- **Work:** Owner installs a provider plugin and key on a test site, sets a monthly budget, reads and acknowledges the warning, and follows a written script (decision D4).
- **Accept:** Request succeeds; usage and cost recorded; no key in any log.
- **Test:** Scripted manual run with evidence.
- **Evidence:** reported by the Product Owner: Narra Router, `gpt-6-luna-free`, HTTP 200, output `AIW803 ok`, cost 3 micro-USD, settled with no remaining reservation and the lock released; the leak check of step 11 passed (attested). Raw replies and query results are not in the repository ([report, section 6](milestone-1-report.md#6-real-provider-verification-aiw-803)).

## Stage 9. Security and integration quality gates

### AIW-901 Concurrency and interruption gate
Owner: Claude Code · Depends on: AIW-802 · Risk: Critical · Effort: M · Status: Done

- **Work:** Sustained parallel and fault runs on both databases.
- **Accept:** No admission above the budget, overages recorded in full, zero double settlement, F1 to F18 pass on both databases, fake provider usable while locked.
- **Test:** Repeated stress runs.
- **Evidence:** F1 to F18 are covered by tests; processes are killed mid-request and race settlement, recovery and late replies. The full suite passed, and the interruption, contention and claim tests passed 25 repetitions on MySQL 8.4 and on MariaDB 10.11; CI runs the suite on MariaDB 11.4 too.

### AIW-902 Security gate
Owner: Claude Code · Depends on: AIW-802 · Risk: High · Effort: M · Status: Done

- **Work:** Secret leakage, authorization, input, warning behaviour, privacy wording and event privacy review.
- **Accept:** No High or Critical finding open.
- **Test:** Canary scan and route review.
- **Evidence:** route, capability, input, SQL, gateway-path, warning, privacy wording and event review; canary scans including a provider error that echoes the key and prompt; independent review by Google Antigravity. No High or Critical finding open.

### AIW-903 Compatibility and Persian gate
Owner: Claude Code · Depends on: AIW-802, AIW-504 · Risk: Medium · Effort: S · Status: Done

- **Work:** Matrix, shared-hosting limits, WooCommerce on and off, Persian and RTL.
- **Accept:** All combinations pass.
- **Test:** Matrix run and checklist.
- **Evidence:** full CI matrix (PHP 8.2 to 8.5, WordPress 7.0 and latest, MySQL 8.4, MariaDB 10.11 and 11.4), WooCommerce and activation jobs; integration suite within 128 MB; Persian round trips and catalogue check. There is no admin screen yet, so right-to-left layout is not verified and must be checked with each screen. The 30-second shared-hosting limit was not tested; see FU-3.

### AIW-904 Milestone report and documentation
Owner: Claude Code · Depends on: AIW-803, AIW-901, AIW-902, AIW-903 · Risk: Low · Effort: S · Status: Done (31 December 2026)

- **Work:** Update status, risks and verification; report limits.
- **Accept:** Owner can accept or reject on recorded evidence.
- **Test:** Document checks.
- **Evidence:** [Milestone 1 completion report](milestone-1-report.md), reviewed by Google Antigravity. The Product Owner's acceptance of the milestone is separate and not yet recorded.

## Follow-up tasks (not scheduled)
Found while drafting [ADR-016](../ADRs/ADR-016-hybrid-providers.md). They are implementation work, are not
among the 30 tasks above and change no acceptance criterion of this milestone.

### FU-1 Keep provider adapters behind the Gateway
Status: Not scheduled · Required before any Studio module or direct adapter is released

- **Work:** Modules cannot reach an adapter that can execute; static rule for outbound calls
  ([ADR-016, gaps](../ADRs/ADR-016-hybrid-providers.md#gateway-enforcement)).

### FU-2 Record the model the provider actually used
Status: Not scheduled

- **Work:** The Gateway discards `ProviderResult::$reportedModel`. Note it when it differs from the
  requested model, as verification V4 (approved, D8) and the
  [AI Control Center](../studios/ai-control-center.md#provider-adapters) describe.

### FU-3 Prove AI requests under a 30-second host limit
Status: Not scheduled · Owner: Claude Code · Risk: Medium · Depends on: AIW-803 (real reply times) ·
Required before any release claims shared-hosting support, or a production job runs AI

Found in the Milestone 1 risk triage. One provider call may wait 30 seconds
(`Pipeline::TIMEOUT_SECONDS`), and each fallback model adds up to 30 more in the same web or cron
request. PHP on Linux does not count network waiting against `max_execution_time`, but a web server,
PHP-FPM or proxy limit does. A process killed mid-call leaves the attempt `sent`; recovery then charges
it provisionally and blocks real requests until an administrator resolves it. The adapter may also list
models over HTTP inside the same request, after the lock is taken and without the 30-second option, when
the cached list has expired. The 30 is written twice (`Pipeline` and the adapter).

- **Work:** Measure on a host with a 30-second wall-clock limit; then give the request one time budget
  shared by the model list, the call and any fallbacks (one constant), or move long work to a job that fits.
- **Accept:** With a provider slower than the limit, a test request and a job both end with a settled
  attempt and a released lock, with no administrator action; the supported host limits are written down.
- **Test:** A disposable site behind PHP-FPM with `request_terminate_timeout = 30`, WP-Cron only,
  128 MB, no persistent object cache; a local fake provider that delays its model list and its reply by 5, 25 and
  40 seconds, with and without a fallback; then check the ledger and the lock.
