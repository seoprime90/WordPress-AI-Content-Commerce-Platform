# PROD-003: risk register and decisions

## Risks
| ID | Risk | Level | Response | Tasks |
|---|---|---|---|---|
| R1 | Parallel requests overspend a budget or settle twice | Critical | Conditional updates in one transaction, guarded states, unique keys, parallel tests | AIW-603, AIW-901 |
| R2 | A call is interrupted and money or state is lost | Critical | `sent` marker, expiry, conservative charge, reconciliation | AIW-604 |
| R3 | WordPress reconnects mid-transaction and a query runs outside it | High | Connection check, ledger-based reconciliation, fault test | AIW-603, AIW-604 |
| R4 | A job acts after permission or approval is gone | High | Explicit checks at run time and before each write; no impersonation | AIW-502 |
| R5 | A key or private text reaches a log, error or response | High | One redactor, canary tests, field-by-field responses | AIW-203, AIW-902 |
| R6 | Other active code reads keys or prompts (including AI Client events) | High | Cannot be prevented; state it; recommend trusted plugins and environment keys | none |
| R7 | AI Client behaviour differs from the source reading | High | Prove first with a cost-free provider | AIW-701 |
| R8 | Coarse provider errors cause wrong retries or double billing | High | Conservative "may be billed" rule; no in-request retry | AIW-605, AIW-702 |
| R9 | Cost figures differ from invoices (estimates, missing usage, changed prices) | Medium | Label estimates, price snapshots, flag unknown usage | AIW-605 |
| R10 | A generation exceeds shared-hosting time limits | High | Background jobs with explicit timeout; short interactive tasks | AIW-502, AIW-903 |
| R11 | Activation or upgrade fails half way | High | Lock, verify, additive steps, disable the component | AIW-401 |
| R12 | Personal data survives erasure | High | Own exporter and eraser, per-table tests | AIW-505 |
| R13 | Availability checks are slow or cost money | Medium | Cache, never on page render, test real providers | AIW-702, AIW-803 |
| R14 | Another plugin's Action Scheduler copy or prevent filter changes behaviour | Medium | Documented functions only; test with WooCommerce; report "prevented" clearly | AIW-103, AIW-701 |
| R15 | Cron is broken or slow | Medium | Status route reports a stalled queue; server cron guidance | AIW-502 |
| R16 | Core AI Client changes between releases (7.0 and 7.2 already differ) | Medium | Use public calls only, no subclassing; test both | AIW-702 |
| R17 | V1 media and keyword features lack a supported credential route | High | Outside this milestone; decide before those stages (D7) | none |

## Product Owner decisions

| ID | Decision | Recommendation | Needed before |
|---|---|---|---|
| D1 | Authorize implementation of the milestone | Approve after review | Any task |
| D2 | Approve ADR-011 state names (job statuses) | Approve | AIW-502 |
| D3 | Budget currency, and behaviour when no budget is set | US dollars; no real-provider requests until a monthly budget is set | AIW-603 |
| D4 | Test site and provider account for the manual test | One provider plugin with a small spending cap | AIW-803 |
| D5 | Retention periods (ADR-021) | Approve the proposed values | Any release |
| D6 | Product name, folder and text domain | Decide with the brand | Any release |
| D7 | Credentialed services and short video in V1 | Test AI Client providers first; otherwise revisit V1 scope | Media and Keyword stages |
| D8 | Accept the changes V1 to V4 in the [verification](PROD-003-technical-verification.md#conflicts-with-approved-documents-and-proposed-resolutions) | Approve | AIW-605 |
| D9 | Legal view on keeping anonymised audit and cost records | Take advice | Any release |

ADR-016 and the provider API part of ADR-019 stay Proposed and are not part of this milestone.

## Routine engineering choices (made in the blueprint, no approval needed)
Directory layout, `Aiw` namespace, small container, start-up order, table columns and indexes,
micro-unit money, estimate formula, claim and lease rules, route names, test tooling. They can change
without altering approved behaviour.
