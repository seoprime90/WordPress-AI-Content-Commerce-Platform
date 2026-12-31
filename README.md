# WordPress-AI-Content-Commerce-Platform

**AI Content & Commerce Platform** (working title)

A standalone commercial WordPress plugin for AI-assisted content, SEO, WooCommerce products,
media, publishing and analytics. Persian and English, including right-to-left screens.

**Stage:** Milestone 1 (foundation) is accepted; [Milestone 2](docs/implementation/milestone-2-plan.md) is in progress. See the [completion report](docs/implementation/milestone-1-report.md). It has
the AI gateway, budgets and REST routes, but no admin screens or Studios, and is not ready for production.
Still Proposed: ADR-011 (except job statuses), ADR-021 and the keyword provider APIs in ADR-019
([decisions](docs/decisions.md)).

**Requires:** WordPress 7.0+, PHP 8.2+. WooCommerce only for product features.

**Licence:** GPL-2.0-or-later.

| Document | Holds |
|---|---|
| [Product foundation](docs/product-foundation.md) | Purpose, users, principles, scope |
| [Features](docs/features.md) | Studio inventory and shared requirements |
| [Architecture](docs/architecture.md) | Core, modules, data model, security, performance, testing |
| [Decisions](docs/decisions.md) | Decision records and their status |
| [ADR-009 revision](docs/ADRs/ADR-009-credential-management.md) | Hybrid credential management (Approved, not built) |
| [ADR-011](docs/ADRs/ADR-011-workflow-state-and-execution.md) | Workflow state and execution (Proposed) |
| [ADR-016](docs/ADRs/ADR-016-hybrid-providers.md) | Hybrid provider architecture (Approved, not built) |
| [Implementation blueprint](docs/implementation/PROD-003-implementation-blueprint.md) | How the first milestone is built |
| [Task plan](docs/implementation/PROD-003-task-plan.md) | Tasks and dependencies |
| [Risk register](docs/implementation/PROD-003-risk-register.md) | Risks and Product Owner decisions |
| [Milestone 1 report](docs/implementation/milestone-1-report.md) | What is built, verified and still open |
| [Technical verification](docs/implementation/PROD-003-technical-verification.md) | What WordPress's AI Client does and does not provide |
| [Development](docs/development.md) | How to run the tests and checks |
| [Retention proposal](docs/retention-policy-proposal.md) | Proposed periods, not active |
| [AGENTS.md](AGENTS.md) | How people and agents work here |
| [Status](docs/status.md) | Progress, roadmap, risks, change log |
| [AI Control Center](docs/studios/ai-control-center.md) | AI Gateway, providers, models, costs |
| [Skills Studio](docs/studios/skills.md) | Skill format, scopes, versions, testing |

Other studio specifications are added when each studio is specified.
