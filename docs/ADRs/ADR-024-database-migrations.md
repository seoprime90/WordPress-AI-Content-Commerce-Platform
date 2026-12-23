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
    public function apply(string $createSql): void;              // create, or add columns and indexes
    public function seed(string $name, array $row): void;        // insert unless a unique key already has it
    public function columns(string $name): array;                // string[]
    public function indexes(string $name): array;                // name => ['unique' => bool, 'columns' => string[]]
    public function engine(string $name): ?string;               // null when the table is missing
}
```

All methods take the short name, so a migration cannot reach another table by accident. It is not a
security boundary: module code is ordinary PHP. `Migration` is unchanged.

**Boundaries.** No drop, rename, type or default change, general query, or data backfill. Backfills
are jobs. A change that needs any of these needs owner approval and a later decision.

**How `apply()` stays additive.** It accepts one `CREATE TABLE` statement for the named table. It asks
`dbDelta` for its plan without executing it, and refuses unless every entry creates a table, adds a
column or adds an index. After executing, it asks again and requires an empty plan, because `dbDelta`
does not report failed statements. Column types must be written as the server reports them (for
example `bigint(20) unsigned`), or MariaDB shows a change on every rerun. SQL ends with `ENGINE=InnoDB`.

## Lifecycle
- **Components:** `core`, `gateway`, and each module id. A module may only supply its own id.
  Versions are whole numbers from 1 with no gaps.
- **Stored state:** option `aiw_schema_versions` (component => version), written only by the manager,
  and `aiw_schema_state` (last failure per component). When nothing is pending a request compares
  numbers in memory and writes nothing.
- **When:** `core` and `gateway` on activation; everything pending at `init` 5, before modules
  register. Disabled modules migrate when enabled.
- **Fresh install:** the same path as an upgrade, starting from version 0.
- **One step:** hold the lock, reread the stored version, `up()`, `verify()`, then save the version.
  One step at a time, so a stopped run resumes at the first unsaved step.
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

Module loading, the gateway and the status route need to read these states. That takes one small
read-only contract, `Database\SchemaStatus::state(string $component)`, returning `ready`, `pending`,
`failed` or `newer`.

## Locking
**Recommended:** one row in the options table holding an owner token and expiry, read and written
with direct queries so no cache is involved.
- Acquire with `INSERT IGNORE`. Take over an expired lock with `UPDATE ... WHERE option_value = <old>`,
  so only one contender wins.
- Extend before each step; stop if the token is no longer ours. Release only our own token.
- Lifetime 10 minutes. No waiting: a request that does not get it carries on.

The blueprint names `WP_Upgrader::create_lock`. Reading WordPress 7.0, taking over an expired lock is
a delete followed by an insert, so two requests can both succeed, and release removes anyone's lock.
It also lives in an admin file. This ADR would replace that line of the blueprint.

**Limits.** This is an advisory lock, not a fence. A single statement longer than the lifetime can let
a second run start. The server then serialises the two changes to the table; the second may report a
duplicate column, and `verify()` decides. A killed process delays migrations for up to 10 minutes.
`GET_LOCK` stays excluded. On multisite each site has its own lock and versions; other sites migrate
on their first request.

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
| Lock | Held: others skip. Expired: one takes over. Lost mid-run: stops. Cannot release another's |
| Failure | Bad step, thrown error, missing privilege, non-InnoDB: only that component off; backoff honoured |
| Refused change | Type, default or other statement in `apply()` is rejected and the table is unchanged |
| Downgrade | Newer stored version: nothing written |
| Module failure | Dependants off, others run; a module cannot claim another component |
