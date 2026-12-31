# AIW-803: manual test with a real provider

**Run and reported as passed on 31 December 2026.** The Product Owner marked AIW-803 Done on attestation,
without the recorded evidence described below ([milestone report](milestone-1-report.md#6-real-provider-verification-aiw-803)).
The procedure and its evidence rule stand for repeat runs.

Run by the **Product Owner** on a disposable site. It sends one paid request. AIW-803 is Done only after
the [evidence](#13-evidence-to-send-back) is reviewed.

## What is already proven, and what is not

| Proven by automated tests (fake provider, no network) | Only this run can show |
|---|---|
| Gates refuse before anything is reserved or sent | The real provider plugin works with the adapter |
| Money is reserved and the lock held before the provider is called | Real token counts and model ids come back |
| Settlement, idempotency, failure handling, recovery, erasure | Live timeouts and error texts |
| Prompt, answer and key are not in the plugin's tables | The same, with a real key and the real plugin's own logging |
| | Whether saving or validating the key is itself billed |

See `tests/integration/EndToEndTest.php` for the automated scenario. The commands of steps 1 and 4 to 11
were also rehearsed on 29 December 2026 on a disposable WordPress 7.0 with the repository's fake
provider. Steps 2, 3 and 12, and everything about a real provider, have **not** been executed.

**Stop and report** at the first result that differs from "Expect". Do not send the request a second
time, and do not raise a limit to get past a refusal.

## Running it against Narra Router (OpenAI-compatible)

The official provider plugins fix their own endpoint, so a custom base URL uses the WordPress.org add-on
[AI Provider for OpenAI Compatible Servers](https://wordpress.org/plugins/ai-provider-for-openai-compatible-servers/)
1.1.0. It is a third-party plugin that sits in the request path and can read the key, its endpoint is a
setting any administrator can change, and it lifts WordPress's unsafe-address check for that endpoint. This
is for the disposable AIW-803 site only, not a supported way to run a site. The platform uses its existing
`ai-client` adapter; no `CredentialVault` is involved.

**Still do from steps 1 and 3:** give the provider account a small hard spending limit or prepaid balance
(the plugin's budget does not limit it), and note its usage figure before you start.

**The rest of steps 1 to 3 is replaced** by one command, run in your own terminal (needs Docker), from a checkout of `main`:

```bash
tools/aiw803-site.sh
```

After building the site it asks for the key at a hidden prompt and gives it to the web server process as
`OPENAI_COMPATIBLE_SERVERS_API_KEY`, so WordPress never stores it. **Do not type the key into Settings →
Connectors**, which would store it unencrypted in the database. Anyone who controls Docker on this machine
can still read it while the container runs. Use a new key; never one that has appeared in a chat.

Then follow steps 4 to 11 inside the container. In step 4, run the lines the script printed **instead of**
the `SITE=`, `WP_USER=` and `read ... WP_APP` lines. In step 11, run this before the `grep` commands, to
show the database holds no key either:

```bash
wp option list --search='connectors_*' --format=json >> /tmp/aiw803-dump.txt
```

Use these values:

| Step | Value |
|---|---|
| 6 | `PROVIDER=openai-compatible-servers`, `MODEL=gpt-6-luna-free` |
| 6 | `IN=50000`, `OUT=133334`, `DATE` = the day you check the price |
| 8 | `provider` is `openai-compatible-servers` |

**Price.** The provider charges in Rupiah: on 31 December 2026 its catalogue listed `gpt-6-luna-free` at
IDR 750 input and IDR 2,000 output per million tokens. The values above are those divided by 15,000 IDR per
US dollar, a deliberately low rate so the platform never counts less than the real cost. In micro-dollars:
`IDR price × 1,000,000 ÷ 15,000`, rounded up. Check both
[the catalogue](https://router.bynara.id/pricing) and the rate on the day. The other two models
(`lfm3-1.7b`, `glm-5.3-flash-free`) spend output tokens on reasoning and may return no text within 256.

**One result to expect as possible.** If the provider adds its own hidden instructions, the reported input
tokens can cost more than the reservation. The platform then warns and locks real requests. That is the
safeguard working: stop and report it.

**Step 12:** `exit` the container, run `tools/aiw803-site.sh down` on your machine, revoke the key at the
provider and note its final usage.

## 1. Prerequisites

- A new WordPress 7.0+ test site with PHP 8.2+, holding no real data and no plugins except those below.
- No web server, PHP-FPM or proxy limit under 90 seconds on a request: one provider call may wait 30
  seconds, and a request cut off mid-call locks real AI requests (see FU-3 in the task plan).
- HTTPS, or `define( 'WP_ENVIRONMENT_TYPE', 'local' );` in `wp-config.php` (needed for application passwords).
- Permalinks other than "Plain" (**Settings → Permalinks**).
- In `wp-config.php`: `define( 'WP_DEBUG', true ); define( 'WP_DEBUG_LOG', true ); define( 'WP_DEBUG_DISPLAY', false );`
- A terminal with `bash`, `curl`, `git`, and WP-CLI running **on the test site** (run `wp` commands from its folder).
- A **new API key made only for this test**, on a provider account with a small hard spending limit or
  prepaid balance. The plugin's budget does not limit the provider account.
- From the provider's price page: one small text model, its input and output price, and today's date.
  Prefer a model that does not spend output tokens on reasoning, because the test allows 256.

Build and install the plugin (from the repository, on `main`):

```bash
git archive --format=zip --prefix=aiw-platform/ -o /tmp/aiw-platform.zip HEAD:plugin
wp plugin install /tmp/aiw-platform.zip --activate
```

**Expect:** activation without errors. **Failure:** a requirements notice or a PHP error.

## 2. Install the provider plugin

Install **one** of the plugins published by WordPress.org:

```bash
wp plugin install ai-provider-for-openai --activate     # or -anthropic, or -google
```

**Expect:** the provider appears under **Settings → Connectors**. **Failure:** no entry there.

## 3. Add the credential

Note the provider's usage figure first. Then enter the key **only** in **Settings → Connectors**.
Never put it in a shell command, a file in the repository, or a chat.

**Expect:** the connector shows as connected and the key is masked.
**Check:** the provider's usage page. Write down any request or charge that saving the key caused.
**Failure:** the key is rejected, or shown in full after reload.

## 4. Connect the terminal to the REST API

Create an application password for your administrator (**Users → Profile → Application Passwords**), then:

```bash
SITE=https://your-test-site.example      # no trailing slash
WP_USER=admin                            # your administrator login
read -rsp 'Application password: ' WP_APP; echo

# The password goes to curl on stdin, so it stays out of the process list and shell history.
aiw() {  # aiw METHOD /path [JSON]
  printf 'user = "%s:%s"\n' "$WP_USER" "$WP_APP" |
    curl -sS -K - -X "$1" ${3:+-H 'Content-Type: application/json' --data "$3"} \
      -w '\nHTTP %{http_code}\n' "$SITE/wp-json/aiw/v1$2"
}

aiw GET /status
```

**Expect:** HTTP 200; `schema.core` and `schema.gateway` are `ready`; `spending_lock.held` is false and
`blocking` is empty; `providers[0].id` is `ai-client`.
**Failure:** 401 (check HTTPS or local environment type, and the password); a schema that is not `ready`;
`database.warning` not null (note it and continue only on a disposable site).

## 5. Set a small budget

$0.10 for the month, the same per user per day, 2 requests per minute. All four fields are required.

```bash
# Since AIW2-202 each PUT below also needs "version", as returned by GET on the same path.
aiw PUT /ai/budgets '{"site_monthly_micros":100000,"user_daily_micros":100000,"user_requests_per_minute":2,"allow_unknown_price":false}'
```

**Expect:** HTTP 200, `configured` true, `current.spent_micros` 0. Money is in millionths of a US dollar.
**Failure:** anything else. Do not continue without a saved budget.

## 6. Choose the model and give it a price

```bash
aiw GET /ai/models
```

**Expect:** HTTP 200 with models of your provider (`adapter` is `ai-client`). Listing models is not a
generation request. **Failure:** an empty list: check the connector, run `wp transient delete aiw_ai_models`
(the list is cached), and try again.

Set the ids exactly as listed. Prices are **micro-dollars per million tokens**: $0.15 is `150000`.

```bash
PROVIDER=openai          # "provider" from the list
MODEL=change-me          # "model" from the list
IN=0; OUT=0              # your two prices
DATE=2026-12-29          # date you read them

aiw PUT /ai/prices "{\"prices\":[{\"adapter\":\"ai-client\",\"provider\":\"$PROVIDER\",\"model\":\"$MODEL\",\"input\":$IN,\"output\":$OUT,\"date\":\"$DATE\"}]}"
aiw PUT /ai/policy "{\"global\":{\"models\":[{\"adapter\":\"ai-client\",\"provider\":\"$PROVIDER\",\"model\":\"$MODEL\"}],\"max_cost_micros\":20000}}"
aiw GET /ai/models
```

**Expect:** both `PUT`s return 200 and the chosen model now shows your price.
**Failure:** `price` null, or a price of 0 that the provider does not actually charge.
One model and no fallback means at most one generation request.

## 7. Read and acknowledge the warning

```bash
aiw GET /ai/disclosure
```

Read `text`. **Expect:** `acknowledged` false. Then:

```bash
aiw POST /ai/disclosure/acknowledge
```

**Expect:** HTTP 200, `acknowledged` true. **Failure:** still false.

## 8. Send one request

`AIW803` is a marker you will search for later. **Run this once.**

```bash
aiw POST /ai/test-requests '{"input":"Reply with exactly: AIW803 ok","idempotency_key":"manual-803-1"}'
```

**Expect:** HTTP 200.

| Field | Value |
|---|---|
| `output` | text containing `AIW803 ok` or close to it |
| `provider`, `model` | the ones you set |
| `usage` | input and output tokens above 0 |
| `cost_source` | `reported` |
| `cost_micros` | above 0, at most 20000 |
| `attempts` | 1 |
| `warnings` | empty |

**Failure** (record the whole reply, do not resend):

| Reply | Meaning |
|---|---|
| `aiw_busy` | Another request holds the lock; this one was not sent. Check step 10, then report before resending |
| `aiw_budget`, `aiw_budget_required` | Refused before sending. The estimate does not fit: use a cheaper model, keep the limits |
| `aiw_no_policy`, `aiw_no_model`, `aiw_disclosure_required` | Refused before sending: recheck steps 6 and 7 |
| `aiw_provider`, `aiw_internal`, timeout | The request **may have been billed**. Run steps 10 and 11 anyway |
| `cost_source` = `estimated` | A token count was missing (`usage` null, or one side 0): at least the reservation was charged |
| A warning, or later `aiw_spending_lock` | The cost went over the reservation or was not recorded |

## 9. Check usage

```bash
aiw GET '/ai/requests?per_page=5'
aiw GET /ai/budgets
```

**Expect:** exactly one request, task `core.test`, your user, the same `cost_micros` and tokens; no prompt
or answer text. `current.spent_micros` equals that cost and `reserved_micros` is 0.
Compare the tokens and cost with the provider's usage page (it may lag).
**Failure:** two rows, or a difference you cannot explain by rounding or your price entry.

## 10. Check the ledger

```bash
P=$(wp db prefix)
wp db query "SELECT id,state,outcome,reserved_micros,cost_micros,cost_source,input_tokens,output_tokens,blocking FROM ${P}aiw_ai_requests"
wp db query "SELECT scope_type,period_key,spent_micros,reserved_micros,request_count,holder_attempt_id FROM ${P}aiw_ai_counters"
```

**Expect:** one row, `settled`, `succeeded`, `reserved_micros` at least `cost_micros`, `blocking` 0.
Site and user rows: `spent_micros` = cost, `reserved_micros` 0. Lock row: `holder_attempt_id` 0.
`aiw GET /status` shows `held` false and `blocking` empty.
**Failure:** `sent` or `unresolved`, a non-zero reservation or holder, or `blocking` 1. Leave the site as
it is and report; resolving a block is `POST /ai/reconciliations/{id}/resolve`.

## 11. Check for leaks

Collect everything the plugin stored and logged. This leaves out the connector's own option, which
WordPress stores the key in.

```bash
P=$(wp db prefix)
{
  for t in jobs audit_log diagnostic_log ai_requests ai_counters; do wp db query "SELECT * FROM ${P}aiw_$t"; done
  wp option list --search='*aiw_*' --format=json
  aiw GET /status; aiw GET '/ai/requests?per_page=5'; aiw GET /ai/models; aiw GET /ai/policy
  cat "$(wp eval 'echo WP_CONTENT_DIR;')/debug.log" 2>/dev/null
} > /tmp/aiw803-dump.txt

read -rsp 'Provider API key (not shown, not saved): ' KEY; echo
grep -c -F -f <(printf '%s\n' "$KEY") /tmp/aiw803-dump.txt     # Expect 0
unset KEY
grep -n 'AIW803' /tmp/aiw803-dump.txt                          # Expect no output
grep -n 'AI request completed' /tmp/aiw803-dump.txt            # Expect one diagnostic record
grep -o 'ai_[a-z_]*ed' /tmp/aiw803-dump.txt | sort -u          # Expect policy, prices, budgets, disclosure
```

Then check WordPress's own settings route, where a connector key must be empty or masked:

```bash
printf 'user = "%s:%s"\n' "$WP_USER" "$WP_APP" | curl -sS -K - "$SITE/wp-json/wp/v2/settings" | grep -o '"connectors_[a-z0-9_]*":"[^"]*"'
```

**Failure:** a key count above 0, or the marker anywhere. Delete the dump, revoke the key, and report
**where** it appeared, without copying the secret or the text.

## 12. Clean up

1. Remove the key in **Settings → Connectors**.
2. **Revoke the key at the provider** and check the final usage there.
3. Revoke the application password, then `unset WP_APP`.
4. `rm /tmp/aiw803-dump.txt /tmp/aiw-platform.zip`
5. Destroy the test site and its database. Deactivating or deleting the plugin keeps its data by default.

## 13. Evidence to send back

Send text or screenshots **with no key or password in them**:

- Date, WordPress and PHP version, provider plugin and version, model, repository commit.
- Replies from steps 8 and 9, and the two query results from step 10.
- The results of the four `grep` commands in step 11.
- Requests and cost shown by the provider, including any from saving the key.
- Anything that differed from "Expect".
