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
- The base URL is HTTPS on port 443 or 8080, with no user name, query or fragment, and is not the
  site's own host (core would allow that even on a private address).
- Saving it needs `aiw_manage_ai` and is audited.

**Models** are entered by the administrator: exact id, capabilities, maximum output tokens and price.
We do not trust or call a discovery endpoint in the first version. The same model name at two providers
is two models.

**Identity** is the existing triple (`adapter`, `provider`, `model`), for example
(`openai-compatible`, `acme`, `acme-large`). Policy, prices and the ledger already use it. A different
model name returned by the server is recorded, never adopted.

**Price and estimate.** USD per million input and output tokens with a date, as today. The estimate
formula, unknown-usage rule and over-reservation lock are unchanged. A model of **our own adapters is
not offered without a price** (stricter than the gateway's `allow_unknown_price`, which is unchanged
for the AI Client). Prices do not model cached tokens, per-request fees or other surcharges, so figures
remain estimates, and a server that ignores the output limit triggers the over-reservation lock.

`isConfigured()` and `models()` read local data and the credential status only. They make no request.

## Transport for our own adapters

- `wp_safe_remote_post()` with `redirection` 0, certificate checks on (not configurable), the
  Gateway's timeout and a response size limit.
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

**Current gap.** `Module::register()` receives the service container, which holds `AdapterRegistry`.
A module could call `execute()` directly. No module does, but before any Studio module or direct
adapter ships:

1. Modules must not be able to reach an adapter that can execute (for example, give them a read-only
   model catalogue).
2. A static rule allows outbound HTTP calls only under `Gateway/Adapters/`, as the AI Client is already
   limited to its adapter.
3. Each adapter's warning is checked by its own `disclosureId`. Today there is one AI Client text; a
   direct adapter needs one that names the endpoint and says other plugins can read the traffic.

These guard our code. Third-party PHP on the site can always bypass the Gateway; no design prevents it.

## Consequences
More choice without depending on add-ons. We take on transport, error mapping and secret handling per
direct adapter. Streaming, embeddings, media and asynchronous work are not decided here (D7, ADR-019).
