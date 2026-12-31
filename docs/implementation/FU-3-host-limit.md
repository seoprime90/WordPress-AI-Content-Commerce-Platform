# FU-3: AI requests under a 30-second host limit

Task AIW2-104. Run on 31 December 2026 with `tools/host-limit/run.sh <work dir>`.

## Set-up
Disposable containers on an internal Docker network (nothing can reach outside): nginx, PHP-FPM 8.2 with
`request_terminate_timeout = 30` and `memory_limit = 128M`, WordPress 7.0, MariaDB 11.4, WP-Cron, no
persistent object cache, and a local fake provider that delays its model list or its reply. No real
provider, key or money. A control request sleeping 35 s was killed by the host (HTTP 502).

## Result
24 of 24 cases passed: a test request over REST and a gateway call from WP-Cron, each with and without a
fallback model.

| Fake provider | Ledger | REST reply | REST time |
|---|---|---|---|
| Replies in 5 s | settled, succeeded | 200 | 5 s |
| Replies in 25 or 40 s | settled, failed, timeout | the plugin's own 502 | 19 s |
| Lists models in 2 s, replies in 5 s | settled, succeeded | 200 | 7 s |
| Lists models in 25 or 40 s | nothing reserved | 409, no model | 5 s |

No case left a reserved, sent, unresolved or blocking attempt or a held lock, and none needed an
administrator. A timed-out call did not try the fallback: too little time was left.

## Supported limits
- A host or proxy wall-clock limit of **30 seconds or more**. Lower limits are not supported.
- A model must reply within about **20 seconds**. A slower one fails, and its reserved cost is recorded
  because the provider may have billed it.
- A provider must list its models within **5 seconds** (all providers together), or its models are
  unavailable until the list is read again (5 minutes).

## Not covered
- DNS lookup, slow database or third-party hooks, which these limits do not bound.
- A real provider's reply times: none were recorded in AIW-803.
- PHP 8.4 and 8.5, MySQL, Apache and LiteSpeed under this limit.
