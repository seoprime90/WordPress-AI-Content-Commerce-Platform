# Milestone 2 plan: AI Control Center and Skills Studio

Owner: Claude Code (Engineering Manager). Authorized by the Product Owner on 31 December 2026 (D17).
Specifications: [AI Control Center](../studios/ai-control-center.md), [Skills Studio](../studios/skills.md),
[ADR-009](../ADRs/ADR-009-credential-management.md), [ADR-016](../ADRs/ADR-016-hybrid-providers.md),
[architecture](../architecture.md).

## Objective

An administrator manages providers, models, prices, policies, budgets and usage from WordPress screens,
in English and Persian; writes, versions, previews and tests Skills; and can connect a keyed
OpenAI-compatible provider without a third-party add-on.

## Out of scope

| Left out | Why |
|---|---|
| Content, Keyword, Product, Media, Publishing, Analytics studios | Later milestones |
| Native adapters | ADR-016: only when neither existing adapter can do the job |
| Troubleshooting capture of prompts and outputs | Stores content; needs approved retention periods (D5) first |
| Automatic model selection (policy precedence after global) | Would spend on a model nobody chose; policy stays explicit |
| Streaming, embeddings, media, asynchronous providers | Not needed by these two studios |
| Price list shipped with the plugin | Goes out of date; prices stay administrator entries with a date |
| Policy parameters such as temperature | No task needs them yet |
| WordPress Site Health checks | Status stays on our overview screen; revisit before a release |
| Skills journey 4 (product description) | Needs the Product Studio |
| Production deployment, release, multisite | Not authorized |

Automatic model selection and the price list are narrower than the Control Center specification; this
table is the record of that deviation. The specification acceptance criterion about capture is therefore **not** met by this milestone and the
completion report must say so.

## Engineering decisions (routine, within approved architecture)

| Decision | Reason |
|---|---|
| Screens are plain JavaScript on WordPress's `wp-element`, `wp-components`, `wp-api-fetch`; no build step, no npm | Architecture requires WordPress components shipped ready; nothing to compile or audit |
| Screens call the `aiw/v1` REST routes only | One permission and validation path |
| AI Control Center is core management code and is always on; Skills is the first real module | Matches the specification |
| Changes to stored data are additive migrations | ADR-024 |
| Screen scripts use `wp-i18n` with script translations, no `__experimental` components, CSS logical properties | Persian, right-to-left and WordPress 7.x stability |
| No retention period is activated | Waits for D5 ([proposal](../retention-policy-proposal.md)) |

## Sequence and dependencies

Stage 1 first: FU-1 must hold before a module ships, and the time budget shapes every later call.
Stages 2 and 3 then proceed in parallel where files do not overlap. Stage 4 follows stage 1 and the
screen shell. Stage 5 closes the milestone. One pull request per task or small group of tasks.

## Tasks

Status values: Not started, In progress, In review, Done. Every task: tests first where practical, full CI
before merge. "CC" is Claude Code, "AG" Google Antigravity.

| ID | Task | Owner | Depends on | Risk | Status |
|---|---|---|---|---|---|
| AIW2-001 | Record M1 acceptance, this plan, retention proposal, AGENTS.md | CC, AG review | none | Low | Done (PR #43) |
| AIW2-101 | FU-1: adapters reachable only through the Gateway | CC | 001 | High | Done (PR #42) |
| AIW2-102 | FU-2: record the model the provider reported | CC | 001 | Medium | Done (PR #44) |
| AIW2-103 | One time budget for a request, passed to adapters (ADR-016 gap 4) | CC | 101 | High | Done (PR #45) |
| AIW2-104 | FU-3: prove requests under a 30-second host limit ([evidence](FU-3-host-limit.md)) | CC | 103 | Medium | Done (PR #46) |
| AIW2-201 | Screen shell: menu, asset loading, module routes and screens | CC | 101 | Medium | Done (PR #50) |
| AIW2-202 | Management API gaps: tasks, prices, usage summary, provider status, one compare-and-swap writer for all settings | CC | 001 | Medium | Done (PR #51) |
| AIW2-207 | Module host: built-in modules, replaceable Skill resolver, module privacy, purge and schema status | CC | 101 | High | Done (PR #48) |
| AIW2-208 | Warning and acknowledgement per (adapter, provider) (ADR-016 gap 3) | CC | 101 | High | Done (PR #49) |
| AIW2-203 | Screens: overview, models and prices, policies, budgets, warning, test request | CC | 201, 202, 208 | Medium | In review |
| AIW2-204 | Screens: usage and cost, 80% warning, resolving blocked requests | CC | 102, 203 | High | Not started |
| AIW2-205 | Skip a repeatedly failing provider for a few minutes | CC | 103 | Low | Not started |
| AIW2-301 | Skill format: parser and validator | AG, CC review | 001 | Medium | Done (PR #47) |
| AIW2-302 | Skill composition and precedence (P1 to P14) | AG, CC review | 301 | Medium | Done (PR #47) |
| AIW2-303 | Skills module: post type, `skill_versions`, activate and roll back, resolver | CC | 201, 207, 302 | High | Done (PR #52) |
| AIW2-304 | Skills REST routes, import and export | CC | 303 | Medium | Done (PR #53) |
| AIW2-305 | Skills screens: list, editor, validation, preview, versions | CC | 201, 304 | Medium | Not started |
| AIW2-306 | Test cases and test runs through the Gateway, privacy callbacks | CC | 103, 208, 303 | High | Not started |
| AIW2-401 | CredentialVault: environment and constant secrets bound to an origin | CC, AG review | 101 | Critical | Not started |
| AIW2-402 | Encrypted database records, write-only route, key rotation | CC, AG review | 401 | Critical | Not started |
| AIW2-403 | Provider registry and `openai-compatible` adapter, warning per provider, output limit per model | CC, AG review | 102, 103, 202, 208, 401 | Critical | Not started |
| AIW2-404 | Provider and credential screens | CC | 203, 402, 403 | High | Not started |
| AIW2-901 | Security gate | CC and AG | 204, 205, 305, 306, 404 | High | Not started |
| AIW2-902 | Persian and right-to-left verification of every screen | CC | 204, 305, 404 | Medium | Not started |
| AIW2-903 | Compatibility and shared-hosting gate | CC | 104, 901 | Medium | Not started |
| AIW2-904 | Completion report | CC, AG review | all | Low | Not started |

## Acceptance criteria and test plans

| ID | Accepted when | Tested by |
|---|---|---|
| 101 | A module cannot obtain an object that can call a provider; models stay listed by `GET /ai/models`; outbound HTTP or `CredentialReader` outside its allowed place fails the build | Integration test from a fixture module; dependency-rule tests; `verify-gates.sh` |
| 102 | A different reported model is stored with the attempt and shown in usage; the requested model is unchanged | Ledger, pipeline, route and migration tests |
| 103 | Model lookup, call and fallbacks share one deadline below the lock deadline; a fallback with too little time is not started | Pipeline tests with a fake clock and slow fake adapter |
| 104 | Under PHP-FPM `request_terminate_timeout = 30`, delays of 5, 25 and 40 s end settled with the lock free | Disposable site and local fake provider; recorded evidence; supported limits written down |
| 201 | A module adds a screen and routes through contracts; assets load only on our screens; no capability, no menu | Integration tests; activation with and without WooCommerce |
| 202 | Two administrators cannot silently overwrite each other; a stale save is refused (409) before anything is audited; editing prices cannot drop those of an unconfigured provider; every route has a permission test | Route tests including stale saves |
| 207 | A module can supply the resolver, personal data handlers, purge targets and migrations through contracts; its schema state is in `/status` | Integration tests with the fixture module |
| 208 | Each provider has its own acknowledgement; the old AI Client acknowledgement still counts; export and erase cover it | Pipeline, route and privacy tests |
| 203 | Specification journeys 1 and 2 work without the command line; the warning shows next to every content input | Route tests; browser run on a disposable site with the fake provider |
| 204 | Journeys 3 and 4 work; a block can be resolved one item at a time with a note and audit record | Route tests; browser run |
| 205 | A failing provider is skipped, then retried after the window; never a paid probe | Pipeline tests with a fake clock |
| 301 | Valid files parse; each listed error and warning is produced; PHP, shortcodes and links stay plain text | Unit tests |
| 302 | P1 to P14 pass; same input gives same output and checksum; over the size limit is an error | Unit tests |
| 303 | Versions are never edited; rollback works; disabling affects new requests at once; studios work with the module off | Integration tests |
| 304 | Without `aiw_manage_skills` nothing can be created, activated or imported; Persian text round-trips | Route tests |
| 305 | Specification journeys 1 and 2 work; `dir="auto"` keeps mixed Persian and YAML readable | Browser run |
| 306 | Journey 3 works; runs use a `skills.test` task and go through budgets and the warning; runs can be deleted by hand and go with their Skill; export, erase and uninstall cover runs and cases; the purge target exists and stays off; only permitted users read them | Integration and privacy tests with the fake provider; browser run |
| 401 | A secret is released only to its declared origin; every unusable source fails closed; multisite refused | Unit and integration tests; planted-marker scan |
| 402 | ADR-009 "fail closed" and rotation rows hold; no route returns a secret | Same, plus route and tamper tests |
| 403 | ADR-016 transport rules hold; unpriced model refused; redirects, private addresses and oversize replies refused | Tests with a local fake server; marker scan; no real provider in CI |
| 404 | A provider can be added, checked for status and disabled; a secret is never shown again | Route tests; browser run |
| 901 | No High or Critical finding open | Route review, marker scan, independent review |
| 902 | Every screen verified in right-to-left with screenshots | Browser run in `fa_IR`; native-speaker review is recorded as open until someone does it |
| 903 | Full matrix passes; shared-hosting claim matches the FU-3 evidence | CI matrix |
| 904 | Owner can accept or reject on recorded evidence | Document checks |

## Design points settled by the plan review

From the independent review of 31 December 2026 (Antigravity). Each is checked by its task's tests.

| Task | Decision |
|---|---|
| 103 | One monotonic deadline per request, 22 s by default, below a 30 s host limit. Model lookup is inside it; each attempt's remaining time is passed to the adapter and to the ledger's lock deadline; an attempt with too little time left is not started |
| 303 | The active version is one pointer on the Skill post, so rollback is one write; version numbers are unique per Skill and rows are never updated; `SkillContext` gains the request instructions |
| 401 | One strict origin parser for declared origins and endpoint URLs; non-ASCII hosts without `ext-intl` are refused; environment values are read with `getenv()` |
| 402 | Secrets are accepted in the JSON body only, never echoed, replies are `no-store`; re-encryption is a compare-and-swap so a concurrent change wins |
| 403 | Direct adapters require a known price whatever `allow_unknown_price` says; the model's output limit lowers both the estimate and the request; an oversize reply is an error, not a truncation |
| 303, 306, 402, 403 | Each adds its tables, posts and options to `uninstall.php` |

## Risks

| ID | Risk | Level | Response |
|---|---|---|---|
| M2-R1 | A secret leaks through our own adapter, a log or a screen | Critical | ADR-009 rules, marker scans, two reviews of 401 to 403 |
| M2-R2 | An administrator-defined URL reaches internal services | High | `wp_safe_remote_post`, HTTPS, ports 443 and 8080, no redirects; DNS rebinding limit stated (R27) |
| M2-R3 | A screen lets a lower role spend or change limits | High | Server capability on every route, permission tests |
| M2-R4 | One shared request time budget makes slow models fail | Medium | State limits, show the timeout clearly; long work moves to jobs in later studios |
| M2-R5 | Persian wording and layout are wrong for readers | Medium | Logical CSS, RTL screenshots; native review still needed |
| M2-R6 | Scope is large | Medium | One task per pull request, gates at the end; anything cut is named in the report |

## Product Owner input

Nothing blocks the start. Before the milestone closes: retention periods (D5), otherwise expired Skill test
runs are not removed automatically and that criterion stays open; and, if available, a native Persian
review.
