# PROD-003: risk register and decisions

## Risks
| ID | Risk | Level | Response | Tasks |
|---|---|---|---|---|
| R1 | Parallel requests overspend a budget or settle twice | Critical | Conditional updates in one transaction, guarded states, unique keys, parallel tests | AIW-603, AIW-901 |
| R2 | A call is interrupted and money or state is lost | Critical | `sent` marker, deadline, provisional charge, spending lock until an administrator resolves it | AIW-604 |
| R3 | WordPress reconnects mid-transaction and a query runs outside it | High | Connection check, ledger-based reconciliation, fault test | AIW-603, AIW-604 |
| R4 | A job acts after permission or approval is gone | High | Explicit checks at run time and before each write; no impersonation | AIW-502 |
| R5 | A key or private text reaches a log, error or response | High | One redactor, canary tests, field-by-field responses | AIW-203, AIW-902 |
| R6 | Other active code reads keys, or prompts and results through public AI Client events | High | Cannot be prevented and confidentiality cannot be guaranteed; users acknowledge a warning before submitting; never called private; nothing subscribed or stored; recommend trusted plugins and environment keys | AIW-702, AIW-902 |
| R7 | AI Client behaviour differs from the source reading | High | Prove first with a cost-free provider | AIW-701 |
| R8 | Coarse provider errors cause wrong retries or double billing | High | Conservative "may be billed" rule; no in-request retry | AIW-605, AIW-702 |
| R18 | A request costs more than reserved, so spending passes the budget | High | Record in full, flag, lock all real-provider requests until an administrator resolves it in an audited action; requests already sent may still add cost; provider-side spending cap for the manual test | AIW-603, AIW-605 |
| R19 | A block (a tiny excess or one unrecorded call) stops all real AI work until an administrator acts | Medium | Conservative estimate, visible status and event, clear error message | AIW-603, AIW-801 |
| R20 | One request at a time limits throughput, delays bulk work and lets one slow call hold up everyone | High | Accepted for V1 (D10): deferral without losing attempts, clear busy message; revisit before bulk and Media features | AIW-603, AIW-502 |
| R21 | The database loses a committed lock (crash with relaxed durability, restore from backup) or a provider plugin retries internally | Medium | Warn on the durability setting, check provider usage after a restore, verify provider behaviour. Provider plugin retries not yet tested | AIW-701, AIW-801 |
| R22 | A third-party CI action or a test dependency is compromised | Medium | Read-only token, no secrets in CI, lock file; pin actions to commit ids before release. **Actions pinned** in AIW-904 | AIW-904 |
| R9 | Cost figures differ from invoices (estimates, missing usage, changed prices) | Medium | Label estimates, price snapshots, flag unknown usage | AIW-605 |
| R10 | A generation exceeds shared-hosting time limits | High | Background jobs with explicit timeout; short interactive tasks. Proven for a 30-second limit with a local fake provider ([FU-3](FU-3-host-limit.md)); real model reply times are not measured | AIW-502, AIW-903, AIW2-104 |
| R11 | Activation or upgrade fails half way | High | Lock, verify, additive steps, disable the component | AIW-401 |
| R12 | Personal data survives erasure | High | Own exporter and eraser, per-table tests | AIW-505 |
| R13 | Availability checks are slow or cost money | Medium | Cache, never on page render, test real providers. Official provider plugins not yet tested | AIW-702, AIW-803 |
| R14 | Another plugin's Action Scheduler copy or prevent filter changes behaviour | Medium | Documented functions only; test with WooCommerce; report "prevented" clearly | AIW-103, AIW-701 |
| R15 | Cron is broken or slow | Medium | Status route reports a stalled queue; server cron guidance | AIW-502 |
| R16 | Core AI Client changes between releases (7.0 and 7.2 already differ) | Medium | Use public calls only, no subclassing; test both | AIW-702 |
| R17 | V1 media and keyword features lack a supported credential route | High | Outside this milestone; decide before those stages (D7) | none |
| R24 | Hybrid design: a changed endpoint or reference sends a secret or server variable elsewhere | Critical | Fixed name prefix, origin bound to every secret, permanent provider origin ([ADR-009 revision](../ADRs/ADR-009-credential-management.md)) | AIW2-401, AIW2-403 |
| R25 | Hybrid design: stored secrets are read by other PHP on the site, or lost with the vault key | High | Cannot be prevented for other code; warn, prefer environment, fail closed, document re-entry | AIW2-402 |
| R26 | **Closed for our own code.** Modules could reach the adapters through the container; the registry is now held only by the kernel and Gateway, and the dependency rule covers outbound calls. Third-party PHP can still bypass the Gateway | High | [ADR-016](../ADRs/ADR-016-hybrid-providers.md#gateway-enforcement) gaps 1 and 2 | AIW2-101 |
| R27 | Direct endpoints: DNS rebinding or a private IPv6 address passes core's URL check | Medium | HTTPS, no redirects, administrator-only endpoints; state the limit | AIW2-403 |
| R23 | **Closed.** The provisional shapes are settled by approved [ADR-023](../ADRs/ADR-023-settings-contract.md) (settings) and [ADR-024](../ADRs/ADR-024-database-migrations.md) (`SchemaBuilder`) | Medium | AIW-401 replaces the provisional `SchemaBuilder` as ADR-024 describes | AIW-401 |

## Product Owner decisions

| ID | Decision | Status |
|---|---|---|
| D1 | Authorize implementation of Milestone 1 (only that milestone) | **Approved**, 22 December 2026 |
| D2 | Job statuses: exactly `queued`, `running`, `succeeded`, `failed`, `cancelled` | **Approved**, 22 December 2026 |
| D3 | US dollars; real provider requests blocked until a monthly site budget is explicitly set; fake provider stays available | **Approved**, 22 December 2026 |
| D4 | Test site and provider account for the manual test (one provider, small spending cap). Needed before AIW-803 | **Decided**, 31 December 2026: a disposable site and Narra Router through a third-party add-on, accepted for that site only |
| D5 | Retention periods (ADR-021). Needed before any release | Pending |
| D6 | Product name, folder and text domain. Needed before any release | Pending |
| D7 | Credentialed services and short video in V1. Needed before the Media and Keyword stages | Pending |
| D8 | [Verification changes](PROD-003-technical-verification.md#differences-from-the-prod-002-text-and-their-resolution) V1, V3, V4; V2 with 429 treated as possibly billed | **Approved with correction**, 22 December 2026 |
| D9 | Legal view on keeping anonymised audit and cost records. Needed before any release | Pending |
| D10 | V1 allows one in-flight cost-incurring request per site, fail-closed | **Approved**, 22 December 2026 |
| D11 | Recorded may-have-been-billed errors (429 by default, timeouts, unclear network, 5xx) do not by themselves block | **Approved**, 22 December 2026 |
| D12 | Approve the [ADR-009 revision](../ADRs/ADR-009-credential-management.md) and [ADR-016](../ADRs/ADR-016-hybrid-providers.md) texts | **Approved**, 30 December 2026 |
| D13 | Keep WordPress Connectors for AI Client providers; the plugin cannot add encryption to keys WordPress stores | **Approved**, 30 December 2026 |
| D14 | Environment and constant secrets need an origin declared on the server | **Approved**, 30 December 2026 |
| D15 | Our own adapters refuse unpriced models; the AI Client behaviour is unchanged | **Approved**, 30 December 2026 |
| D16 | Accept Milestone 1 with the qualifications of its [completion report](milestone-1-report.md) | **Approved**, 31 December 2026 |
| D17 | Authorize planning and execution of [Milestone 2](milestone-2-plan.md), including the ADR-009 vault and ADR-016. Not production deployment; the boundaries of D1 still apply | **Approved**, 31 December 2026 |

The provider API part of ADR-019 stays Proposed. It was not part of Milestone 1; the
ADR-009 revision and ADR-016 are scheduled by D17.

## Routine engineering choices (made in the blueprint, no approval needed)
Directory layout, `Aiw` namespace, small container, start-up order, table columns and indexes,
micro-unit money, estimate formula, claim and lease rules, route names, test tooling. They can change
without altering approved behaviour.
