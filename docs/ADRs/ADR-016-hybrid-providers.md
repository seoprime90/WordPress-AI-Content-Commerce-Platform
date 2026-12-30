# ADR-016: Hybrid provider architecture

**Status:** Proposed. The Product Owner approved the direction (hybrid providers) on 30 December 2026;
this text awaits their approval. Not part of Milestone 1; nothing here is implemented.
Related: [ADR-009 revision](ADR-009-credential-management.md),
[AI Control Center](../studios/ai-control-center.md).

## Decision

Three kinds of adapter implement the existing `ProviderAdapter` contract. Only the Gateway calls them.

| Adapter | Reaches | Endpoint | Credential |
|---|---|---|---|
| `ai-client` (exists, primary) | Providers installed as WordPress AI Client add-ons | The add-on's | WordPress Connectors |
| `openai-compatible` | Any number of administrator-defined endpoints | Configured per provider | `CredentialVault` |
| Native, one id per integration | A provider whose API needs its own code | Fixed in code | `CredentialVault` |

A native adapter is written only when neither of the first two can do the job.

## Responsibilities

| Part | Owns | Today |
|---|---|---|
| `AiGateway` | Permission, task, policy, warning, reservation, lock, call, settlement, record | `Gateway/Pipeline` |
| `ProviderRegistry` | Configured provider instances (data) | New; AI Client providers stay in the SDK's registry |
| `ProviderAdapter` | Translating one request into one provider call and its result | `AdapterRegistry` holds the code |
| `ModelRegistry` | Which models exist per adapter and provider | `ProviderAdapter::models()` and `ModelResolver::catalogue()` |
| `CapabilityResolver` | Whether a model can do a task; unknown means no | The check in `ModelResolver` |
| `PriceRegistry` | Price per model, with date | `aiw_ai_prices` and `ModelResolver` |
| `CredentialVault` | Secrets for our own adapters | New ([ADR-009](ADR-009-credential-management.md)) |

These are responsibilities, not a demand for new classes: one is split out when a second use needs it.

An adapter does **not** decide policy, budget, retries or fallback, and never retries, follows a
redirect or calls a second model on its own.

## Multiple OpenAI-compatible providers

A provider is `slug`, label, base URL, credential reference and enabled flag, one set per site.

- The slug is permanent and never reused; a provider with history is disabled, not deleted.
- The base URL's **origin cannot be changed**. A different origin is a new provider with its own
  secret and prices.
- The base URL is HTTPS on port 443 or 8080, with no user information (name or password), query or
  fragment. Its host is neither the `home_url()` nor the `site_url()` host, compared without case or
  trailing dot (core allows the site's own host even on a private address).
- Saving it needs `aiw_manage_ai` and is audited.

**Models** are entered by the administrator: exact id, capabilities and maximum output tokens. Prices
live only in the existing `aiw_ai_prices`, not in the provider registry. We do not trust or call a discovery endpoint in the first version. The same model name at two providers
is two models.

**Identity** is the existing triple (`adapter`, `provider`, `model`), for example
(`openai-compatible`, `acme`, `acme-large`). Policy, prices and the ledger already use it. A different
model name returned by the server is noted, never adopted.

**Price and estimate.** USD per million input and output tokens with a date, as today. The estimate
formula, unknown-usage rule and over-reservation lock are unchanged. A model of **our own adapters is
refused without a price**, including a malformed price entry, whatever `allow_unknown_price` says. The
Gateway enforces this before reserving; the setting is unchanged for the AI Client. Prices do not model cached tokens, per-request fees or other surcharges, so figures
remain estimates, and a server that ignores the output limit triggers the over-reservation lock.

`isConfigured()` and `models()` read local data and the credential status only. They make no request.

## Transport for our own adapters

- `wp_safe_remote_post()` with `redirection` 0, certificate checks on (not configurable), the
  Gateway's timeout and a response size limit.
- 401 and 403 bodies are dropped and the exact secret is removed from other provider text
  ([ADR-009](ADR-009-credential-management.md#redaction-and-audit)).
- The vault is asked for the secret with the URL's origin, immediately before sending.
- Errors map to the existing [error classes](../studios/ai-control-center.md#errors-retries-and-fallback):
  429, timeouts and unclear failures may have been billed. Provider error text is truncated and redacted.
- Missing or all-zero usage is unknown and settles at the reservation.
- Private and local addresses are refused by WordPress, so a self-hosted model on the same network is
  unsupported. We add no filter to allow it.

Limits: core's check resolves the host before the request and tests IPv4 only, so DNS rebinding and a
host with a private IPv6 address are not fully excluded. Endpoints are trusted administrator input;
other plugins can read or change our requests through the HTTP API hooks.

## Gateway enforcement

Every request that can cost money, from a Studio, module, job or route, goes through `AiGateway::run()`.
Policy, reservation, the one-request execution lock (D10), usage, settlement, spending lock and audit
apply to all three adapter kinds unchanged. Our adapters return `incursCost() === true`.

**Current gaps.** These must be closed before any Studio module or direct adapter ships:

1. `AdapterRegistry`, whose adapters can `execute()`, is in the service container. Modules receive the
   container in `register()` and `boot()`, and `Kernel::container()` is public. No module calls an
   adapter today. Keep the executing registry private to the kernel and Gateway and expose only a
   read-only model catalogue. A future third-party registration hook is add-only and gets no
   `CredentialReader`.
2. Extend the static dependency rule: outbound network calls (`wp_remote_*`, `wp_safe_remote_*`,
   `WP_Http`, `WpOrg\Requests`, `curl_*`, `fsockopen`, `stream_socket_client`) only under
   `Gateway/Adapters/`; `CredentialReader` only there and `CredentialAdmin` only in management routes
   (apart from the vault itself and the kernel); no `connectors_ai_*` access anywhere.
3. The warning is one global text and acknowledgement about the AI Client; `disclosureId()` takes no
   model and the Gateway ignores its value. Direct providers need a warning per (adapter, provider) that
   names the endpoint: `ProviderAdapter`, `Disclosure`, the Gateway, the `/ai/disclosure` routes and the
   privacy handler all change.
4. The Gateway's 30-second timeout is private and the AI Client adapter repeats the number. Pass it to
   adapters, so a call cannot outlast the execution lock's deadline.
5. `ModelInfo` has no maximum output tokens and nothing enforces one per model.

Separately, the provider's returned model name is not recorded today. That is its own implementation
task ([FU-2](../implementation/PROD-003-task-plan.md#follow-up-tasks-not-scheduled)); the model-identity
rule above depends on it. Gap 1 and gap 2 are
[FU-1](../implementation/PROD-003-task-plan.md#follow-up-tasks-not-scheduled).

These guard our code. Third-party PHP on the site can always bypass the Gateway; no design prevents it.

## Consequences
More choice without depending on add-ons. We take on transport, error mapping and secret handling per
direct adapter. Streaming, embeddings, media and asynchronous work are not decided here (D7, ADR-019).
