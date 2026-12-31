# Milestone 1 completion report

Prepared by Claude Code for the Product Owner (AIW-904), 31 December 2026.
Code reported on: `main` at `8594de1`. Tasks: [task plan](PROD-003-task-plan.md). Scope and design:
[blueprint](PROD-003-implementation-blueprint.md).

**Accepted by the Product Owner on 31 December 2026** (decision D16), with the qualifications below. The
acceptance removes none of them.

## 1. Executive summary

All 30 tasks of Milestone 1 are closed, two of them with a qualification:

- **AIW-803** (real provider) is Done **on the Product Owner's decision, on attestation**. The runbook asks
  for recorded evidence before it is Done; that evidence was not collected
  ([section 6](#6-real-provider-verification-aiw-803)).
- **AIW-903** passed its automated matrix. The 30-second shared-hosting limit (now FU-3) and right-to-left
  layout (no screens yet) were not tested.

The plugin installs safely, registers modules, enforces permissions and budgets, and has sent one request to
a real provider through its gateway.

This is a foundation, **not a product and not production ready**. It has no admin screens, no Studio and no
job that runs AI. The real-provider evidence is one request, reported by the Product Owner.

**Recommendation:** accept Milestone 1 with the limits below. Start Milestone 2 specification and planning;
do not start Milestone 2 implementation yet ([section 12](#12-milestone-2-readiness)).

## 2. Objectives

From the blueprint, "Proves": safe install and activation; kernel boot; fixture module registration;
permissions; a fake provider at no cost; a request through the gateway; idempotent reservation and
settlement; usage records; safe errors; and a manual request through a real provider.

## 3. Completed tasks

| Stage | Tasks | Pull requests |
|---|---|---|
| Skeleton, tooling, bundled Action Scheduler | AIW-101, 102, 103 | #3, #5 |
| Contracts, modules, redaction and logging | AIW-201, 202, 203 | #4, #6, #7 |
| Permissions and settings | AIW-301, 302 | #8, #9 |
| Migrations and tables | AIW-401, 402, 403 | #11, #12, #14 |
| Audit, jobs, REST, Persian base, privacy | AIW-501 to 505 | #16, #26, #31, #32, #33 |
| Gateway, policy, budget, recovery | AIW-601 to 605 | #21, #23, #24, #27, #29 |
| AI Client proof and adapter | AIW-701, 702 | #17, #19 |
| REST routes and end-to-end scenario | AIW-801, 802 | #34, #35 |
| Manual real-provider test | AIW-803 (Product Owner) | procedure #36; preparation and fixes #39, #40 |
| Quality gates | AIW-901, 902, 903 | #38 |
| This report | AIW-904 | the pull request that adds it |

## 4. Capabilities: how far each is verified

"Automated" means unit or integration tests that run in CI, with a fake provider and no network.
"Real" rests entirely on the Product Owner's report of the one AIW-803 run; some entries are inferred
from its success (HTTP 200), and no artifacts are stored.

| Capability | Implemented | Automated and CI | Real (reported) |
|---|---|---|---|
| Requirement guard, activation, uninstall | Yes | Yes | Activation only |
| Module registry and contracts | Yes | Yes (fixture module only) | No |
| Capabilities and per-route permission checks | Yes | Yes | Administrator success path only |
| Migrations and schema checks | Yes | Yes | Installed |
| Job queue, two drivers, leases and recovery | Yes | Yes | No |
| Redaction, diagnostic and audit storage | Yes | Yes | Leak check (attested) |
| REST routes | Yes | Yes | Test-request path |
| Policy, model and price resolution | Yes | Yes | Global policy, one priced model only |
| Budget reservation, execution lock, settlement | Yes | Yes | Success path |
| Idempotency, interruption recovery, spending lock, reconciliation | Yes | Yes | No |
| Error classes, retry hints and fallback (no automatic retry) | Yes | Yes | No |
| AI Client adapter | Yes | Yes (fake provider) | One text request |
| Persian catalogue, normalizer, Jalali dates | Yes | Yes | No |
| Personal data export and erasure | Yes | Yes (single site) | No |

## 5. CI verification

| Evidence | Result |
|---|---|
| Pull request #40, head `1bd429c`, full matrix | 38 of 38 checks passed (15 superseded runs were cancelled) |
| What the 38 cover | Integration on PHP 8.2 to 8.5, WordPress 7.0 and latest, MySQL 8.4, MariaDB 10.11 and 11.4; unit; static checks; PHP 7.4 parse; activation, supported and refused; WooCommerce 10.8.0 and 11.4.0 |
| `main` after the merge (`8594de1`) | 18 of 18 checks passed (the reduced matrix) |
| Test counts in those logs | 310 integration tests, 258 unit tests |

The pull request that adds this report also pins the two CI actions to commit ids (R22); its checks are
the evidence for that change.

The repeated stress runs of AIW-901 (25 repetitions on MySQL 8.4 and MariaDB 10.11) were run locally, not
in CI.

## 6. Real-provider verification (AIW-803)

**Source: the Product Owner's report on 31 December 2026.** No request, reply, ledger rows or screenshots
are stored in the repository, and the disposable site no longer exists, so none of this can be re-checked.

| Item | Reported |
|---|---|
| Provider and model | Narra Router (OpenAI-compatible), `gpt-6-luna-free` |
| Result | HTTP 200, output `AIW803 ok` |
| Cost | 3 micro-USD |
| Ledger | Settled, no remaining reservation, spending lock released |
| Leak check (runbook step 11) | Run and passed, by the Product Owner's attestation |
| Afterwards | Test key revoked; Narra account usage checked |

**Path the [runbook](AIW-803-manual-test.md) prescribes** (the installed commit and versions were not
reported back): a disposable WordPress 7.2 built by
`tools/aiw803-site.sh`, the third-party add-on "AI Provider for OpenAI Compatible Servers" 1.1.0, the
platform's `ai-client` adapter, and the key in an environment variable. The Product Owner accepted the
add-on for the disposable site only.

**Not reported:** token counts, the reserved amount, the number of attempts and ledger rows, warnings, the
installed commit, the replies of steps 9 and 10, and Narra's usage or charge figure.

**What the cost figure is.** When the cost source is `reported`, the platform calculates it from token
counts the provider reports and a price entered by hand; when counts are missing it records the reservation
instead (`estimated`). The cost source and token counts were not recorded for this run. The reservation is a separate, higher amount held before the call; it is not the cost.
The 3 micro-USD was **not** shown to match what Narra charged: the usage was checked, but no figure was
recorded.

## 7. Security and spending controls

| Control | Evidence |
|---|---|
| A capability on every route; roles tested | Automated |
| No paid request until a monthly budget is set; unknown price refused unless allowed | Automated; budget set in AIW-803 |
| Money reserved before the call; one paid request at a time per site | Automated, including parallel processes |
| Overage or unrecorded outcome locks further paid requests | Automated, including killed processes |
| Idempotent requests; no automatic retry of an uncertain call | Automated |
| Keys, prompts and answers absent from tables, logs and responses | Automated canary tests; AIW-803 leak check (attested) |
| Warning acknowledged before content reaches the AI Client | Automated; done in AIW-803 |

The AIW-902 gate, reviewed by Google Antigravity, closed with no High or Critical finding open. Changes
made at and after the gate (#38, #39, #40) each had an Antigravity review; the corrections made in
response were checked by tests but **not reviewed a second time**. There has been no external penetration test.

Since the gate, three faults were found and fixed: a spent idempotency key after a refusal that sent
nothing and dropped token counts on refused replies (#39), and a provider add-on stretching a call past
the execution lock's deadline (#40).

## 8. Not verified

- Any official provider plugin (OpenAI, Anthropic, Google), any other model, and the route of saving a key
  on the Connectors screen, including whether saving it is billed.
- Against a real provider: timeouts, 429 and server errors, content refusal, missing usage, fallback,
  concurrency, recovery, and provider-side retries after a failure.
- Match between recorded cost and provider billing.
- Operation under a 30-second shared-hosting limit (FU-3).
- Right-to-left layout and any admin screen: there is none yet. Persian wording has had no native review.
- Multisite, including its data clean-up.
- A production job that runs AI, load or performance under real use, and upgrade from a released version
  (there is no release).

## 9. Known limitations

| Limitation | Effect |
|---|---|
| One paid request at a time per site (approved, D10) | A slow call delays all others |
| A database deadlock while creating budget counters refuses the request instead of retrying | The caller retries |
| A failed reply without token counts is charged the reservation | Spend may be overstated, never silently lowered |
| A job's maximum wait counts from its creation | A job scheduled more than 24 hours ahead fails at its first deferral |
| A repeatedly failing provider is not skipped (cool-down excluded from this milestone) | It is tried again on each request |
| No retention period is active until ADR-021 is approved | Records are kept |
| Some validation details are English inside a Persian sentence | Cosmetic |
| Other plugins can read AI Client prompts and results; Connectors keys in the database are unencrypted | Stated to users; cannot be prevented |
| The 30 seconds apply to each call: an uncached model list, the generation and each fallback add up in one request | A request can outlast a host limit or the lock deadline (FU-3) |
| The 30-second limit does not cover DNS lookup before the transfer, or hooks that run later | A call could still outlast it |
| JSON replies are checked for parsing, not against the task's schema | A wrongly shaped reply counts as success |
| The redactor may not recognise a key in an unusual format | Adapters' 401 and 403 text is not stored by the pipeline, but a discovery error is logged |
| The OpenAI-compatible add-on route is for the test only | Keyed OpenAI-compatible endpoints remain unsupported |

## 10. Outstanding follow-ups

| Item | When it is needed |
|---|---|
| FU-1: keep provider adapters behind the Gateway | Before any Studio module or direct adapter is released |
| FU-2: record the model the provider actually used | Before ADR-016's direct adapters |
| FU-3: prove requests under a 30-second host limit | Before claiming shared-hosting support or running AI in a production job |
| ADR-009 vault and ADR-016 adapters (approved, not built) | Before keyed OpenAI-compatible or native providers are supported |
| D5 retention periods, D6 name and text domain, D9 legal view | Before any release |
| D7 credentialed services and short video | Before the Media and Keyword stages |
| ADR-011 change-approval states (Proposed) | Before any publishing or product write |
| Persian wording review; right-to-left check of each screen | With the first screens |

## 11. Milestone 2 dependencies

The roadmap's next stage is the AI Control Center and Skills Studio
([AI Control Center](../studios/ai-control-center.md), [Skills Studio](../studios/skills.md)). It needs:

1. An approved scope, task plan and risk register for Milestone 2. Decision D1 authorized Milestone 1 only.
2. FU-1 closed, early in that plan, before a Studio module ships.
3. A decision on retention for Skills Studio test runs (ADR-021, proposed 30 days).
4. A decision whether the ADR-009 vault and ADR-016 adapters are in Milestone 2 or later.
5. A right-to-left and Persian check in the definition of done of every screen.

## 12. Milestone 2 readiness

| Question | Answer |
|---|---|
| Is the foundation sound enough to plan on? | Yes |
| Ready to start specification and planning? | Yes |
| Ready to start implementation? | **No**: there is no approved Milestone 2 scope or authorization |
| Ready for production or a release? | **No** (sections 8 to 10) |

## 13. Recommendation

Accept Milestone 1 as complete, on the evidence above and with its limits. Then authorize Milestone 2
planning only, with FU-1 as an early task.

If you require the AIW-803 evidence to be re-checkable, do not accept yet: repeat the run and keep the
replies, the two ledger queries and the provider's usage figure.
