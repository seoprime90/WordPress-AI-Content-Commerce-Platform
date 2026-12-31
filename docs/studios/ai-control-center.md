# AI Control Center

The **AI Gateway** is a core service. The AI Control Center is its management module and is always on.

The gateway is independent of the WordPress AI Client. It works through the `ProviderAdapter`
contract; the AI Client adapter is the primary adapter, not the gateway. Further adapters may be added
through documented contracts once their credential access and capabilities are supported.

## Flow
1. Check the user's permission.
2. Resolve the policy: task, then studio, then global.
3. Pick candidate models that have the needed capability.
4. Apply the rate limit and reserve budget.
5. Call the provider adapter.
6. On failure, classify, then retry or fall back.
7. Settle the cost, record the attempt, raise an event, return the result.

## Contracts

```php
interface AiGateway {
    public function run(AiRequest $request): AiResult;
    public function estimate(AiRequest $request): CostEstimate;
    public function isAvailable(string $taskId): bool;
}
interface ProviderAdapter {
    public function id(): string;
    public function isConfigured(): bool;
    public function incursCost(): bool;                               // false only for the fake test adapter
    public function warning(string $provider): ?ProviderWarning;       // warning users must accept first, or none
    public function models(): array;                                   // ModelInfo[]
    public function execute(ModelInfo $model, AiRequest $r): ProviderResult; // throws ProviderError
}
interface AsyncProviderAdapter extends ProviderAdapter {               // video, long audio
    public function submit(ModelInfo $model, AiRequest $r): RemoteJob;
    public function poll(RemoteJob $job): RemoteStatus;
}
```

| `AiRequest` | `AiResult` |
|---|---|
| task id, user, language | status, output parts |
| instructions and input (text, files) | provider and model actually used |
| Skill context | units used, cost, cost source (reported, estimated, unknown) |
| expected output (text, JSON schema, image, audio, video) | attempts and warnings |
| parameters, idempotency key | Skill versions used; always marked unverified |

A module declares each task: id (`content.draft`), required capabilities, output type and limits.
Streaming and embeddings are not required in V1. WordPress 7.1 adds both to its AI library, so
they are optional features detected at run time.

## Provider adapters
- **WordPress AI Client adapter (primary).** For providers installed as WordPress AI provider add-ons. It must select one exact model, because a "preference" can silently switch model and break policy and cost figures (to be proven, see below). The requested model is recorded, because the response normally repeats it; a different name returned by a provider is noted.
- **Direct adapters** for what the AI Client does not cover, registered through `aiw_register_provider_adapters`. A direct adapter that needs a credential is **unsupported** today (see Credentials).
- **OpenAI-compatible and native adapters** with their own credentials: **approved** ([ADR-016](../ADRs/ADR-016-hybrid-providers.md)), not yet built. Until it and the ADR-009 vault are built, endpoints that need a key are unsupported.

## Credentials
WordPress Connectors is the only credential mechanism ([ADR-009](../decisions.md)). Storing a
credential and retrieving it are separate things.

A [revision](../ADRs/ADR-009-credential-management.md) is **approved**: Connectors stays the path for AI
Client providers, and our own adapters get a separate vault. The rules below describe what is in force
and implemented.

| | What WordPress provides | What we do |
|---|---|---|
| **Storage** | The Connectors screen, environment variables and constants | Register or rely on a connector; keep no key field, option, table or file of our own |
| **Retrieval, AI Client providers** | WordPress passes the key to the provider inside the AI Client | Our code never handles the key |
| **Retrieval, our own code** | No supported public function returning an API key was found (checked 22 December 2026) | Nothing: we do not obtain it |

- `wp_get_connector()` and `wp_get_connectors()` are public but return descriptions, not secret values.
- We do not call private WordPress functions, and do not read a connector's database option,
  environment variable or constant ourselves. The username-and-password resolver added in
  WordPress 7.1 is marked private, so it is not used either.
- **Supported:** providers that work through the AI Client. This is the primary integration.
- **Unsupported until proven:** every direct integration that needs a credential. That includes
  keyed OpenAI-compatible endpoints, direct media services and keyword data-provider APIs.
- The route to try first for a missing provider is to build it as an AI Client provider, so that
  WordPress passes the key. It is unproven for our needs, especially long-running media.
- An unsupported or unconfigured provider is **disabled**: it is left out of model selection and
  the screen says why. There is no other place to enter a key.
- A custom endpoint address is an ordinary setting and may not contain a username, password or key.
- Known limit of Connectors: keys saved in the database are not encrypted and other plugins can
  read them. The screens recommend an environment variable or constant.

## Model registry and discovery
Each entry has: provider and model id, adapter, capabilities, size limits, price with unit,
currency and date, status (active, deprecated, disabled) and source.

Three sources, later ones winning: what the adapter reports, a price and capability list shipped
with the plugin, and administrator changes. Capability and configuration checks may contact the
provider, and some can make a paid call. They never run while a page renders; results are cached and
refreshed on request.

## Task-based selection
- A policy holds a primary model, ordered fallbacks, parameters and a maximum cost per request.
- Order of precedence: task, studio, global, then automatic (first configured model with the capability, in the administrator's provider order).
- A fallback must have the same capability and is used only if the policy allows it.

## Management API

`GET` on `/ai/policy`, `/ai/prices` and `/ai/budgets` returns a `version`; `PUT` must send it back and
is refused with 409 if the settings changed meanwhile. Saving prices keeps those of a provider that is
not configured now. `/ai/tasks`, `/ai/providers` and `/ai/usage?period=YYYY-MM` serve the screens.

## Usage and cost
- Cost = units × the price in force at the time; the price is copied into the record so history never changes.
- Units: input and output tokens, images, seconds or characters.
- Figures are estimates, not the provider's invoice. Unknown price is shown as unknown, not zero.
- Only this plugin's requests are counted. Other plugins using the same key are not.

## Limits
- Monthly site budget, daily per-user budget, maximum per request, requests per minute per user.
- Budgets are in US dollars. **No real provider request is made until a monthly site budget is set**; a
  missing budget never means unlimited. The fake test provider needs no budget and spends nothing.
- Warning at 80%; hard stop at 100% unless an administrator raises the limit.
- While a budget is active, models without a known price are blocked unless explicitly allowed.
- The limit controls which requests are **admitted**; it is not a guaranteed ceiling on the invoice. A
  request can cost more than was reserved. The whole actual or estimated cost is still recorded.
- **One real request at a time (V1).** At most one cost-incurring request is in flight on the whole site,
  held by a lock stored in the database. It is released only when the attempt is settled or moved to
  unresolved, never just because time passed. Further requests are refused or deferred. This limits
  throughput and bulk work. The fake provider is not affected.
- **Fail-closed spending lock.** Two things block **all further real-provider requests** on the site: a
  cost above the reservation (`over_reservation`), and a sent attempt whose billing outcome could not be
  recorded (`unresolved`). Remaining budget, a raised limit, a new month or recovery do not clear it.
  It clears only when an administrator has reconciled or explicitly overridden **every** such attempt,
  one by one, each with an audit record. Actual provider charges can exceed estimates and reservations.

### Budget reservation
The counter and request tables must use InnoDB. If they cannot, budgeted AI requests are refused.

**Reserve**, in one database transaction on one connection:
1. Before the transaction, make sure the counter rows exist (insert-if-missing on the unique scope and period).
2. `START TRANSACTION`. Lock the execution-lock row. For a real provider, if the lock is held or any
   attempt is blocking, `ROLLBACK` and refuse. A failed check also refuses.
3. Update the **site** row, then the **user** row, always in that order. Each update adds the amount only
   if it still fits: `SET reserved = reserved + amount WHERE ... AND spent + reserved + amount <= limit`.
   The row lock makes parallel requests wait, so each sees the others' reservations. The per-minute
   request count is checked and raised the same way.
4. Insert the attempt into `ai_requests` with state `reserved`, amount, both periods and an expiry time.
5. `COMMIT`.

**Rollback.** If either update changes no row, or any statement or the commit fails, `ROLLBACK`: neither
budget changes and the provider is not called. A deadlock or lock timeout is retried a few times, then
refused. The provider is never called inside the transaction. The gateway must not be called from inside
another transaction.

**Send and settle.**
- Before the provider call, the state changes from `reserved` to `sent` and is committed. If the
  attempt is no longer `reserved` (it expired and was released), nothing is sent. For a real provider the same
  transaction repeats the checks and takes the execution lock, and sets a deadline (the request timeout
  plus a margin). The lock is read back before the call; if it cannot be verified, nothing is sent.
- Settlement is one transaction that changes the attempt from `sent` to `settled` only if it is still
  `sent`. On the same counter rows it removes the reservation from `reserved` and adds the actual or
  estimated cost to `spent`, without a limit check (zero only if the request certainly was not billed).
  It cannot be applied twice.
- Settlement frees the execution lock in the same transaction. If it still fails after retries, one small
  write tries to block the attempt; if that fails too, the lock simply stays held.

**Recovery** of interrupted work runs on schedule, before every real-provider request, and before refusing a request for lack of budget:

| Expired attempt | Meaning | Action |
|---|---|---|
| `reserved` | Never sent | Release the reservation |
| `sent`, real provider | Outcome never recorded | In one transaction: move to `unresolved`, charge the reserved amount **provisionally**, block real requests and free the execution lock |
| `sent`, fake provider | Test attempt | Settle at zero |

A late reply to an `unresolved` attempt records the reported cost and corrects the spent amount once. It
does not clear the block; only an administrator does.

This design is not proven until concurrency and interruption tests pass, including a dropped database
connection (WordPress can reconnect silently, which would end the transaction).

**Time budget.** One request has 22 seconds, model listing and fallbacks included, to stay under a
30-second host limit. Each call is given the time left (less 2 seconds to record the outcome), which is
also what the lock deadline counts from. A call is not started with less than 5 seconds. Listing models is
held to 5 seconds. DNS lookup and other plugins' hooks are outside these limits.

## Errors, retries and fallback

| Class | Retry same model | Fall back |
|---|---|---|
| Sign-in or setup | No | Yes, and notify administrator |
| Invalid request | No | No |
| Capability not supported | No | Yes |
| Rate limited | Yes, later | Yes |
| Provider quota used up | No | Yes |
| Network or provider down | Yes, twice with growing delay | Yes |
| Timeout | Text: once. Media: no | Text only |
| Content refused by provider | No | No |
| Output not in the expected format | Once | Yes |
| Our budget or rate limit | No | No |
| Unknown | No | No |

A timed-out request may still be billed, so it keeps its reserved cost and is flagged. A network
failure that cannot be clearly classified is treated the same way. A rate-limit reply (HTTP 429) is also
treated as possibly billed, unless documented evidence for that provider shows otherwise. Through the AI
Client, a rate limit and a used-up quota cannot be told apart and are handled as rate limited.
Interactive requests never wait long; background jobs reschedule instead of sleeping.
Recorded may-have-been-billed errors do not block by themselves, and an ambiguous error is never treated
as free.
A repeatedly failing provider is skipped for a few minutes.

## Logging and secrets
Requests are recorded without prompt or output text. Secret redaction and troubleshooting capture follow
[Architecture §9](../architecture.md#9-logging-secrets-and-privacy).

**Other plugins can see AI Client traffic.** WordPress announces each AI Client request through public
actions that carry the messages, and afterwards the result. Any active plugin can read them, and ours
cannot prevent it. We never describe AI Client prompts or results as private from other code on the
site. We do not subscribe to these actions or store their content.

**Warning before submission.** Before a user's content is first sent through the AI Client, they see a
clear warning, in their language, and acknowledge it:

> Other active plugins on this site can read what you send through the WordPress AI Client and what
> the AI returns. This plugin cannot keep that content confidential from plugins that have the same
> WordPress access. Do not submit anything you would not want them to see.

- The gateway refuses the request until the current version of the warning is acknowledged, so no route
  or screen can skip it.
- Every screen that accepts content for the AI Client also shows the warning next to the input.
- A changed warning has a new version and must be acknowledged again.
- Acknowledgement is per user and per (adapter, provider). `GET /ai/disclosure` lists the warning of each
  provider named in the policy, with its revision, without calling any provider; `POST /ai/disclosure/acknowledge` names the one accepted and the revision shown. The
  single AI Client acknowledgement stored before this still counts.

## User journeys
1. Administrator connects a provider in Settings → Connectors, returns, refreshes models, and runs a test request.
2. Administrator sets a global model, overrides one task, adds a fallback and a monthly budget.
3. An editor's request is refused because the budget is used up; the message says why and who can change it.
4. Administrator reviews cost by studio, task, model and user.

## Acceptance criteria
- A key never appears in our settings, tables, logs, REST responses or page source.
- A provider with a missing connector or key, or an unsupported one, is disabled with the reason shown.
- No code of ours reads a connector's option, environment variable or constant, or calls a private function.
- If either the site or the user reservation fails, both counters are unchanged and nothing is sent.
- A process stopped before or after sending is recovered as described, and never settled twice.
- Capture is off after installation and turns itself off after its window.
- Policy precedence selects the expected model in every combination.
- With the primary provider failing as "down", the fallback answers and both attempts are recorded.
- Twenty parallel requests never reserve more than the budget.
- A refused content request is not sent to another provider.
- After any over-reservation or unrecorded billing outcome, no real-provider request is sent until an
  administrator has resolved every such attempt, even with budget remaining. The fake provider still works.
- Never more than one real request is in flight. A killed process or a failed write never lets another
  start before the attempt is settled or resolved. No file is used for this.
- No content is submitted to the AI Client for a user who has not been shown and acknowledged the warning.
- Removing all providers leaves the site working, with a clear setup message.
- Screens work in Persian right-to-left.

## Implementation tests (not yet proven)
Each must pass in the first code. A failure is reported to the Product Owner, not worked around silently.
- Selecting an exact model and reading token use through the AI Client.
- How much error detail core returns (rate limit and quota may be hard to tell apart).
- AI calls inside background jobs with no signed-in user, including other plugins' AI permission filters.
- A provider built for the AI Client appearing on the Connectors screen and receiving its key from WordPress.
- Long-running media work through such a provider.
- Budget reservation under parallel load, interruption and a dropped database connection.
