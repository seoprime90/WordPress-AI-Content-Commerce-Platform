# PROD-003: WordPress AI Client verification

Checked 22 December 2026 by reading the core source in the official WordPress Docker images,
versions **7.0.4** (baseline, AI Client library 1.3.1) and **7.2.0** (library 1.5.1). Nothing was run.

| Status | Meaning |
|---|---|
| **Source** | Present in core code in both versions |
| **Experiment** | Code suggests it, but it must be proven by running it (task IDs in the [task plan](PROD-003-task-plan.md)) |
| **Unsupported** | No supported public way was found; do not assume it |

Source paths are relative to `wp-includes/`. `SDK` means `php-ai-client/src/`.

## Public surface we rely on

| Capability | Status | Finding | Reference |
|---|---|---|---|
| Entry point | Source | `wp_ai_client_prompt()` returns a builder; snake_case calls are forwarded to the SDK; generate methods return `WP_Error` on failure | `ai-client.php`; [core announcement](https://make.wordpress.org/core/2026/03/24/introducing-the-ai-client-in-wordpress-7-0/); [builder reference](https://developer.wordpress.org/reference/classes/wp_ai_client_prompt_builder/) |
| Provider registration | Source | `AiClient::defaultRegistry()->registerProvider( $class )`; the class implements `ProviderInterface` | `SDK Providers/ProviderRegistry.php` `registerProvider`; [reference](https://developer.wordpress.org/?p=181422) |
| Provider discovery | Source | `getRegisteredProviderIds()`, `isProviderConfigured()`, `findModelsMetadataForSupport()` | same file |
| Model listing | Source | Each provider exposes `modelMetadataDirectory()->listModelMetadata()`; API-based providers fetch the list over HTTP and cache it for 24 hours when a cache is set | `SDK Providers/ApiBasedImplementation/AbstractApiBasedModelMetadataDirectory.php` |
| Exact model | Source; Experiment (AIW-701) | `using_model( $model )` with `$model = registry->getProviderModel( $provider, $id )` skips candidate search and fallback | `SDK Builders/PromptBuilder.php` (7.0), `SDK Providers/ModelResolver.php` (7.2); [usingModel](https://developer.wordpress.org/reference/classes/wordpress-aiclient-builders-promptbuilder/usingmodel/) |
| Model preference | Source | `using_model_preference()` falls back to the first compatible model when none match. **Not used by the gateway** | same |
| Request | Source | Text and files, system instruction, max tokens, temperature, JSON schema, output modality | `SDK Builders/PromptBuilder.php` |
| Result | Source | `GenerativeAiResult`: candidates, `getTokenUsage()`, provider and model metadata | `SDK Results/DTO/GenerativeAiResult.php` |
| Token usage | Source; Experiment (AIW-701, AIW-803) | Prompt, completion, total and optional thought tokens (thought tokens are part of completion). The OpenAI-compatible base class reports **zeros** when the response has no usage | `SDK Results/DTO/TokenUsage.php`, `SDK Providers/OpenAiCompatibleImplementation/AbstractOpenAiCompatibleTextGenerationModel.php` |
| Reported model | Source | That base class returns the **requested** model's metadata, not a model name from the response | same |
| Timeout | Source | Default 30 s; filter `wp_ai_client_default_request_timeout`; per request `using_request_options()` | builder constructor; [hook](https://developer.wordpress.org/reference/hooks/wp_ai_client_default_request_timeout/) |
| Transport | Source | One `wp_safe_remote_request` per call. No retry and no `Retry-After` handling was found in the SDK. Private network addresses are refused | `ai-client/adapters/class-wp-ai-client-http-client.php` |
| Blocking AI | Source | `wp_supports_ai()`, the `WP_AI_SUPPORT` constant and filter `wp_ai_client_prevent_prompt` can stop any prompt (`prompt_prevented`, 503) | `ai-client.php`, builder |
| Who may call | Source | The PHP builder checks no user capability. **Our gateway must** | builder; [announcement](https://make.wordpress.org/core/2026/03/24/introducing-the-ai-client-in-wordpress-7-0/) |
| Background use | Source; Experiment (AIW-701) | No signed-in user is required by the builder. Another plugin's prevent filter may require one | builder |
| Events | Source; Experiment (AIW-701) | Before and after events are forwarded as public `wp_ai_client_*` actions. Both carry the **messages**; the after event also carries the **result** | `ai-client/adapters/class-wp-ai-client-event-dispatcher.php`, `SDK Events/` |

## Error information

| `WP_Error` code | Raised for | What is missing |
|---|---|---|
| `prompt_client_error` (status = HTTP code) | 4xx from the provider | Headers, so no `Retry-After`; rate limit and used-up quota are both 429 |
| `prompt_upstream_server_error` | 5xx | Headers |
| `prompt_network_error` (503) | Transport failure, including timeouts | No reliable way to tell a timeout from a refused connection except the message text |
| `prompt_token_limit_reached` | Token limit | |
| `prompt_invalid_argument` | Bad input, or no model meets the requirements | The two share one code |
| `prompt_builder_error` | Anything else | |

Source: `exception_to_wp_error` in `ai-client/class-wp-ai-client-prompt-builder.php` (7.0) and
`ai-client/class-wp-ai-client-builder.php` (7.2). The 7.0 wrapper catches `Exception` only, so PHP
errors can escape it; 7.2 catches `Throwable`.

## Credentials

| Topic | Status | Finding | Reference |
|---|---|---|---|
| Key handoff to AI providers | Source | A provider registered with the SDK gets a connector automatically. Core passes the key: environment variable or constant through the SDK, database value at `init` priority 20 | `connectors.php` `_wp_connectors_init`, `_wp_connectors_pass_default_keys_to_ai_client`; [Connectors](https://make.wordpress.org/core/2026/03/18/introducing-the-connectors-api-in-wordpress-7-0/) |
| Provider authentication | Source | The SDK defines only API keys; AI provider connectors are created as API key or none. 7.2 connectors add application passwords, which the AI Client does not use | `SDK Providers/Http/Enums/RequestAuthenticationMethod.php`, `connectors.php` |
| Connector metadata | Source | `wp_get_connector()` returns names of the sources, never the secret | [reference](https://developer.wordpress.org/reference/functions/wp_get_connector/) |
| Retrieving a key in our code | **Unsupported** | No documented function. The username-and-password resolver (7.1+) is marked private | [reference](https://developer.wordpress.org/reference/functions/wp_connectors_get_application_password_credentials/) |
| SDK key accessor | **Do not use** | The SDK's `getProviderRequestAuthentication()` and `getApiKey()` are public PHP methods, so code *can* read a configured key. They serve the provider layer and are not a documented way for feature plugins to obtain keys | `SDK Providers/ProviderRegistry.php`, `SDK Providers/Http/DTO/ApiKeyRequestAuthentication.php` |

The last row refines the PROD-002 statement that no supported way exists: the conclusion stands, but
a technical route is visible and is deliberately excluded.

## Provider plugin requirements
A provider must be an AI Client provider: metadata (id, name, authentication method), availability
check, model directory, and models implementing a generation interface. Text and image have
OpenAI-compatible base classes; speech and video have interfaces only. Official provider plugins
(Anthropic, Google, OpenAI) are separate installs. **Their code was not inspected**, so their usage
reporting, availability check and error text are Experiment (AIW-803).

## Not available or not proven
- **Asynchronous media.** The SDK declares "operation" interfaces for long jobs, but no public builder
  method starts or polls one. Generation is a single blocking call.
- **Idempotency keys** to the provider: none found. A retried call can be billed twice.
- **Token counting before a call:** none found. Cost must be estimated.
- **Price data:** none. We supply prices.
- **Streaming:** not in the WordPress builder.

## Differences from the PROD-002 text and their resolution
V1 to V4 were decided by the Product Owner on 22 December 2026 (D8) and applied to
[AI Control Center](../studios/ai-control-center.md). V5 is still open.

| # | PROD-002 text | Finding | Resolution | Status |
|---|---|---|---|---|
| V1 | "Core's capability checks make no paid calls" | A check can call the provider's model list, and the SDK includes an availability class that sends a **paid** one-token request | Checks may contact the provider; never during page rendering; cached; record which providers do a paid check (AIW-803) | Approved |
| V2 | Error table separates "rate limited" from "quota used up" | Through the AI Client both are 429 | Treat as rate limited, and as **possibly billed** unless documented provider evidence shows otherwise | Approved with this correction |
| V3 | Timeout and network are separate | Core reports one code | Classify as timeout only when the message shows it; treat every unclear network failure as possibly billed | Approved |
| V4 | The model "in the response" is recorded | It is normally the requested model | Record the requested model; note any different name returned | Approved |
| V5 | Media V1 includes short video; async adapters need credentials | No async path through the AI Client, and direct keyed adapters are unsupported | Decide before the Media stage (D7) | Open |

## Other primary references
[Action Scheduler usage](https://actionscheduler.org/usage/) ·
[WordPress 7.0 server compatibility](https://make.wordpress.org/hosting/handbook/compatibility/version/7-0/) ·
[Personal data exporter](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/) ·
[REST endpoints](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/)
