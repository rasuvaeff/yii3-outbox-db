# AGENTS.md — yii3-outbox-db

Guidance for AI agents working on this package. Read before changing code.

## What this is

Database-backed storage for `rasuvaeff/outbox`: a `StorageInterface` and
`ManageableStorageInterface` implementation over `yiisoft/db`, plus the
migrations for the `outbox` table. Namespace: `Rasuvaeff\Yii3OutboxDb`.

Public API:
- `DbOutboxStorage implements ManageableStorageInterface` — `save` (upsert by
  id), `saveBatch`, `claimReady`, `findPending`, `release`, `markPublished`,
  `markPublishedBatch`, `markFailed`, `getById`, and the operator's side:
  `stats`, `findFailed`, `requeue`, `findStaleClaims`, `releaseStaleClaims`,
  `deleteByStatus`, `deleteByAggregate`.
- `OutboxRowMapper` (`@internal`) — DB row → `OutboxMessage`, with validation.
- `Exception\InvalidOutboxRowException` — thrown on corrupt rows.
- `Migration\M260611000000CreateOutboxTable` — the `outbox` table.
- `Migration\M260820000000AddOutboxClaimedAt` — `claimed_at` + the processing
  index, which stale-claim recovery needs.
- `Migration\M261003000000AddOutboxPriority` — `priority` + the claim-order index.
- `Migration\M261223000000WidenOutboxPayload` — `payload` to `LONGTEXT`, MySQL
  driver only.
- `Migration\M261225000000CompareOutboxKeysByBytes` — `id`, `type`, `aggregate_id`
  to `VARBINARY`, MySQL driver only.

The core contracts (`Outbox`, `OutboxMessage`, `StorageInterface`,
`ManageableStorageInterface`, `RetryPolicy`, `Processor`) live in
`rasuvaeff/outbox`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **A worker's write never inserts and never overrides.** `release()`,
   `markFailed()`, `markPublished()` and `markPublishedBatch()` are an `UPDATE`
   or a `DELETE` with a `WHERE`; `release()` and `markFailed()` carry the claim
   token in it. Routing any of them through `save()` or an upsert brings back
   rows the application deleted and lets a late worker undo a published
   message. `tests/Integration/StorageContractTest.php` (the scenarios of
   `rasuvaeff/outbox-testing`) is what fails when this breaks.
4. **`OutboxMessage::getId()` is the durable identity.** `save` upserts by it;
   the id is the at-least-once dedup anchor downstream consumers (e.g.
   `yii3-outbox-clickhouse`) carry into their sink. Never regenerate or mutate it
   on persistence.
5. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **Order is `priority DESC, created_at ASC` everywhere a list leaves the
  storage** (2.6): `findByStatus()`, `claimReady()`, the `claimed_by` re-fetch
  and `staleQuery()`. The re-fetch matters — it sets the order of the batch a
  worker receives. `idx_<table>_priority` is declared `[[priority]] DESC`
  (`Quoter::quoteColumnName()` would quote `'priority DESC'` as one
  identifier); keep the direction, an ascending index brings the full-backlog
  filesort back. `toColumns()` always writes `priority`, so the migration is
  mandatory before the code.
- **MariaDB cuts an over-long value silently in an upsert.** `save()` is
  `INSERT ... SELECT` from a derived table, and there MariaDB stores a `TEXT`
  value's length modulo 65,536 with no error, strict mode or not; MySQL and a
  plain `INSERT` fail with 1406. A new unbounded column therefore needs
  `longtext` on the MySQL driver, and `CrossDatabaseMigrationTest` must write
  past 65,535 bytes through `save()`.
- **The table name is a VO, not a string, because `Injector` cannot resolve a
  scalar.** `yiisoft/db-migration` builds migrations via `Injector::make()`,
  which resolves arguments by name or by type from the container and never reads
  a container definition keyed by the migration's own class. That is why the
  1.x recipe `M...::class => ['__construct()' => ['table' => …]]` silently did
  nothing — and why adding it made `Yiisoft\Di\Container` fatal at build time
  (the global class was not autoloadable until the runner required the file).
  Never reintroduce a scalar `string $table` on a migration.
- **One source of truth for the name.** `config/di.php` builds `OutboxTableName`
  from `table_prefix` + `table` params and passes it to both the storage and the
  migration.
- **Index names are derived from the table name** (`idx_<table>_pending`), with
  `.` flattened to `_`. In PostgreSQL index names are unique per schema, not per
  table.
- Migrations live in `src/Migration/` and are therefore covered by cs, psalm and
  infection like any other source file. `MigrationTableNameTest` asserts the
  column set and the index's columns — without it, `ArrayItemRemoval` mutants in
  `createTable`/`createIndex` escape and the MSI gate fails.
- `setSourceNamespaces()` registration works as of `yiisoft/db-migration` ^2.1.
  Earlier releases (≤ 2.0.1) matched the PSR-4 map by string prefix, so
  `Rasuvaeff\Yii3OutboxDb\Migration` resolved into the core package and
  discovery silently found zero — see the README.
- `composer test` runs only the Unit suite; `composer mutation` runs every
  suite. An integration test left pointing at `migrations/` passes the first and
  fails the second.
- Identifier patterns are anchored with `\z`, not `$`: PCRE's `$` also matches
  before a trailing newline.
- `save` upserts by `id` (insert or replace). It is the application's write
  only: `Outbox::record()` and a deliberate re-record under a stable id.
- Every outcome writes the attempt count and `last_attempt_at` carried by the
  passed message (`outcomeColumns()`), and clears `claimed_by`/`claimed_at`.
- **The fences rest on the row count of an `UPDATE`.** `settle()` returns
  `execute() > 0`. MySQL counts changed rows rather than matched ones, which is
  safe here only because every outcome changes `status`; an outcome that could
  leave a matched row byte-identical would read as a lost claim there.
- **The id belongs in every outcome's `WHERE`.** A condition on the token or
  the status alone settles the whole batch with the first outcome; the scenario
  "an outcome touches only its own message" pins it.
- `findPending` returns `Pending` rows ordered by `created_at` ASC (FIFO),
  filtered by `$types` when non-empty; `RetryPolicy` (in core) decides which are
  ready for retry.
- Datetimes are stored as `Y-m-d H:i:s` strings normalized to UTC.
- `OutboxRowMapper` rejects corrupt rows with `InvalidOutboxRowException` —
  never silently coerce bad data.
- **`claimReady()` must keep taking exhausted messages.** The readiness
  predicate exists to stop claiming rows that are still in backoff, but the
  `attempts >= :maxAttempts` disjunct is not part of that optimisation and must
  not be "simplified" away. A message out of attempts can only ever be marked
  `Failed`, and `Processor` can only fail a message the claim returned — drop
  the clause and those rows stay `Pending` forever, with no alert on `Failed`
  ever firing. Pinned by `claimReadyTakesExhaustedMessagesInsideTheBackoffWindow`
  in the Integration suite.
- **`$readyThreshold` comes from the core.** It is
  `RetryPolicy::readyThreshold($now)`; never rebuild it here from
  `delaySeconds`. The core is the only place that knows the policy, and the
  equivalence between the threshold filter and `isReadyForRetry()` is pinned by
  a property test there, not here.
- **`tests/Integration` is the only thing that covers the SQL.** `composer
  build` runs the Unit suite alone — `src/DbOutboxStorage.php` has no unit test
  at all. The atomic claim, the readiness predicate, stale-claim recovery and
  the two-connection concurrency guarantee live there and nowhere else, so
  adding a query without a test there means adding untested SQL, whatever
  `composer build` says. It is also why Infection scores this package: it runs
  every suite, and `SqliteIntegrationTest` carries
  `#[Covers(DbOutboxStorage::class)]` — remove that attribute and every mutant
  in the storage becomes uncovered. `build.yml` runs the suite explicitly
  (`composer test:integration`) on each matrix PHP version, rather than leaving
  it to the mutation job's initial test run.
- **`CrossDatabaseMigrationTest` is the only place the DDL and the
  engine-sensitive SQL meet MySQL and PostgreSQL.** SQLite accepts DDL the
  other engines reject, cannot run `down()` of the `claimed_at` migration at
  all (`dropColumn`), and its `upsert`/`insertBatch`/aggregate paths differ.
  The test runs only with `OUTBOX_TEST_DB=mysql|mariadb|pgsql`; the ungated
  `database-integration` matrix job in `build.yml` supplies all three. Locally:
  `docker run -d --name outbox-mysql -p 13306:3306 -e MYSQL_DATABASE=outbox
  -e MYSQL_ROOT_PASSWORD=outbox mysql:8.4`, the same for `postgres:17` with
  `POSTGRES_DB=outbox POSTGRES_PASSWORD=outbox` on 15432 and `mariadb:11.8`
  with `MARIADB_DATABASE=outbox MARIADB_ROOT_PASSWORD=outbox` on 13307
  (`OUTBOX_TEST_MARIADB_PORT=13307`), then
  `OUTBOX_TEST_DB=mysql OUTBOX_TEST_MYSQL_PORT=13306 vendor/bin/testo
  --suite=Integration` in a PHP image that has `pdo_mysql`/`pdo_pgsql` — the
  plain `composer:2` image has neither (`config.platform` pins both
  extensions so `composer update` resolves `yiisoft/db-mysql`/`-pgsql` there).
- **`requireTransaction` guards `save()` and `saveBatch()`, nothing else.** A
  worker calls neither — its outcomes are `release()`, `markFailed()` and
  `markPublished()` — so there is no re-save to tell from a `record()` and no
  `EXISTS` query. Do not add the guard to an outcome: workers run outside any
  transaction.
- **Console commands take `ManageableStorageInterface`.** `config/di.php` binds
  it and `StorageInterface` to the one `DbOutboxStorage`, so what a worker
  claims is what the commands requeue, release and purge. An application that
  decorates `StorageInterface` leaves the commands on the undecorated storage
  unless it rebinds `ManageableStorageInterface` too.
- **The contract suite needs the storage on the scenario's clock.**
  `StorageContractTest` builds a fresh migrated SQLite database per scenario;
  `CrossDatabaseMigrationTest::storageMeetsTheContractOnTheConfiguredDatabase`
  empties the table in the factory instead. A scenario count change in
  `rasuvaeff/outbox-testing` changes the number that test asserts.
- **`claimReady()` stamps `claimed_at`, and `save()` clears it along with
  `claimed_by`.** Without the timestamp a claim abandoned by a killed worker is
  indistinguishable from a live one, and `findStaleClaims()`/
  `releaseStaleClaims()` have nothing to filter on. A NULL `claimed_at` on a
  `Processing` row counts as stale. It comes from a version predating the
  column, or from `save()` being handed a `Processing` message — `save()` clears
  both columns unconditionally. Neither row is held by a live claim, which is
  what the NULL `claimed_by` beside it says, so releasing both is correct.
- **`releaseStaleClaims()` repeats the staleness predicate in its `UPDATE`, and
  Infection reports both guards as escaped mutants. Do not delete them.** The
  method selects ids and then updates them: two statements, and under MySQL or
  PostgreSQL a concurrent transaction commits in between. Without
  `status = 'processing'` a row published in that window would be resurrected to
  `Pending`; without the `claimed_at` predicate a row released and re-claimed in
  that window would have its live claim reset, handing the message to a second
  worker mid-delivery. Neither can be reproduced in the SQLite suite — SQLite
  serialises the interleaving away — so the mutants survive honestly rather than
  being killed by a test that proves nothing.
- **Every string that comes from the caller passes `refuseNul()`**, in a `WHERE`
  as well as in a row: libpq cuts a parameter at a NUL byte, and
  `deleteByAggregate(["user\0x"])` deleted the messages of `user`. An insert or
  an upsert passes its row count to `refuseLost()`: yiisoft/db ignores a `false`
  from `PDOStatement::execute()` (pdo_pgsql with emulated prepares).
- **Select-then-update transactions run `READ COMMITTED` on the MySQL driver**
  (`selectThenUpdateIsolation()`: `claimReady()`, `releaseStaleClaims()`).
  Under REPEATABLE READ, MariaDB 11.6.2+ (`innodb_snapshot_isolation=ON` by
  default) fails the guarded `UPDATE` with error 1020 when a selected row
  changed after the snapshot (#40). Do not drop the level or pass it to SQLite
  (throws `NotSupportedException`). Only the `mariadb` leg of
  `database-integration` can observe the regression — MySQL 8.4 and
  PostgreSQL pass without the fix. A new select-then-update transaction takes
  the same level.
- **The storage has no use for a clock** (outbox 1.0). `claimReady()` stamps
  the claim with the `$now` it is given and builds the readiness condition
  from the map of thresholds (`thresholdConditions()`: one `attempts` range
  per key, the first without a lower bound, the last without an upper one; no
  condition at all for an empty map). The `clock` constructor argument was
  removed in 4.0 — do not bring a clock back: the contract suite hands the
  factory one that is wrong on purpose.
- **`saveBatch()` runs in `$db->transaction()`**, which is a savepoint inside
  the caller's transaction: `insertBatch()` may split a large batch into
  several statements, and a collision in a later one has to take the earlier
  ones back. A collision on the id becomes the core's
  `DuplicateMessageException` (`isDuplicateKey()` reads the driver's own
  code: MySQL 1062, PostgreSQL 23505, SQLite by its message); any other
  `IntegrityException` is passed on.
- **Keys compare byte for byte on every engine.** On MySQL and MariaDB that is
  what `M261225000000CompareOutboxKeysByBytes` is for: a `VARCHAR` there compares by
  the server's collation, so ids, types and aggregate ids that differ only in
  case were one (#53). Any new column the storage compares for equality with an
  application-chosen value must be `VARBINARY` on the MySQL driver, not
  `string()`. `rasuvaeff/outbox-testing` ^0.2 carries the three scenarios; only
  the `mysql` and `mariadb` legs of `database-integration` can fail them.
- **`payload` stays `TEXT` on purpose.** Unbounded on PostgreSQL and SQLite,
  65,535 bytes on MySQL. Widening it to `MEDIUMTEXT` in a migration would force
  a table rebuild on every MySQL installation for a ceiling most never reach, so
  the limit is documented in both READMEs with a one-line `ALTER` instead. Do
  not "fix" this with a migration without a concrete report of someone hitting
  it.
- A SQLite integration test that needs **two connections** runs against a temp
  file, not `:memory:` — two connections to `:memory:` are two different
  databases, and the concurrent-claim test needs both workers on the same rows.
  Single-connection suites (`MigrationTest`, `ConfigWiringTest`) stay on
  `:memory:`: it is faster and has nothing to clean up.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit; and
  `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build` (monorepo-root mount); if the change affects the
  public API or release process, also run `make release-check`. Paste the output.
