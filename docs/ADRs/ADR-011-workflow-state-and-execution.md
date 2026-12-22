# ADR-011: Workflow state and execution

**Status:** Partly approved. The background job statuses below were approved by the Product Owner on
22 December 2026 (PROD-003, D2) for the first milestone. The states for consequential changes remain
**Proposed** and will be settled in the Studio specifications.

## Context
Imports, publishing and generation need approval and background execution. A general workflow
engine is out of scope for this phase ([ADR-008](../decisions.md)).

## Decision
Each module keeps the state of its own work. The core provides only job status, the job queue and
the audit log.

**Consequential changes** (publishing, product content, price, stock, SKU) follow these states:

| State | Meaning | Next |
|---|---|---|
| `draft` | Proposed change, not yet submitted | `pending_approval`, `cancelled` |
| `pending_approval` | Waiting for a person | `approved`, `rejected`, `cancelled` |
| `approved` | Approver, time and content checksum recorded | `applying`, `stale`, `cancelled` |
| `applying` | A job is writing the change | `applied`, `partially_applied`, `failed`, `stale` |
| `stale` | Approval, permission, content or target no longer matches | `pending_approval`, `cancelled` |
| `partially_applied` | Some items succeeded | `applying` (remaining items), `cancelled` |
| `failed` | Nothing more will run without a retry | `applying`, `cancelled` |
| `applied`, `rejected`, `cancelled` | Final | none |

**Background jobs** have their own status, separate from the change they carry out:
`queued`, `running`, `succeeded`, `failed`, `cancelled` (**Approved**, exactly these five). A retry returns
a job to `queued`.

## Rules
- Only the owning module changes a state, and each change is written to the audit log.
- A retry applies only items not yet applied, after the checks in
  [Architecture §5](../architecture.md#5-background-jobs) pass again.
- Work that changes nothing consequential, such as generating a draft, uses job status only.
- Where each module stores this state is designed with that module.

## Consequences
- No shared engine or workflow designer to build and maintain.
- Modules repeat a small pattern. A shared helper is considered only if real duplication appears.
