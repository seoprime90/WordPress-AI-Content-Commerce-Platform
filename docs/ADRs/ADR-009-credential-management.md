# ADR-009 (revision 2): Hybrid credential management

**Status:** Proposed. The Product Owner approved the direction (hybrid credential management) on
30 December 2026; this text awaits their approval. Until then the approved ADR-009 stays in force:
WordPress Connectors is the only credential mechanism and no code of ours obtains a key.
Related: [ADR-016](ADR-016-hybrid-providers.md). Nothing here is implemented.

## Decision

There are two credential paths. They never read each other.

| Path | Used by | Who resolves the secret | Our code sees it |
|---|---|---|---|
| WordPress Connectors | WordPress AI Client adapter | WordPress: environment, constant, then database | Never |
| `CredentialVault` | Our own HTTP adapters ([ADR-016](ADR-016-hybrid-providers.md)) | Us: environment, constant, then our encrypted record | Only at send time |

**Connectors path, unchanged.** We never read `connectors_ai_*` options, `{ID}_API_KEY` values or the
SDK's authentication objects, and call no private function. A key saved on the Connectors screen is
stored **unencrypted** by WordPress. The encryption and fail-closed rules below cannot apply to it,
and screens say so and recommend an environment variable or constant.

**Vault path.** The vault never obtains a secret from Connectors. A provider with both kinds of
integration is configured twice, deliberately.

## Credential references and server configuration

A provider configuration holds a **reference**, never a secret. A reference matches
`^[a-z][a-z0-9_]{0,31}$` and does not end in `_origin`. It maps to fixed names, so a reference can
never name an arbitrary variable such as a database password:

| Name (`REF` = reference in capitals) | Holds |
|---|---|
| `AIW_CREDENTIAL_REF` | The secret, as an environment variable or a constant |
| `AIW_CREDENTIAL_REF_ORIGIN` | The one origin it may be sent to, for example `https://api.example.com`, from the same source |
| `AIW_VAULT_KEY` | Encryption key for database records: base64 of 32 random bytes |
| `AIW_VAULT_KEY_PREVIOUS` | The old encryption key, only during key rotation |

The vault key names use a different prefix on purpose: no reference can resolve to them.

**Every secret is bound to an origin.** Its one canonical form is `https://host:port`: lower-case ASCII
(punycode) host without a trailing dot, port always written, and no user information, path, query or
fragment. Both sides are converted to this form and compared as whole strings; a value that cannot be
converted is invalid. The vault releases a secret only for its origin. Without this, anyone who can change a provider's endpoint in the database or the admin
screens could have the key sent to their own server.

## Source precedence

The first source that **exists** wins. A source that exists but is unusable fails; the vault does not
continue to the next one.

1. Environment variable (`getenv()` returns a value, even an empty one).
2. Constant (`defined()`).
3. Encrypted database record.
4. Otherwise: missing.

An empty value, a constant that is not a string, a missing or different origin, or a value with control
characters is unusable. This is stricter than core, which skips an empty variable. Status shows the
active source and whether a stored record is being ignored.

`AIW_VAULT_KEY` and `AIW_VAULT_KEY_PREVIOUS` each follow the same order (environment, then constant).
Both values are decoded with strict base64 (`base64_decode( $value, true )`) and must give exactly
32 bytes. The previous key **only decrypts** records that carry its key id, both at send time and during
re-encryption. If it is set but empty or malformed it is not used, records that need it fail, and status
reports it.

**Multisite:** the vault refuses every operation on a multisite installation, including server
variables, until multisite is designed.

## Contract

Framework-independent, in `Aiw\Contracts\Credentials`. Design, not code.

```php
enum CredentialSource { case Environment; case Constant; case Database; }
enum CredentialState {
    case Available; case Missing; case Invalid; case OriginMismatch;
    case KeyMissing; case CryptoUnavailable; case DecryptFailed; case Unsupported; // multisite
}
final class CredentialStatus { /* ref, state, ?source, bool storedRecordIgnored, ?keyId, ?updatedAt. No secret. */ }

interface CredentialReader {                       // direct adapters only
    public function status(string $ref, string $origin): CredentialStatus;
    /** Passes the secret to $use, whose parameter is #[\SensitiveParameter]. @throws CredentialUnavailable */
    public function withSecret(string $ref, string $origin, Closure $use): mixed;
}
interface CredentialAdmin {                        // management routes only; write-only
    public function store(string $ref, string $origin, #[\SensitiveParameter] string $secret, int $actorId): void;
    public function delete(string $ref, int $actorId): void;
    public function reencrypt(int $actorId): int;
}
interface CredentialCipher {
    public function seal(#[\SensitiveParameter] string $secret, string $context): string;
    public function open(string $record, string $context): string; // throws on any failure
}
```

- There is no method that returns a stored secret to a screen, route or export.
- `CredentialReader` is **not** bound in the service container. The kernel passes it to the adapters'
  constructors, so a module cannot ask the container for it.
- A secret lives in a local variable for one request. Adapters do not keep, cache or log it. Every
  parameter that receives plaintext is `#[\SensitiveParameter]`, so stack traces hide it, and the vault
  wipes its own variable with `sodium_memzero()` in `finally` (best effort).
- A write route takes the secret from the JSON body only, refuses it in the query string (which web
  servers log) and answers with `Cache-Control: no-store`. The current route helper reads either, so
  this needs its own check.
- A secret is at most 4096 bytes and has no control characters (no header injection).

## Encrypted database records

Optional. Storing one needs a configured `AIW_VAULT_KEY`, `aiw_manage_ai`, and an explicit
confirmation of this warning, which is audited:

> A key saved here is encrypted, but any plugin or PHP code on this site can still obtain it.
> A server environment variable is safer. Keep the encryption key outside the database.

| Item | Choice |
|---|---|
| Algorithm | XChaCha20-Poly1305 (IETF), authenticated, from the **native** `sodium` extension |
| Nonce | 24 random bytes per write (`random_bytes`) |
| Record | `aiw1.<key id>.<nonce>.<ciphertext>`: key id as below, the other two in strictly decoded base64. `aiw1` fixes the format and algorithm |
| Key id | `sodium_crypto_generichash('aiw-vault-key-id', $key, 16)`, 16 bytes (the function's minimum), as lower-case hex grouped 8-4-4-4-12; tells which key sealed a record. The same text is used in the record, the context and audit. The grouping is required: the redactor masks a plain 32-character run |
| Authenticated context | `aiw1`, key id, site id, reference and canonical origin, in that order, joined with `\n` (none can contain it) |
| Storage | Non-autoloaded option `aiw_vault_cred_<ref>` holding `record`, `origin` and `updated_at`; not a registered setting, never in REST. Uninstall removes the prefix |
| Writes | Re-encryption covers every record, ignored ones included, and replaces a value only if it is unchanged since it was read, so a concurrent replace or delete wins |

**Fail closed.** No database secret is stored or used when native sodium is unavailable
(`extension_loaded('sodium')` and `function_exists()` for the exact AEAD and hash functions, which an old
libsodium may lack, and each must be internal (`ReflectionFunction::isInternal()`), so a
`sodium_compat` polyfill from WordPress or another plugin does not count), the vault key is
absent or not exactly 32 bytes, the record format or key id is unknown, or authentication fails. There
is no plaintext fallback and no other cipher. The vault never derives its key from `wp_salt()`, because
WordPress can keep salts in the database.

A native round trip, including rejection of a changed context, ran on PHP 8.2.37 (libsodium 1.0.18
and 1.0.22) on 30 December 2026. Other supported PHP versions and hosts are an implementation
prerequisite.

## Rotation and deletion

| Action | How |
|---|---|
| Rotate a secret | Store the new value, or change the server variable. Revoke the old one at the provider |
| Rotate the vault key | Set the new `AIW_VAULT_KEY` and the old as `_PREVIOUS`; run re-encryption (all records or a reported list of failures); then remove `_PREVIOUS` |
| Lose the vault key | Records are unrecoverable: delete them and enter the secrets again |
| Delete | Removes the record. It cannot remove a server variable, revoke the key at the provider or clean backups; screens say so |
| Change a provider's origin | Not possible in place ([ADR-016](ADR-016-hybrid-providers.md)); the secret is entered for the new provider |
| Uninstall with data removal | Deletes all records. Deactivation keeps them |

## Redaction and audit

- Secrets are never passed to the logger, audit log, events, job arguments, errors or REST responses.
  The redactor is a second line only: it cannot recognise every key format.
- Audit: stored, replaced, deleted and re-encrypted, with actor, `ref`, origin and `key_id`.
  Failed resolution goes to diagnostics with `ref` and state. No secret, ciphertext, fragment or hash
  of a secret. (Field names containing "credential" are masked by the redactor, so use `ref`.)
- Management responses carry `CredentialStatus` only.
- A provider can echo a key in an error. Adapters drop 401 and 403 bodies for a fixed message and remove
  the exact secret from any other provider text before it leaves `withSecret()`.

## Threat model

| Attacker | Environment or constant secret | Vault database record | Connectors database key |
|---|---|---|---|
| Reads the database only (dump, backup, read-only injection) | Not exposed | Not exposed while the vault key is outside the database | **Exposed** |
| Writes the database (see below) | Not redirectable; origin is on the server | Cannot be redirected to another origin. Can delete it, or replay an older record for the same origin | **Exposed** |
| Administrator account without file or plugin access | Not readable, not redirectable | Not readable, not redirectable. Can replace or delete it | We add no read path; core's masking applies |
| Either of those spending money | Can use the provider within budgets, and can raise budgets if they hold `aiw_manage_ai` | | |
| Malicious plugin or PHP code (includes an administrator who can install one) | **Exposed** | **Exposed** | **Exposed** |
| Compromised host, `wp-config.php` or process environment | **Exposed** | **Exposed** | **Exposed** |

Someone who can write the database can make themselves administrator. Unless file modification is
disabled (`DISALLOW_FILE_MODS`), that leads to running PHP, so the two protective cells in that row then
do not hold.

Not protected, stated plainly: other code in the same PHP process can call `getenv()`, read constants,
use our classes, or watch outgoing headers through `http_request_args` and `http_api_debug`; debugging
plugins may record them. Diagnostics pages such as `phpinfo()` can show environment variables. PHP
memory cannot be reliably wiped.

**Multisite and future tenants.** Server variables are shared by every site on the host, so any site
administrator could spend them; multisite is outside V1 ([ADR-002](../decisions.md)) and the vault refuses
it. This design does not provide tenant isolation: the contracts take no tenant parameter and there is
one vault key. A multi-tenant product needs a tenant or scope in the credential and provider contracts,
per-tenant keys and another secret source, which is a breaking change and not only a new backend.

## Implementation prerequisites

1. Extension and round-trip check across the CI matrix and a representative shared host.
2. Tests with a planted marker secret: every table, option, log, response and page.
3. Tests for every fail-closed state and for precedence with empty and malformed values.
4. The static rule and container change in [ADR-016](ADR-016-hybrid-providers.md#gateway-enforcement).

## Consequences
We now hold provider secrets for our own adapters, which the approved ADR-009 avoided. That adds code
to review and a support case (lost vault key). ADR-019's data-provider APIs stay Proposed; this vault
does not approve them.
