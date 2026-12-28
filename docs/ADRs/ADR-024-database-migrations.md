# ADR-024: Database migrations and SchemaBuilder

**Status:** Approved (22 December 2026, under the Product Owner's delegation of technical architecture
decisions to ChatGPT). Settles the rest of risk R23. Implementation is task AIW-401.

## R23: replace the provisional `SchemaBuilder`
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

**Requirement on AIW-403.** The paid-execution lock row is never recreated while a cost-incurring
attempt has an unknown outcome (the blueprint's `sent` state). This includes a replay after the state
row is lost, so AIW-403 must not seed that row without enforcing this check.

### The lock row is inserted directly (AIW-403, approved 2026-12-28)
`LedgerTables` does not use `seed()` for this one row. It is the only exception; other rows and later
steps use `seed()`. The statement inserts and never updates.

**Why `seed()` does not fit.** WordPress repeats a statement after reconnecting when the server "has
gone away" (error 2006). The repeat runs on a new connection, in autocommit mode, with none of the
earlier transaction or its locks. `seed()` sends an unconditional `INSERT`, so its repeat would create
a free lock row outside the guard, and its own read-back would not show that.

**Sequence**, only when the row is missing:
1. `SET @aiw_lock_guard = <random token>`.
2. `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ`, then `START TRANSACTION`.
3. Locking read: `SELECT id FROM ai_requests WHERE state = 'sent' AND costed = 1 LIMIT 1 FOR UPDATE`.
   A row found, or a failed read, stops the step.
4. `INSERT INTO ai_counters ... SELECT ... FROM DUAL WHERE @aiw_lock_guard = <token>`. Anything but one
   inserted row stops the step.
5. `COMMIT`. `verify()` then requires the row to exist. It reads with `LOCK IN SHARE MODE`, so that an
   uncommitted row, visible to a plain read at `READ UNCOMMITTED`, does not count.

A session variable belongs to one connection and starts empty on a new one. `CONNECTION_ID()` was
rejected: ids start again when the server restarts, so a new connection can have the old id.

**Connection loss**

| Lost before | What the repeat does | Result |
|---|---|---|
| Step 1 | The whole sequence runs on the new connection | Guarded as normal |
| Steps 2 to 4 | The insert finds no token and inserts nothing | Step fails, no row |
| `COMMIT` | `COMMIT` does nothing; the server rolls the insert back when it notices the loss | `verify()` fails |

An error other than 2006 is not repeated: the statement fails and so does the step. If WordPress cannot
reconnect, it ends the request or returns a failure; the open transaction is rolled back by the server.
A `COMMIT` already on its way may still complete on the old connection, under the guard, even after
`verify()` failed. A connection lost after the server committed, but before the reply, likewise leaves a
row that was inserted under the guard. The step is then recorded or retried, and the retry finds the row.

**Fail-closed guarantee.** Each failure above leaves either no lock row, which refuses every costed
request, or a row that was inserted and committed while the check held. The version is recorded only
when the row exists. A failed step is retried as under Lifecycle.

**Concurrency assumptions**
- One writable database server and InnoDB, with the migration outside any other transaction. If a
  transaction is open, `SET TRANSACTION` fails and so does the step.
- At `REPEATABLE READ` the locking read also locks the gap, so no attempt can be updated or inserted as
  `sent` until the commit. This does not depend on the sender taking the lock row first.
- A sender must still mark an attempt `sent` only in the transaction that takes the lock row (AIW-603).
  The guard covers creation of the row, not what senders do once it exists.
- A row that already exists is never changed, so a held lock stays held.
- Not supported or tested: proxies that move one client session between server connections, multi-primary
  clusters and replacement `db.php` drop-ins. Such a proxy could send the insert to a connection that has
  the variable but no transaction.
- No `query` filter runs DDL or `COMMIT` between the check and the insert; that would end the transaction
  without ending the connection, and the variable would not show it.
- A paid request must be refused when the lock row is missing, not only when `gateway` is not `ready`.

**Recovery.** The tables exist even when this step fails, so a stuck attempt can be resolved while the
`gateway` component is not ready. AIW-604 must not require it to be ready.

## Lifecycle
- **Components:** `core`, `gateway`, and each module id. A module may only supply its own id.
  Versions are whole numbers from 1 with no gaps.
- **Stored state:** one row in the options table, `aiw_schema_state`, holding the lock (owner token,
  expiry), a revision number, every component's version and last failure. Only the manager writes it,
  only as described under Locking. When nothing is pending a request compares numbers from the cached
  option and writes nothing.
- **When:** `core` and `gateway` on activation; everything pending at `init` 5, before modules
  register. Disabled modules migrate when enabled.
- **Fresh install:** the same path as an upgrade, starting from version 0.
- **One step:** hold the lock, read the row directly, `up()`, `verify()`, then **commit** the version in
  one conditional write that succeeds only if we still own the row. If it fails, nothing is recorded
  and the worker stops. One step at a time, so a stopped run resumes at the first unsaved step.
- **Rerun:** `up()` must be safe to repeat, including `seed()`.

### Interruption and no rollback
MySQL and MariaDB commit implicitly around DDL, and atomicity (where the server has it) covers one
statement, not a migration
([MySQL](https://docs.oracle.com/cd/E17952_01/mysql-8.4-en/atomic-ddl.html),
[MariaDB](https://mariadb.com/docs/server/reference/sql-statements/data-definition/atomic-ddl)).
So there is no rollback and none is attempted. A partly applied step keeps the old version and is run
again; additive operations skip what already exists. The design does not rely on atomic DDL.

If the state row is lost, steps replay from 1. Because no step may change a type, replay adds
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
The lock and the versions share the one `aiw_schema_state` row, so that checking
ownership and recording a result are the same statement.

Every change to the row after it exists is one compare-and-swap:

```sql
UPDATE {options} SET option_value = <new>
 WHERE option_name = 'aiw_schema_state'
   AND CAST(option_value AS BINARY) = CAST(<value this worker last wrote or read> AS BINARY)
```

**The value comparison is byte-exact.** A plain `option_value = <old>` is not: it uses the column's
collation, which commonly ignores letter case and trailing spaces. Both sides are therefore cast to
binary strings, which have no character set collation: they compare byte values, and every byte,
including a trailing space, is significant in
[MySQL](https://docs.oracle.com/cd/E17952_01/mysql-8.4-en/charset-binary-collations.html) as in
[MariaDB](https://mariadb.com/docs/server/reference/sql-functions/string-functions/binary-operator).
The state is written as ASCII only (JSON with non-ASCII escaped), so the stored bytes and the bytes
sent are the same whatever the table's and connection's character sets. This one condition is used by
acquire on an existing row, takeover, renew, commit, failure recording and release. There is no other
`UPDATE` of the row, and `INSERT IGNORE` creation compares only the unique option name.

The worker proceeds only if exactly one row changed. The new value always raises the revision.

- **Create:** `INSERT IGNORE` of an empty state.
- **Acquire or take over:** swap in our token and expiry, only when there is no owner or it has expired.
  One contender wins.
- **Renew** before each step. Lifetime 10 minutes.
- **Commit** a version or a failure record: swap from the value that holds our token.
- **Release:** swap the owner out. No waiting: a request that does not get the lock carries on.

**Expiry permits takeover; it does not revoke ownership.** Ownership ends only when the owner releases
the row or a competing swap replaces it. So a worker whose lease has expired, but whom nobody has
replaced, may still commit or renew. At the boundary, whichever swap reaches the server first wins:
if the commit does, the version is recorded and the contender's takeover changes no row (it can retry
later from the new value); if the takeover does, the commit changes no row. The commit condition has
no time check. That is safe because the result being recorded was verified and no other worker has
run under a newer token, and it avoids depending on web and database clocks agreeing.

**How competing swaps are serialized.** The server applies writes to the one row one at a time (a row
lock on InnoDB, a table lock on MyISAM), and each later `UPDATE` tests the value the earlier one left.
So of any number of swaps that expect the same value, exactly one changes the row and all others
change nothing. A worker whose swap changes nothing
does not retry it: a contender carries on without the lock, and an owner records nothing and stops.

**Why a stale worker cannot record anything.** A *stale* worker is one whose row has been replaced. A takeover replaces the value with one holding another
token. Tokens are random and revisions only rise, so the old worker's expected value never matches
again, however long it was paused and even between its last statement and the next. A single `UPDATE`
is atomic on both InnoDB and MyISAM, and MySQL and MariaDB evaluate its condition against the current
row, so no transaction or particular options-table engine is assumed. A stale read can only make the
swap fail. If a connection drops after a swap was applied and WordPress retries it, the retry changes
nothing: the worker stops, and the next run sees the committed value.

**Assumptions.** One writable database server, with the plugin's statements autocommitted (not inside
an outer transaction). Multi-primary clusters are not covered.

This also holds only while nothing else writes the row: `update_option()` must never be used on it. After
each swap the option cache is cleared. A process killed before clearing it leaves an older version in
the cache, which costs one extra locked, direct read that then clears it. An unreadable value is never
overwritten automatically: components report `failed` until it is repaired.

The blueprint names `WP_Upgrader::create_lock`. Reading WordPress 7.0, taking over an expired lock is
a delete followed by an insert, so two requests can both succeed, and release removes anyone's lock.
It also lives in an admin file. This ADR replaces that rule of the blueprint.

**Limits.** The guarantee covers the record, not the DDL. This is an advisory lease, not a fencing
lock: a single statement longer than the lifetime can let a second run start while the first is still
changing the table, and a paused worker can resume and execute further additive statements or seeds.
The server serialises changes to a table; the second may report a duplicate column, and `verify()`
decides. Steps are additive and seeds never overwrite, which is what makes this tolerable. A killed
process delays migrations for up to 10 minutes. `GET_LOCK` stays excluded. On multisite each site has
its own row; other sites migrate on their first request.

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
| Rerun, and lost state row | No schema change, no duplicate row |
| Interrupted | Process stopped after DDL, after seed and before saving: next run completes once |
| Concurrent | Several PHP processes: each step applied once |
| Lock | Held: others skip. Expired: one takes over. Lost during `up()` or `verify()`: nothing recorded. Cannot release another's |
| Stale owner | Worker paused between `verify()` and commit while another takes over: its commit changes no row |
| Competing swaps | Processes swap from the same value (acquire, takeover, commit against takeover): exactly one changes one row, the others change none, and the row holds only the winner's value |
| Letter case | Stored value and expected value differ only in letter case: each of acquire, takeover, renew, commit, failure and release changes no row |
| Trailing spaces | They differ only by trailing spaces, in either direction: each of those operations changes no row |
| Replaced state | A worker swaps with the value held before another worker replaced it: no row changes, the new value is intact |
| Expired, commit first | Lease expired, no takeover yet: commit succeeds; a takeover prepared from the old value changes no row |
| Expired, takeover first | Takeover swaps before the expired owner commits: commit changes no row, nothing recorded |
| Failure | Bad step, thrown error, missing privilege, non-InnoDB: only that component off; backoff honoured |
| Refused change | Other target, second statement, type, default, engine or unrecognised plan entry: rejected, table unchanged |
| Seed | Repeat changes nothing; differing fixed value fails; changed initial value is kept; non-unique key refused |
| Status | Each row of the state table; AI requests refused unless `core` and `gateway` are `ready` |
| Downgrade | Newer stored version: nothing written |
| Module failure | Dependants off, others run; a module cannot claim another component |
