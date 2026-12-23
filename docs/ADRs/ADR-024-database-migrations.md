# ADR-024: Database migrations and SchemaBuilder

**Status:** Proposed (AIW-401 design, 22 December 2026). Nothing is implemented. Approving it settles
the rest of risk R23.

## Recommendation on R23: replace the provisional `SchemaBuilder`
Its shape is nearly right, but it cannot support three approved requirements:

- AIW-403 creates the execution lock row in a migration, and the builder cannot insert a row.
- AIW-403 must verify unique indexes, and `indexes()` returns only names.
- `apply()` promises to drop nothing but passes SQL to `dbDelta`, which changes column types and
  defaults to match the SQL. A narrower type can lose data.

```php
interface SchemaBuilder {
    public function table(string $name): string;                 // "{prefix}aiw_" . name
    public function apply(string $name, string $createSql): void; // create, or add columns and indexes
    public function seed(string $name, array $key, array $fixed, array $initial = []): void;
    public function columns(string $name): array;                // string[]
    public function indexes(string $name): array;                // index => ['unique' => bool, 'columns' => string[]]
    public function engine(string $name): ?string;               // null when the table is missing
}
```

All methods take the short name (`^[a-z][a-z0-9_]*$`), so a migration cannot reach another table by
accident. It is not a security boundary: module code is ordinary PHP. `Migration` is unchanged.

**Boundaries.** No drop, rename, type, default or engine change, general query, or data backfill.
Backfills are jobs. A change that needs any of these needs owner approval and a later decision.

### `apply()`: one named table, additive only
Anything below that fails throws before any statement runs.

1. **Input.** One statement, `CREATE TABLE <table($name)> ( ... ) ENGINE=InnoDB`, optionally followed by
   the site's charset and collation. No `IF NOT EXISTS`, `LIKE` or `AS SELECT`, and no semicolon
   except a final one. Any other target is refused.
2. **Existing table.** Its engine must already be InnoDB. `dbDelta` never plans an engine change.
3. **Plan.** `dbDelta($createSql, false)` is read. Every entry must be for this table and be one of:
   `Created table`, `Added column`, or `Added index` for a `KEY`, `INDEX` or `UNIQUE KEY`. Everything
   else is refused, including `Changed type of`, `Changed default value of`, a primary key added to an
   existing table, any modify, change, drop or rename, and any entry the builder does not recognise.
4. **Execute, then plan again.** The second plan must be empty, because `dbDelta` does not report
   failed statements. This checks completeness only; safety comes from step 3.

Column types must be written as the server reports them (for example `bigint(20) unsigned`), or
MariaDB plans a change on every rerun and step 3 refuses it. Other plugins can filter `dbDelta`'s
queries; the plan is read through the same filters.

### `seed()`: insert once, never overwrite
- `$key` holds the columns and values of the primary key or one unique index, exactly. The builder
  checks this with `indexes()` and refuses otherwise. Key values cannot be null.
- No row with that key: insert `$key`, `$fixed` and `$initial`, then read it back.
- A row with that key: every `$fixed` value must equal the stored one, or `seed()` throws and the
  component fails. `$initial` values are not compared, since counters change in use.
- A duplicate on a different unique index, or any insert error, leaves no row for `$key` and throws.
  No update statement is ever issued.

**Open for AIW-403.** The blueprint allows the execution lock row to be recreated only while no costed
attempt is `sent`. A replay after a lost version option would seed a missing lock row without that
check. AIW-403 must close this before it seeds the row.

## Lifecycle
- **Components:** `core`, `gateway`, and each module id. A module may only supply its own id.
  Versions are whole numbers from 1 with no gaps.
- **Stored state:** option `aiw_schema_versions` (component => version), written only by the manager,
  and `aiw_schema_state` (last failure per component). When nothing is pending a request compares
  numbers in memory and writes nothing.
- **When:** `core` and `gateway` on activation; everything pending at `init` 5, before modules
  register. Disabled modules migrate when enabled.
- **Fresh install:** the same path as an upgrade, starting from version 0.
- **One step:** hold the lock, reread the stored version, `up()`, `verify()`, **confirm the lock is still
  ours**, then save the version. If it is not, save nothing (no version and no failure) and stop. One
  step at a time, so a stopped run resumes at the first unsaved step.
- **Rerun:** `up()` must be safe to repeat, including `seed()`.

### Interruption and no rollback
MySQL and MariaDB commit implicitly around DDL, and atomicity (where the server has it) covers one
statement, not a migration
([MySQL](https://docs.oracle.com/cd/E17952_01/mysql-8.4-en/atomic-ddl.html),
[MariaDB](https://mariadb.com/docs/server/reference/sql-statements/data-definition/atomic-ddl)).
So there is no rollback and none is attempted. A partly applied step keeps the old version and is run
again; additive operations skip what already exists. The design does not rely on atomic DDL.

If the version option is lost, steps replay from 1. Because no step may change a type, replay adds
nothing and succeeds. A table altered by hand in a conflicting way makes the step fail, untouched.

### Failure, isolation and downgrade
| Case | Effect |
|---|---|
| Step throws, or `verify()` is false (includes missing privilege) | Version kept; component `failed`; logged through the redacting logger; admin notice |
| Module failed | That module and its dependants do not register; others continue |
| `core` or `gateway` failed | AI requests refused; notice; modules that need no table still run |
| Lock held by another request | Component `pending` for this request only; treated as not ready |
| Stored version newer than the code | Component `newer`: not run, no data or version written, component off |

A failed step is retried after 5 minutes, then 1 hour, then daily, and at once after a plugin update,
so a broken step does not run DDL on every request. Downgrading is unsupported: the guard only stops
the older code from touching newer data. Recovery is reinstalling the newer version or restoring a
backup.

### `SchemaStatus`
Module loading, the gateway and the status route read these states through one read-only contract:
`Database\SchemaStatus::state(string $component): SchemaState`. *Latest* is the highest version in the
component's registered migration list (0 for a module with none); *stored* is the recorded version
(0 if absent). The first matching row wins:

| State | Condition |
|---|---|
| `unknown` | Not registered in this request (unknown id, disabled module), or `core`/`gateway` with no migrations |
| `failed` | Invalid list (gap, duplicate, wrong component) or a stored value that is not a whole number |
| `newer` | stored > latest |
| `ready` | stored = latest; an old failure record is ignored |
| `failed` | stored < latest, with a failure recorded for step stored + 1 by this plugin version |
| `pending` | stored < latest otherwise |

Only `ready` is usable. **AI requests need both `core` and `gateway` to be `ready`**; any other answer,
or an error while reading it, refuses. `ready` trusts the recorded version: it does not re-inspect
tables, so one removed by hand later is not noticed here.

## Locking
**Recommended:** one row in the options table holding an owner token, expiry and renewal number, read
and written with direct queries so no cache is involved.
- Acquire with `INSERT IGNORE`. Take over an expired lock with `UPDATE ... WHERE option_value = <old>`,
  so only one contender wins.
- Before each step, and again after `verify()` and before writing a version or failure, renew with
  `UPDATE ... WHERE option_value = <ours>` and stop unless one row changed. The renewal number makes
  the new value differ even within one second.
- Release only our own token. Lifetime 10 minutes. No waiting: a request that does not get the lock
  carries on.

The blueprint names `WP_Upgrader::create_lock`. Reading WordPress 7.0, taking over an expired lock is
a delete followed by an insert, so two requests can both succeed, and release removes anyone's lock.
It also lives in an admin file. This ADR would replace that line of the blueprint.

**Limits.** This is an advisory lease, not a fencing lock. A single statement longer than the lifetime
can let a second run start while the first is still changing the table. The server serialises the two
changes; the second may report a duplicate column, and `verify()` decides. The first worker then fails
its ownership check and records nothing. The check and the version write are two statements; a takeover
between them would need the worker to stall for the whole renewed lifetime. A killed process delays
migrations for up to 10 minutes. `GET_LOCK` stays excluded. On multisite each site has its own lock and
versions; other sites migrate on their first request.

## Reused
`Migration`, `Module::migrations()`, the module runner's unavailable state, `Logger` and `Redactor`,
the container's core bindings, and the test base that uses real tables. `Settings` is not used:
versions are internal state. `AuditLog` cannot record migrations, since its table is one of them.

## Tests
All integration tests use real tables on MySQL 8.4 and MariaDB 10.11 and 11.4.

| Case | Must be true |
|---|---|
| Fresh install | All tables, columns, unique indexes, InnoDB and seed rows; versions saved |
| Upgrade | Version n to n+2 adds only; existing rows unchanged |
| Rerun, and lost version option | No schema change, no duplicate row |
| Interrupted | Process stopped after DDL, after seed and before saving: next run completes once |
| Concurrent | Several PHP processes: each step applied once |
| Lock | Held: others skip. Expired: one takes over. Lost during `up()` or `verify()`: nothing recorded. Cannot release another's |
| Failure | Bad step, thrown error, missing privilege, non-InnoDB: only that component off; backoff honoured |
| Refused change | Other target, second statement, type, default, engine or unrecognised plan entry: rejected, table unchanged |
| Seed | Repeat changes nothing; differing fixed value fails; changed initial value is kept; non-unique key refused |
| Status | Each row of the state table; AI requests refused unless `core` and `gateway` are `ready` |
| Downgrade | Newer stored version: nothing written |
| Module failure | Dependants off, others run; a module cannot claim another component |
