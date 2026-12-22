# AI Control Center

The **AI Gateway** is a core service. The AI Control Center is its management module and is always on.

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
- **WordPress AI Client adapter (primary).** For providers installed as WordPress AI provider add-ons. It must select one exact model, because a "preference" can silently switch model and break policy and cost figures (to be proven, see below). The model in the response is recorded.
- **Direct adapters** for what core does not cover, such as some video or regional services. Add-ons register them through `aiw_register_provider_adapters`.
- **OpenAI-compatible adapter** with an administrator-set endpoint, so users can choose a service available in their country. Nothing is hard-coded to one.

## Credentials
WordPress Connectors is the **only** way a credential is stored and retrieved ([ADR-009](../decisions.md)).

- We create no key field, option, constant, table or file for credentials.
- Providers handled by the AI Client: WordPress passes the key itself; our code never reads it.
- Direct adapters register a connector and obtain the key only from the source that connector
  declares (WordPress's environment variable, constant or Connectors setting), in WordPress's order.
  The key is used for the call and not copied or cached.
- If a required connector is missing, not registered or has no key, the provider is **disabled**.
  It is left out of model selection, and the screen says why and links to Settings → Connectors.
  There is no other place to enter a key.
- A custom endpoint address is an ordinary setting and may not contain a username, password or key.
- Direct adapters support single API-key sign-in only in V1.
- Known limit of Connectors: keys saved in the database are not encrypted and other plugins can read
  them. The screens recommend the environment variable or constant that Connectors supports.

## Model registry and discovery
Each entry has: provider and model id, adapter, capabilities, size limits, price with unit,
currency and date, status (active, deprecated, disabled) and source.

Three sources, later ones winning: what the adapter reports, a price and capability list shipped
with the plugin, and administrator changes. Core's capability checks make no paid calls; results
are cached and can be refreshed.

## Task-based selection
- A policy holds a primary model, ordered fallbacks, parameters and a maximum cost per request.
- Order of precedence: task, studio, global, then automatic (first configured model with the capability, in the administrator's provider order).
- A fallback must have the same capability and is used only if the policy allows it.

## Usage and cost
- Cost = units × the price in force at the time; the price is copied into the record so history never changes.
- Units: input and output tokens, images, seconds or characters.
- Figures are estimates, not the provider's invoice. Unknown price is shown as unknown, not zero.
- Only this plugin's requests are counted. Other plugins using the same key are not.

## Limits
- Monthly site budget, daily per-user budget, maximum per request, requests per minute per user.
- Budget is reserved for the worst case before the call and settled after it, using one atomic database update so parallel jobs cannot overspend the reservation. Where site and user budgets both apply, a failed second reservation releases the first.
- Warning at 80%; hard stop at 100% unless an administrator raises the limit.
- While a budget is active, models without a known price are blocked unless explicitly allowed.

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

A timed-out request may still be billed, so it keeps its reserved cost and is flagged.
Interactive requests never wait long; background jobs reschedule instead of sleeping.
A repeatedly failing provider is skipped for a few minutes.

## Logging and secrets
Requests are recorded without prompt or output text. Secret redaction and troubleshooting capture follow
[Architecture §9](../architecture.md#9-logging-secrets-and-privacy).

## User journeys
1. Administrator connects a provider in Settings → Connectors, returns, refreshes models, and runs a test request.
2. Administrator sets a global model, overrides one task, adds a fallback and a monthly budget.
3. An editor's request is refused because the budget is used up; the message says why and who can change it.
4. Administrator reviews cost by studio, task, model and user.

## Acceptance criteria
- A key never appears in our settings, tables, logs, REST responses or page source.
- A provider with a missing connector or key is disabled, with the reason shown.
- Capture is off after installation and turns itself off after its window.
- Policy precedence selects the expected model in every combination.
- With the primary provider failing as "down", the fallback answers and both attempts are recorded.
- Twenty parallel requests never reserve more than the budget.
- A refused content request is not sent to another provider.
- Removing all providers leaves the site working, with a clear setup message.
- Screens work in Persian right-to-left.

## Implementation tests (not yet proven)
Each must pass in the first code. A failure is reported to the Product Owner, not worked around silently.
- Selecting an exact model and reading token use through the AI Client.
- How much error detail core returns (rate limit and quota may be hard to tell apart).
- AI calls inside background jobs with no signed-in user, including other plugins' AI permission filters.
- A custom connector appearing on the Connectors screen and accepting a key.
- A direct adapter reading that key; core documents no function that returns it.
