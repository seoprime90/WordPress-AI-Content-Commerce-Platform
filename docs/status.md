# Status

**26 December 2026:** PROD-002 and PROD-003 are merged (PRs #1 and #2). The Product Owner approved
implementation of Milestone 1 (D1). Work follows the [task plan](implementation/PROD-003-task-plan.md).
ADR-024 (database migrations) is approved; AIW-401 (PR #11) and AIW-402 (core tables, PR #12)
are merged, as is AIW-403 (ledger tables, PR #14, commit `9cb78d9`).
ADR-011's change-approval states, ADR-021 and the provider API part of ADR-019 remain Proposed. The
ADR-009 revision and ADR-016 are approved and not yet built.

**Milestone 1:** accepted by the Product Owner on 31 December 2026, with the qualifications of its
[completion report](implementation/milestone-1-report.md) (AIW-803 closed on attestation; the 30-second
limit, right-to-left layout and provider billing unverified). It is not production ready.

**Milestone 2** (AI Control Center and Skills Studio) is authorized and in progress:
[plan and task status](implementation/milestone-2-plan.md).

## Roadmap
1. Foundation (done)
2. Core, AI and Skills design (done, merged)
3. Implementation readiness (done, merged): [blueprint](implementation/PROD-003-implementation-blueprint.md),
   [tasks](implementation/PROD-003-task-plan.md), [risks and decisions](implementation/PROD-003-risk-register.md),
   [verification](implementation/PROD-003-technical-verification.md)
4. Core skeleton and one real AI request end to end: Milestone 1 (done, accepted)
5. AI Control Center and Skills Studio: [Milestone 2](implementation/milestone-2-plan.md) (in progress)
6. Content and Keyword Studios
7. Product Studio
8. Media and Publishing Studios
9. Analytics Studio, hardening and release

Studios are specified just before they are built. No dates yet.

## Risks
Project-level risks. Implementation risks are in the
[risk register](implementation/PROD-003-risk-register.md).

| Risk | Response |
|---|---|
| Eight studios is a large V1 | Hold each to its minimum |
| Core AI Client is young and may not expose enough usage or error detail | Prove it early in stage 4 before building on it |
| Cost figures can drift from provider invoices | Label as estimates; keep prices updatable |
| Keys stored in the database are readable by other plugins | Recommend server-level keys |
| Other plugins can read AI Client prompts and results | Warn users before they submit; never claim privacy from site code |
| No supported way to retrieve a key outside the AI Client | Direct keyed integrations stay unsupported; prove the AI Client provider route early |
| Broken or slow cron on shared hosting | Diagnostics and server cron guidance |
| Podcast audio joining without server processing is unproven | Early test in the Media stage |
| Provider availability varies by country; legal and payment questions for Iran | No hard dependency; take legal advice before selling there |

## Open questions
- Product name and brand.
- Retention periods in ADR-021.
- Change-approval state names in ADR-011 (job statuses are approved).
- When to schedule the [ADR-009 vault](ADRs/ADR-009-credential-management.md) and
  [ADR-016](ADRs/ADR-016-hybrid-providers.md) adapters, and the
  [follow-up tasks](implementation/PROD-003-task-plan.md#follow-up-tasks-not-scheduled) FU-1, FU-2 and FU-3.
- How credentialed services outside the AI Client will work. Until proven, keyed OpenAI-compatible
  endpoints, direct keyed media services and keyword data-provider APIs (ADR-019) are unsupported.
- Legal confirmation that anonymised audit and cost records may be kept after erasure.
- Decisions D5 to D7 and D9 in the PROD-003 risk register.

## Change log
- 2026-12-22: PROD-001 foundation; PROD-002 design draft; corrections after Product Owner review; credential,
  budget, privacy and job permission corrections on the pull request.
- 2026-12-22: PROD-002 merged; PROD-003 readiness documents drafted.
- 2026-12-22: D2, D3 and D8 approved; budget overage, AI Client event privacy and Action Scheduler
  startup rules clarified.
- 2026-12-22: added the overage lock (any over-reservation blocks real-provider requests until resolved)
  and the warning required before content is sent through the AI Client.
- 2026-12-22: the spending lock now also fails closed for any sent attempt whose billing outcome could
  not be recorded, with failure-injection tests F1 to F11.
- 2026-12-22: D10 and D11 approved: one real AI request at a time, held by a database lock (the marker
  file was removed); recorded may-have-been-billed errors do not block. Tests F1 to F18.
- 2026-12-22: D1 approved; Milestone 1 implementation started with AIW-101 and AIW-102.
- 2026-12-22: AIW-101 and AIW-102 implemented and in review (PR #3). 28 tasks not started. WooCommerce
  runs begin with AIW-103.
- 2026-12-22: PR #3 merged. AIW-201 (core contracts and container) implemented and in review (PR #4).
  27 tasks not started.
- 2026-12-22: PR #4 (AIW-201) merged. AIW-103 (Action Scheduler 4.2.0 bundled) implemented and in review (PR #5).
  26 tasks not started.
- 2026-12-22: PR #5 (AIW-103) merged. AIW-202 (module registry, PR #6) and AIW-203 (redactor and logger, PR #7)
  implemented and in review. 24 tasks not started.
- 2026-12-22: PR #6 (AIW-202) merged. AIW-203 (redactor and logger, PR #7) implemented and in review.
  24 tasks not started.
- 2026-12-22: PR #7 (AIW-203) merged. AIW-301 (capabilities and permission service) implemented and in
  review. 23 tasks not started.
- 2026-12-22: PR #8 (AIW-301) merged. AIW-302 (settings service, PR #9) implemented and ready for
  merge; ADR-023 approved. 22 tasks not started.
- 2026-12-22: ADR-024 (database migrations) approved; risk R23 closed.
- 2026-12-23: AIW-401 (migration manager) implemented and in review. 21 tasks not started.
- 2026-12-26: AIW-401 recorded as merged (PR #11). AIW-402 (core tables) implemented and merged
  (PR #12). 20 tasks not started.
- 2026-12-28: AIW-403 (ledger tables) implemented and in review. 19 tasks not started.
- 2026-12-28: AIW-403 merged (PR #14, `9cb78d93de15b7f7aff8b0d5356ad13335577b8a`); all 18 CI checks passed.
  19 tasks not started.
- 2026-12-28: AIW-501 (diagnostic and audit storage) implemented and in review; AIW-701 (AI Client
  proof) in progress. 17 tasks not started.
- 2026-12-28: AIW-501 merged (PR #16). AIW-701 (AI Client proof) in review. 17 tasks not started.
- 2026-12-28: AIW-701 merged (PR #17). 17 tasks not started.
- 2026-12-28: AIW-702 (AI Client adapter) implemented ahead of its dependency AIW-605 and in review; it
  is not yet wired into a gateway. 16 tasks not started.
- 2026-12-28: AIW-702 merged (PR #19); the adapter is wired in with AIW-605. 16 tasks not started.
- 2026-12-28: AIW-601 (task registry and fake adapter) implemented and in review. 15 tasks not started.
- 2026-12-28: AIW-601 merged (PR #21). 15 tasks not started.
- 2026-12-29: AIW-602 (policy, model and price resolution, PR #23) and AIW-603 (budget reservation and
  settlement, PR #24) merged; neither is wired into the gateway until AIW-605. 13 tasks not started.
- 2026-12-29: AIW-502 (job queue, PR #26) and AIW-605 (gateway pipeline, PR #27) merged. Open: a job
  delayed over 24 hours fails on its first defer; a repeatedly failing provider is not yet skipped;
  no REST route yet accepts the AI Client warning. 11 tasks not started.
- 2026-12-29: AIW-604 (recovery and reconciliation, PR #29) merged. A late reply replaces the provisional
  charge only when it carries the provider's own usage, and never lowers a reconciled amount. Concurrent
  recovery was not exercised with separate processes. 10 tasks not started.
- 2026-12-29: AIW-503 (REST foundation, PR #31) merged: the status and job routes. The AI routes are
  AIW-801. 9 tasks not started.
- 2026-12-29: AIW-504 (i18n base, PR #32) and AIW-505 (privacy and purge, PR #33) merged. No retention
  period is active until ADR-021 is approved. The Persian wording needs a native speaker's review.
  Multisite clean-up was not run on a network install. 7 tasks not started.
- 2026-12-29: AIW-801 (AI REST routes, PR #34) merged. It adds `GET /ai/budgets` to the route table
  and the platform task `core.test`. 6 tasks not started.
- 2026-12-29: AIW-802 (end-to-end scenario, PR #35) merged and passed the full CI matrix. No production
  job runs AI yet, so its queue step uses an add-on style handler. 5 tasks not started.
- 2026-12-30: the Product Owner approved the hybrid credential and hybrid provider direction; the ADR-009
  revision and ADR-016 were drafted and await approval. No code changed.
- 2026-12-30: the Product Owner approved the ADR-009 revision and ADR-016 (D12 to D15). Nothing is built.
- 2026-12-30: AIW-901, 902 and 903 gates executed with an independent review. Fixed: jobs stayed scheduled
  after deactivation, data removal left the AI settings, paid requests did not require the `core` schema,
  a one-sided token count lost a possible overage, byte limits could split Persian characters, and AI
  refusals were not translated. Open, not blocking: a request refused as busy between reservation and send
  keeps its idempotency key, so a retry with that key is refused as a duplicate; a transient database
  deadlock while creating counter rows refuses the request instead of retrying; a failed reply without
  token counts is charged its reservation; some validation details are English inside a Persian sentence;
  right-to-left layout is unverified until screens exist. 2 tasks not started.
- 2026-12-30: risk triage before AIW-803. Fixed: an idempotency key stayed spent after a refusal that sent
  nothing, and token counts on a refused or unreadable reply were dropped, hiding a possible overage.
  FU-3 (30-second host limit) recorded. AIW-803 remains pending.
- 2026-12-31: fixed a provider add-on stretching a paid call past the execution lock's deadline, and added
  a disposable-site script for AIW-803 (PR #40).
- 2026-12-31: the Product Owner ran AIW-803 against Narra Router and reported success; AIW-904 wrote the
  [completion report](implementation/milestone-1-report.md). All 30 tasks done.
- 2026-12-31: the Product Owner accepted Milestone 1 with its qualifications (D16) and authorized Milestone 2
  under autonomous engineering management (D17). Plan and retention proposal written.
