# Decision records

**Approved** = approved by the Product Owner (PROD-002 and its review, 22 December 2026).
**Proposed** = awaiting approval. Still Proposed: ADR-011 (except its job statuses), the revision of ADR-009, ADR-016, ADR-021 and the
provider API part of ADR-019. Capabilities not yet proven are listed as
[implementation tests](studios/ai-control-center.md#implementation-tests-not-yet-proven), not decisions.

| ADR | Decision | Why | Status |
|---|---|---|---|
| 001 | WordPress 7.0+, PHP 8.2+ | Built-in AI Client and Connectors; excludes older sites | Approved |
| 002 | Standalone commercial plugin, single site, no required external infrastructure | Runs on ordinary hosting | Approved |
| 003 | WordPress-native modular monolith with eight independent studio modules | Clear boundaries without services to operate | Approved |
| 004 | AI Gateway is the central AI execution service, with WordPress AI Client as primary path | Core lacks our policies, budgets and fallback | Approved |
| 005 | Adapter interface for providers core does not cover | No provider is forced through core | Approved |
| 006 | Action Scheduler with WP-Cron integration and fallback | Proven queue; both depend on a working site cron | Approved |
| 007 | External services for heavy media; no server-side audio or video processing | Shared hosting cannot be relied on | Approved |
| 008 | No workflow engine in this phase | Module-level approval states are enough | Approved |
| 009 | WordPress Connectors is the only credential storage and retrieval mechanism; without a connector the provider is disabled. [Revision 2](ADRs/ADR-009-credential-management.md) (hybrid credentials) is proposed | One place for keys. Core does not encrypt database keys | Approved; revision Proposed |
| 010 | WordPress hooks as the event system | No new abstraction | Approved |
| 011 | [Workflow state and execution](ADRs/ADR-011-workflow-state-and-execution.md) | Module-owned states, no engine. Job statuses approved (22 December 2026); change-approval states not yet approved | Proposed |
| 012 | Technical prefix `aiw_`, independent of the future brand | Renaming stored data later is costly | Approved |
| 013 | Our code GPL-2.0-or-later; Action Scheduler bundled in the ZIP | Action Scheduler is GPL-3.0, so the shipped package is GPL-3; buyers may redistribute GPL code | Approved |
| 014 | Markdown Skills with keyed sections, lockable, fixed precedence | Predictable inheritance in any language | Approved |
| 015 | Prompt and output logging off by default | Privacy and database size | Approved |
| 016 | [Hybrid providers](ADRs/ADR-016-hybrid-providers.md): AI Client, OpenAI-compatible endpoints and native adapters, all behind the Gateway | Market choice without depending on one provider. Keyed endpoints stay unsupported until it and the ADR-009 revision are approved | Proposed |
| 017 | Embeddings and streaming are optional, detected at run time | Only in WordPress 7.1+ | Approved |
| 018 | `product_type` means the WooCommerce product type, built-in or custom; `product_category` is a separate scope | Type and classification are different things | Approved |
| 019 | Keyword data: (a) CSV import; (b) direct APIs of user-owned data-provider accounts that need credentials | Real figures without reselling data | (a) Approved. (b) Proposed; unsupported until a supported credential integration is proven |
| 020 | Direct plugin sales as the initial commercial model | WordPress.org does not allow locked paid features | Approved |
| 021 | Retention defaults: capture window 1 hour, capture 24 hours, Skill test runs 30 days, job status 30 days, diagnostics 14 days, audit 12 months, AI usage 13 months | Keep data no longer than needed | Proposed |
| 022 | Seven initial tables; Skills as post type plus version table | Query-heavy and historical data only | Approved |
| 023 | [Settings contract](ADRs/ADR-023-settings-contract.md): small typed schema, one option per module, no secrets | Modules need a stable way to declare settings | Approved |
| 024 | [Database migrations](ADRs/ADR-024-database-migrations.md): additive-only SchemaBuilder, owner-token lock | Safe upgrades on shared hosting without rollback | Approved |

## PROD-003 decisions
Approved by the Product Owner on 22 December 2026. The full list, including what is still open, is in
the [risk register](implementation/PROD-003-risk-register.md#product-owner-decisions).

| Ref | Decision |
|---|---|
| D2 | Job statuses are exactly `queued`, `running`, `succeeded`, `failed`, `cancelled` |
| D3 | V1 budgets are in US dollars. Real provider requests are blocked until a monthly site budget is explicitly set. The fake provider stays available without spending |
| D8 | Accept verification changes V1, V3 and V4, and V2 with a correction: an HTTP 429 may have been billed unless documented evidence for that provider shows otherwise |
| D10 | V1 allows one in-flight cost-incurring real request per site; no other may start until it is settled or resolved |
| D11 | Recorded may-have-been-billed errors do not by themselves block further requests |

**D1, approved 22 December 2026:** implementation of Milestone 1 only. It does not authorize deployment,
destructive or irreversible data changes, security or permission boundary changes, secret access, network
exposure changes, budget-limit changes or unapproved architecture changes.
