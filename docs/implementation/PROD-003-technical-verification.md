# PROD-003: WordPress AI Client verification

- **Source-read baseline:** 22 December 2026 (core images **7.0.4** / SDK **1.3.1**, **7.2.0** / SDK **1.5.1**); supplemented 28 December 2026 for cache and Connectors details.
- **Executed proofs (AIW-701):** 28 December 2026 via `tests/integration/AiClientProofTest.php` with fake providers (`FakeAiClientProvider`, `PaidCheckFakeAiClientProvider`) and `pre_http_request` HTTP interception (zero live provider calls, fake keys only) on **WordPress 7.0** (PHP AI Client SDK **1.3.1**) and **WordPress 7.2** (`latest`, SDK **1.5.1**), PHP 8.2.

| Status | Meaning |
|---|---|
| **Confirmed** | Proven by automated execution on WordPress 7.0 (SDK 1.3.1) and 7.2 (SDK 1.5.1) |
| **Refuted** | Disproven or qualified by automated execution (see details) |
| **Source** | Read in core/SDK source only; not executed directly |
| **Experiment** | Must still be proven by running against real provider plugins (AIW-803) |
| **Unsupported** | No supported public way was found; do not assume it |

Source paths are relative to `wp-includes/`. `SDK` means `php-ai-client/src/`.

## AIW-701 executed experiments

All 10 test methods in `Aiw\Tests\Integration\AiClientProofTest` passed on both **WordPress 7.0 (SDK 1.3.1)** and **WordPress 7.2 (SDK 1.5.1)**.

| # | Experiment | Verdict | Evidence (test method; WP / SDK) | Finding |
|---|---|---|---|---|
| E1 | Provider registration & availability | **CONFIRMED** | `test_provider_registration_and_availability`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | `registerProvider()` exposes id/class; `isProviderConfigured()` returns `false` on 401 and `true` on 200; `listModelMetadata()` caches in `WP_AI_Client_Cache` within the same cache lifetime |
| E2 | Exact model selection (no candidate search or fallback) | **CONFIRMED** | `test_exact_model_selection_skips_candidate_search_and_fallback`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | `using_model( $model )` sends only the requested model and never falls back on error. `using_model_preference()` silently falls back to the first compatible model. Caveat: `using_model()->generate_text_result()` does not re-check metadata options; call `using_model()->is_supported_for_text_generation()` first (0 HTTP) |
| E3 | Connectors credential routing & plugin readability | **CONFIRMED** | `test_connectors_credential_routing_and_readability`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | Provider registered before `init` 15 gets an `ai_provider` connector (`connectors_ai_{id}_api_key`, `{ID}_API_KEY`). DB key is handed off at `init` 20 into `Authorization: Bearer`; env var takes precedence in SDK registration. `wp_get_connector()` never exposes the secret; HTTP REST `/wp/v2/settings` masks via `rest_post_dispatch` (internal `rest_do_request()` does not). Plugin PHP *can* read raw keys via `get_option()` or `ProviderRegistry::getProviderRequestAuthentication()->getApiKey()` (forbidden by policy) |
| E4 | Result, reported model & token usage (including absent usage) | **CONFIRMED** | `test_result_and_token_usage_present_absent_and_thoughts`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | Returns `GenerativeAiResult` with text, id and `TokenUsage`. When `usage` is absent, `AbstractOpenAiCompatibleTextGenerationModel` returns `TokenUsage(0, 0, 0, null)` (not `null`). `getModelMetadata()->getId()` returns the requested model while response `model` is placed in `getAdditionalData()['model']`. Base class leaves `getThoughtTokens()` as `null` even if `reasoning_tokens` is present, though `TokenUsage` preserves it when a provider sets it |
| E5 | Error information per failure class | **CONFIRMED** | `test_error_information_per_failure_class`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | 429 rate limit and 429 quota both return `prompt_client_error` (429) with no `Retry-After` or headers; 400/401/403 return `prompt_client_error` with HTTP status; 500/503 return `prompt_upstream_server_error` (no headers); timeout and DNS/connect both return `prompt_network_error` (503, message text is the only distinction); malformed 200 (`ResponseException`) returns `prompt_builder_error` (500); empty prompt returns `prompt_invalid_argument` (400, 0 HTTP); `wp_ai_client_prevent_prompt` / `wp_supports_ai=false` return `prompt_prevented` (503, 0 HTTP). PHP `\Error` escapes on WP 7.0 and is caught as `prompt_builder_error` on WP 7.2 |
| E6 | Request timeout | **CONFIRMED** | `test_request_timeout_default_filter_and_per_request_override`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | Default 30.0 s, `wp_ai_client_default_request_timeout` filter (12.5 s) and per-request `using_request_options()` (7.0 s) each reach `wp_safe_remote_request` `$args['timeout']` when the provider attaches `$this->getRequestOptions()` |
| E7 | Call with no signed-in user | **CONFIRMED** | `test_generation_succeeds_with_no_signed_in_user`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | Succeeds with `get_current_user_id() === 0`; another plugin's `wp_ai_client_prevent_prompt` can block it (`prompt_prevented`, 0 HTTP) |
| E8 | Before / after events and payload | **CONFIRMED** | `test_before_and_after_events_carry_prompt_and_result`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | Public `wp_ai_client_before_generate_result` fires before HTTP and carries messages, capability and model (including `getConfig()->getSystemInstruction()`); `wp_ai_client_after_generate_result` fires only on success and also carries `GenerativeAiResult` and usage |
| E9 | Exactly one HTTP call per generation | **CONFIRMED** (generation) / **REFUTED** (cold-cache `getProviderModel()`) | `test_exactly_one_http_call_per_generation_and_no_retries`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | `using_model( $model )->generate_text_result()` makes exactly 1 HTTP `POST` and 0 retries on 429/503/network. **Refuted for end-to-end call count on cold object cache:** `WP_AI_Client_Cache` uses `wp_cache_*` (non-persistent without Redis/Memcached), so `getProviderModel()` triggers a `GET /models` request whenever object cache is cold, and throws SDK exceptions directly (not `WP_Error`) if `GET /models` fails |
| E10 | No hidden paid availability check | **CONFIRMED** (`using_model()`) / **REFUTED** (unscoped paths) | `test_no_hidden_paid_availability_check_with_exact_model`; WP 7.0 (1.3.1) & 7.2 (1.5.1) | `using_model( $model )->is_supported_for_text_generation()` (0 HTTP) and `->generate_text_result()` (1 `POST` to target) never invoke any provider's availability check. **Confirmed hazard:** `isProviderConfigured()`, `findModelsMetadataForSupport()`, `using_model_preference()` and unscoped `is_supported_for_text_generation()` invoke `GenerateTextApiBasedProviderAvailability`, sending a paid 1-token `POST /chat/completions` |

## Public surface we rely on

| Capability | Status | Finding | Reference |
|---|---|---|---|
| Entry point | Confirmed | `wp_ai_client_prompt()` returns a builder; snake_case calls forward to the SDK; generate methods return `WP_Error` on `Exception` (7.0) or `Throwable` (7.2) | `ai-client.php`; E5 |
| Provider registration | Confirmed | `AiClient::defaultRegistry()->registerProvider( $class )`; must happen before `init` 15 for Connectors auto-discovery | `SDK Providers/ProviderRegistry.php`; E1, E3 |
| Provider discovery | Confirmed | `getRegisteredProviderIds()`, `isProviderConfigured()`, `findModelsMetadataForSupport()` (last two trigger provider availability checks) | same file; E1, E10 |
| Model listing | Confirmed | `modelMetadataDirectory()->listModelMetadata()`; API-based directories fetch over HTTP and cache for 24 h in `WP_AI_Client_Cache` (`wp_cache_*`, per-request only without a persistent object cache) | `SDK Providers/ApiBasedImplementation/AbstractApiBasedModelMetadataDirectory.php`, `ai-client/adapters/class-wp-ai-client-cache.php`; E1, E9 |
| Exact model | Confirmed | `using_model( $model )` with `$model = registry->getProviderModel( $provider, $id )` skips candidate search and fallback; does not re-validate metadata options at generation time | `SDK Builders/PromptBuilder.php` (7.0), `SDK Providers/ModelResolver.php` (7.2); E2 |
| Model preference | Confirmed | `using_model_preference()` searches all providers and falls back to the first compatible model. **Do not use** | same; E2 |
| Request | Confirmed (text, system, max tokens, temperature, JSON schema); Source (files, other modalities) | Text, system instruction, max tokens, temperature and JSON schema verified in outgoing POST body | `SDK Builders/PromptBuilder.php`; E4 |
| Result | Confirmed | `GenerativeAiResult`: candidates, `toText()`, `getId()`, `getTokenUsage()`, provider/model metadata, `getAdditionalData()` | `SDK Results/DTO/GenerativeAiResult.php`; E4 |
| Token usage | Confirmed (fake); Experiment (AIW-803) | Prompt, completion, total and optional thought tokens. OpenAI-compatible base class returns **0/0/0** when usage is absent and leaves `thoughtTokens` `null` | `SDK Results/DTO/TokenUsage.php`, `AbstractOpenAiCompatibleTextGenerationModel.php`; E4 |
| Reported model | Confirmed | `getModelMetadata()->getId()` returns the **requested** model; OpenAI-compatible response `model` is in `getAdditionalData()['model']` | same; E4 |
| Timeout | Confirmed | Default 30 s; filter `wp_ai_client_default_request_timeout`; per-request `using_request_options()` | builder constructor; E6 |
| Transport | Confirmed (1 POST, 0 retries); Source (private IP refusal) | One `wp_safe_remote_request` per generation; no SDK retry or `Retry-After` handling | `ai-client/adapters/class-wp-ai-client-http-client.php`; E5, E9 |
| Blocking AI | Confirmed | `wp_supports_ai()`, `WP_AI_SUPPORT` (source) and `wp_ai_client_prevent_prompt` stop prompts (`prompt_prevented`, 503) before HTTP | `ai-client.php`, builder; E5, E7 |
| Who may call | Confirmed | PHP builder checks no user capability. **Our gateway must** | builder; E7 |
| Background use | Confirmed | Works with user id 0 (`! is_user_logged_in()`). Another plugin's prevent filter may block it | builder; E7 |
| Events | Confirmed | Public `wp_ai_client_before_generate_result` (messages, system instruction via model config, capability) and `_after_generate_result` (plus full result and usage; omitted on error) | `ai-client/adapters/class-wp-ai-client-event-dispatcher.php`, `SDK Events/`; E8 |

## Error information

Confirmed by execution in `test_error_information_per_failure_class` on WP 7.0 and 7.2 (except `prompt_token_limit_reached`, source-read only because `AbstractOpenAiCompatibleTextGenerationModel` does not throw it).

| `WP_Error` code | Raised for | What is missing / caveats |
|---|---|---|
| `prompt_client_error` (status = HTTP code) | 4xx from the provider (400, 401, 403, 404, 429) | Headers (`Retry-After` lost); rate limit and quota exhaustion are both 429 |
| `prompt_upstream_server_error` (status = HTTP code) | 5xx (500, 503) | Headers (`Retry-After` lost) |
| `prompt_network_error` (503) | Transport failure, including timeouts and DNS/connect | Only distinguishable via error message text (`timed out` vs `Could not resolve host` / `Failed to connect`) |
| `prompt_token_limit_reached` (400) | `TokenLimitReachedException` (Source only) | Not thrown by OpenAI-compatible base class; providers may return 400 or `finish_reason=length` instead |
| `prompt_invalid_argument` (400) | Bad input (e.g. empty prompt) or no matching model | The two share one code |
| `prompt_prevented` (503) | `wp_supports_ai()` false or `wp_ai_client_prevent_prompt` true | 0 HTTP calls |
| `prompt_builder_error` (500) | Malformed response (`ResponseException`), unsupported capability (`RuntimeException`), or other caught exceptions (and PHP `Error` on WP 7.2+) | On WP 7.0, PHP `\Error` escapes uncaught |

## Credentials

| Topic | Status | Finding | Reference |
|---|---|---|---|
| Key handoff to AI providers | Confirmed | Provider registered before `init` 15 gets a connector automatically. Env var / constant resolved by SDK on `registerProvider()`; DB option (`connectors_ai_{id}_api_key`) passed at `init` 20 | `connectors.php`; E3 |
| Provider authentication | Source | SDK defines API key auth only; 7.2 connectors add application passwords which AI Client does not use | `SDK Providers/Http/Enums/RequestAuthenticationMethod.php`, `connectors.php` |
| Connector metadata & REST masking | Confirmed | `wp_get_connector()` returns source names only, never the secret. HTTP REST `/wp/v2/settings` masks keys via `rest_post_dispatch`; internal `rest_do_request()` bypasses `rest_post_dispatch` | `connectors.php`; E3 |
| Retrieving a key in our code | **Unsupported** | No documented function for feature plugins | `connectors.php` |
| Direct PHP read (`get_option` / SDK accessor) | **Confirmed; Do not use** | Both `get_option( setting_name )` (DB keys) and `ProviderRegistry::getProviderRequestAuthentication()->getApiKey()` (DB and env keys) return the raw key in PHP. Deliberately excluded by policy | `ProviderRegistry.php`, `ApiKeyRequestAuthentication.php`; E3 |

## Checks for the hybrid design (30 December 2026)
Source read of WordPress 7.0 and 7.2 (latest), for the [ADR-009 revision](../ADRs/ADR-009-credential-management.md)
and [ADR-016](../ADRs/ADR-016-hybrid-providers.md). Line-level behaviour of 7.2 was read unless stated.

| Finding | Reference |
|---|---|
| Connector API keys resolve as environment (non-empty), constant, then database; the source function is private | `connectors.php`, `_wp_connectors_get_api_key_source` (7.0 and 7.2) |
| WordPress loads `sodium_compat` when `sodium_crypto_box` is missing, so `function_exists` does not prove native sodium | `compat.php` |
| `wp_salt()` can use values stored as site options | `pluggable.php` |
| `wp_safe_remote_request` resolves with `gethostbyname` (IPv4), refuses private ranges except the site's own host, allows ports 80, 443, 8080; filters can widen both | `http.php`, `wp_http_validate_url` |
| `http_request_args`, `pre_http_request` and `http_api_debug` receive request arguments, including headers | `class-wp-http.php` |

Executed: a native XChaCha20-Poly1305 round trip and changed-context rejection on PHP 8.2.37
(libsodium 1.0.18 and 1.0.22) in containers without network.

## Source-read only / not executed in AIW-701
- **Official third-party provider plugins** (Anthropic, Google, OpenAI): not installed or inspected. Their actual availability check class, custom HTTP retries, usage/thought-token parsing, `createRequest()` timeout forwarding, and live error text remain **Experiment (AIW-803)**.
- **Real network / private-IP blocking:** `wp_safe_remote_request` private-IP rejection and live TLS/socket timeouts were not exercised over real sockets (all HTTP intercepted via `pre_http_request`).
- **Unsupported / unavailable capabilities (Source only):** asynchronous media operations (no public builder method), provider idempotency keys, pre-call token counting, provider price data, streaming.

## What AIW-803 showed (31 December 2026)

One text request to Narra Router (`gpt-6-luna-free`) through the third-party add-on "AI Provider for OpenAI
Compatible Servers" 1.1.0 succeeded and settled, as reported by the Product Owner
([report](milestone-1-report.md#6-real-provider-verification-aiw-803)). It did not exercise the official
provider plugins, their availability checks or retries, error replies, or thought tokens: those remain
**Experiment**. Found while preparing it: that add-on raises the request timeout to 120 seconds, so the
adapter now holds requests made under the execution lock to 30 seconds with no redirects.

## Limitations for the planned adapter
1. **Non-persistent object cache (`wp_cache_*`) on shared hosting:** Without Redis/Memcached, `WP_AI_Client_Cache` is request-scoped. Calling `getProviderModel()` on an API-based provider will trigger an extra `GET /models` per PHP request (unless the provider caches models statically or overrides `createModelMetadataForExplicitModelIds()` on WP 7.2 / SDK 1.5+). That `GET /models` also throws raw SDK exceptions (`ClientException`, `ServerException`, `NetworkException`, `InvalidArgumentException`) instead of returning `WP_Error`, and does not inherit the builder's `using_request_options()` timeout.
2. **Paid availability checks:** Calling `isProviderConfigured()` or any unscoped `PromptBuilder` method (`is_supported_*()`, `findModelsMetadataForSupport()`, `using_model_preference()`) can trigger a paid 1-token `POST /chat/completions` on providers using `GenerateTextApiBasedProviderAvailability`.
3. **No `Retry-After`, no 429 disambiguation, no structured timeout code:** Headers are dropped by `ClientException` / `ServerException`; 429 rate-limit and quota are indistinguishable; timeout and DNS/connect share `prompt_network_error` (503).
4. **Silent zero usage:** `AbstractOpenAiCompatibleTextGenerationModel` returns `TokenUsage(0, 0, 0, null)` when `usage` is omitted, so zero usage cannot be distinguished from a missing usage payload.
5. **Unchecked metadata on `using_model()`:** `using_model( $model )->generate_text_result()` skips `ModelRequirements::areMetBy()` and sends the request even if the model metadata lacks an option (such as JSON schema).
6. **WP 7.0 `Throwable` gap:** WP 7.0 catches `Exception` only; PHP `\Error` escapes `WP_AI_Client_Prompt_Builder`.
7. **Public event exposure:** Prompts, system instructions (via `$event->getModel()->getConfig()->getSystemInstruction()`), and full results are broadcast on public `wp_ai_client_*` actions to all active plugins.
8. **Timeout forwarding depends on provider:** `using_request_options()` only reaches WordPress HTTP if the provider's `createRequest()` passes `$this->getRequestOptions()`.

## Recommendation for AIW-702
Proceed with the WordPress AI Client adapter on both WordPress 7.0 and 7.2 with these binding implementation rules:
1. **Always use exact model selection (`getProviderModel()` + `using_model()`):** Never call `using_model_preference()`, `findModelsMetadataForSupport()`, or unscoped `is_supported_*()`. Before calling `generate_text_result()`, call `->using_model( $model )->is_supported_for_text_generation()` (0 HTTP) and throw `ProviderError( ErrorClass::CapabilityNotSupported, false, ... )` on `false`.
2. **Wrap both `getProviderModel()` and builder calls in `try { ... } catch ( Throwable )`:** Map raw SDK exceptions (`ClientException`, `ServerException`, `NetworkException`, `ResponseException`, `InvalidArgumentException`, `TokenLimitReachedException`) identically to `WP_Error` codes, and catch `\Error` on WP 7.0.
3. **Guard `isConfigured()` and `models()` against paid checks and cold caches:** Never run `isProviderConfigured()` during page render or outside explicit configuration/locked paths (F17). Persist a transient/option snapshot of discovered models and availability status (TTL-bounded, refreshed explicitly or under lock) so normal requests do not re-probe providers; accept that `getProviderModel()` on shared hosting without persistent object cache may still perform one `GET /models` before the single generation `POST`.
4. **Normalize usage and reported model defensively:** Map `TokenUsage(0, 0, 0)` (all-zero counts) to `null` in `ProviderResult::$usage` so the gateway settles at the estimated reservation. Pass `$result->getTokenUsage()->getThoughtTokens() ?? 0` only when `<= $outputTokens`. Set `ProviderResult::$reportedModel` from `$result->getAdditionalData()['model']` when it is a non-empty string, falling back to `$result->getModelMetadata()->getId()`.
5. **Error mapping & billing flags:** Map 401/403 and `prompt_prevented` -> `SignIn` (`mayHaveBeenBilled: false`); 429 -> `RateLimited` (`mayHaveBeenBilled: true`); other 4xx / `prompt_invalid_argument` / `prompt_token_limit_reached` -> `InvalidRequest` (`false`); 5xx -> `ProviderDown` (`true`); `prompt_network_error` with DNS/connect message (`Could not resolve`, `Failed to connect`, `Connection refused`) -> `Network` (`false`), all other `prompt_network_error` -> `Timeout` (`true`); `ResponseException` -> `BadOutput` (`true`); anything else -> `Unknown` (`true`). Redact all error messages through `Redactor`.
6. **Respect credential and event boundaries:** Never call `get_option( 'connectors_ai_*' )`, `getProviderRequestAuthentication()`, or `getApiKey()`. Do not subscribe to or store anything from `wp_ai_client_before_generate_result` / `_after_generate_result`. Note in user-facing disclosure that system instructions as well as prompts and results are visible to other plugins on those hooks.

## Differences from the PROD-002 text and their resolution
V1 to V4 were decided by the Product Owner on 22 December 2026 (D8) and applied to
[AI Control Center](../studios/ai-control-center.md). V5 is still open.

| # | PROD-002 text | Finding | Resolution | Status |
|---|---|---|---|---|
| V1 | "Core's capability checks make no paid calls" | **Confirmed (E10):** `isProviderConfigured()` / unscoped checks invoke `GenerateTextApiBasedProviderAvailability` (1-token `POST`); `using_model()` avoids it | Checks may contact the provider; never during page rendering; cached; record which real providers do a paid check (AIW-803) | Approved |
| V2 | Error table separates "rate limited" from "quota used up" | **Confirmed (E5):** Through the AI Client both are `prompt_client_error` (429) with no headers | Treat as rate limited, and as **possibly billed** unless documented provider evidence shows otherwise | Approved with this correction |
| V3 | Timeout and network are separate | **Confirmed (E5):** Core reports one code (`prompt_network_error`, 503) | Classify as network only when message shows DNS/connect failure; treat timeout and unclear network failure as possibly billed | Approved |
| V4 | The model "in the response" is recorded | **Confirmed (E4):** `getModelMetadata()` returns requested model; response `model` is in `additionalData['model']` | Record requested model; capture `additionalData['model']` when different | Approved |
| V5 | Media V1 includes short video; async adapters need credentials | Source only: no async path through AI Client; direct keyed adapters unsupported | Decide before the Media stage (D7) | Open |

## Other primary references
[Action Scheduler usage](https://actionscheduler.org/usage/) ·
[WordPress 7.0 server compatibility](https://make.wordpress.org/hosting/handbook/compatibility/version/7-0/) ·
[Personal data exporter](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/) ·
[REST endpoints](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/)
