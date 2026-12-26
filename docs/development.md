# Development

Development tools only. The shipped plugin (`plugin/`) has no Composer dependencies.

## Checks
| Command | Needs |
|---|---|
| `composer install` | PHP 8.2 or newer |
| `composer phpcs`, `composer phpstan` | the installed tools |
| `composer deps` | PHP only |
| `composer test:unit` | no WordPress |
| `WP_CORE_DIR=<dir> composer test:integration` | a WordPress copy and a **disposable** database |
| `tools/activation-smoke.sh <wordpress dir> supported` or `unsupported` | a disposable database |
| `tools/verify-gates.sh` | proves each gate fails on bad input |

Database settings come from `AIW_TEST_DB_HOST`, `AIW_TEST_DB_NAME`, `AIW_TEST_DB_USER` and
`AIW_TEST_DB_PASSWORD`. The tests drop tables, so never point them at real data. Do not run them as root.
One test creates and drops the database user `aiw_limited`, so the test database account needs that right.

To test beside WooCommerce, fetch a copy with `tools/fetch-woocommerce.sh <version> <dir>`. Set
`AIW_SMOKE_WOOCOMMERCE_DIR` for the activation test, or copy it into the test site's plugins folder and set
`AIW_WOOCOMMERCE_DIR` for the integration suite. Bundled third-party code is in `plugin/libraries/`.

`tools/fetch-wordpress.sh <version|latest> <dir>` downloads WordPress. The locked test suite matches
WordPress 7.0; for a newer WordPress, require the matching `wp-phpunit/wp-phpunit` version first.

Claude Code can send read-only reviews to Google Antigravity: see [tools/agy](../tools/agy/README.md).

## Code layout and naming
- Code in one component may use only `Aiw\Contracts\*`, a module's own `Contracts`, and itself. The kernel
  (`plugin/src/Kernel.php`) is the one place that wires implementations together.
- The WordPress AI Client may be referenced only under `Gateway/Adapters/WpAiClient/`.
- `composer deps` checks both. It reads class names in source, so it supports review and is not a security
  boundary.
- Names follow the WordPress standard (snake_case) except the contracts in `plugin/src/Contracts/`,
  whose camelCase names come from the blueprint.

### Coding standard exceptions
Nothing is disabled in `phpcs.xml` for naming or escaping. Each exception is written in the file that needs it:

| Check | Scope | Why |
|---|---|---|
| `...ValidVariableName.VariableNotSnakeCase` | Single lines in contract files, each ending in `phpcs:ignore` | camelCase parameter and field names |
| `...ValidFunctionName.MethodNameInvalid` | The same, on camelCase method declarations | camelCase method names |
| `...EscapeOutput.ExceptionNotEscaped` | 4 single `throw` lines in `ServiceContainer.php` | The message is not output, and holds a class name from code |

A new line that needs one adds its own `phpcs:ignore` naming that one check. Do not use `phpcs:disable` in
plugin code. `tools/verify-gates.sh` refuses it, and shows that an unrelated bad name added to a file with
exceptions is still rejected.

## Continuous integration
Every pull request runs standards, static analysis, unit tests on PHP 8.2 to 8.5, activation tests, and an
integration set covering each PHP, WordPress and database version at least once. Add the `full-matrix`
label (then push or re-add it) for all 24 combinations.

## Writing tests that need real tables
Extend `RealTablesTestCase`. WordPress' own test case makes tables temporary and rolls each test back,
which hides them from other connections.
