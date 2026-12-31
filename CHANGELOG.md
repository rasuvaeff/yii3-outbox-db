# Changelog

## 4.0.2 — 2026-12-31

- **Fixed:** on PostgreSQL a value with a NUL byte was cut at the byte without an error: a payload lost its end, two ids became one row, `deleteByAggregate()` could delete the messages of another aggregate. Such a value is refused with `InvalidArgumentException` before anything is sent. Encode binary payloads (#59).
- **Fixed:** with emulated prepares on PostgreSQL `save()` and `saveBatch()` returned normally although the driver had refused the statement and nothing was stored. That is a `RuntimeException` now (#59).
- **Fixed:** `claimReady()` answered with an empty list while messages were ready: when another worker took every row it had chosen, and with `skipLocked` on MySQL and MariaDB when another worker held all matching rows. It chooses again, up to 100 times, and looks again without the lock. Inside the caller's transaction it is five times and no second look, see README (#59).
- The documentation of `releaseStaleClaims()` no longer says that the retry policy caps how often a message comes back, and README shows how to take out a message that kills its worker.

## 4.0.1 — 2026-12-31

- **Fixed:** on SQLite a message saved while the database was locked ended in `DuplicateMessageException` when its payload had the text `UNIQUE constraint failed`. Only the answer of the driver is looked at now (#57).

## 4.0.0 — 2026-12-25

See UPGRADE.md. No migration: the table is unchanged.

- **Breaking: needs `rasuvaeff/outbox` ^1.0, and `claimReady()` follows its new signature**: `claimReady(now, readyThresholds, maxAttempts, types, limit)` — the moment of the call and a map of thresholds per attempt count, from which the readiness condition is built. Code that goes through `Processor` is unaffected.
- **Breaking: the constructor has no `clock` argument.** A claim is stamped with the moment passed to `claimReady()`, so the thresholds and the age of a claim are measured by one clock.
- **Breaking: `saveBatch()` refuses an id that is already stored, or twice in the list, with the core's `DuplicateMessageException`** instead of `IntegrityException`, and records nothing of the batch. It runs in a transaction of its own or, inside yours, under a savepoint: a collision in a later statement of a large batch takes the earlier ones back, and on PostgreSQL the transaction stays usable.
- The contract suite is `rasuvaeff/outbox-testing` ^0.3: 43 scenarios.

## 3.1.0 — 2026-12-25

See UPGRADE.md.

- Fixed: on MySQL and MariaDB ids, types and aggregate ids that differ only in case or accents were the same value, because a `VARCHAR` compares by the collation of the server. A second `save()` under `mail:7` **silently overwrote** the message `Mail:7`; a claim for the type `order.created` handed out `Order.Created` as well; `deleteByAggregate(['user:1'])` deleted the messages of `User:1`. The new migration `M261225000000CompareOutboxKeysByBytes` turns the three columns into `VARBINARY` on both servers; it skips a column that is no longer a `VARCHAR` and does nothing on PostgreSQL and SQLite, which always compared bytes. It rebuilds the table once (#53).
- The contract suite is `rasuvaeff/outbox-testing` ^0.2, which adds the three scenarios about exact comparison.

## 3.0.0 — 2026-12-24

See UPGRADE.md.

- **Breaking:** the core is now `rasuvaeff/outbox` ^0.1 (namespace `Rasuvaeff\Outbox`) instead of `rasuvaeff/yii3-outbox`. This package keeps its name, namespace, table and migrations.
- **Breaking:** `DbOutboxStorage` implements `StorageInterface` and `ManageableStorageInterface` of the new core. `claim()` is removed, use `claimReady()`. A worker returns a message with the new `release()`, not with `save()`.
- **Breaking:** `markFailed()` returns `bool`. `release()` and `markFailed()` are refused, and return `false`, once the claim is gone: every claimed message carries the token `claimReady()` wrote into `claimed_by`, and both put it into their `WHERE`.
- **Breaking:** `markPublished()`, `markFailed()` and `release()` only update an existing row. Before, `markPublished()` and `markFailed()` were upserts.
- Fixed: a worker that lost its claim to `releaseStaleClaims()` could return a message another worker had published to `Pending`, or mark it `Failed`; with `deletePublished: true` the deleted row was created again (rasuvaeff/yii3-outbox#52).
- Fixed: a row deleted while a worker was delivering it came back with its old payload when the delivery failed (rasuvaeff/yii3-outbox#52).
- Added: `deleteByAggregate(aggregateIds, types = [])` deletes everything the outbox holds about the given aggregates in one statement.
- **Breaking:** the console commands take `ManageableStorageInterface` instead of `StorageInterface` and no longer check the class at run time. `config/di.php` binds `StorageInterface`, `ManageableStorageInterface` and `DbOutboxStorage` to one object.
- **Breaking:** with `requireTransaction: true`, `save()` of an id that already exists also needs an open transaction. The existence query is gone; a worker no longer calls `save()`.
- The Integration suite runs every scenario of `rasuvaeff/outbox-testing` on SQLite, MySQL, MariaDB and PostgreSQL. Mutation gate raised from 93 to 97 (measured 98.6%).

## 2.7.0 — 2026-12-23

- Fixed: a payload over 65,535 bytes failed on MySQL and was **silently cut** on MariaDB, strict mode included: `save()` stored the length modulo 65,536. The new migration `M261223000000WidenOutboxPayload` widens `payload` to `LONGTEXT` on both; it skips a column already widened by hand and does nothing on PostgreSQL and SQLite. It rebuilds the table — see UPGRADE.md (#37).
- Fixed: `examples/basic-usage.php` failed since 2.6.0, it did not apply the `priority` migration.
- Mutation testing now counts code that tests execute but do not name in `#[Covers]` (`infection --with-uncovered`); overall MSI 88% to about 99% against minMsi 93. Added tests: `MigrationStepsTest` (claimed_at and priority migrations), claim batch filling by status, claim token format, single-statement empty `claim()`/`releaseStaleClaims()`, the release status guard under a concurrent change, non-string nullable row columns and non-string console options. The signatures of `findPending()`, `findFailed()`, `claim()`, `findStaleClaims()` and `releaseStaleClaims()` now list one parameter per line (no behaviour change).

## 2.6.1 — 2026-10-14

### Fixed

- `claim()`, `claimReady()` and `releaseStaleClaims()` failed with
  `SQLSTATE[HY000]: 1020 Record has changed since last read` on MariaDB
  11.6.2+ (`innodb_snapshot_isolation=ON`, the default) when another
  connection changed a selected row between the id select and the guarded
  `UPDATE`. On the MySQL driver these transactions now run as
  `READ COMMITTED`, so the existing `status`/staleness guard skips such a row
  instead. `CrossDatabaseMigrationTest` reproduces it, and the
  `database-integration` matrix now includes MariaDB 11.8 (#40).

## 2.6.0 — 2026-10-03

### Added

- Message priority (`rasuvaeff/yii3-outbox` ^1.8): migration
  `M261003000000AddOutboxPriority` adds `priority SMALLINT NOT NULL DEFAULT 0`
  and `idx_<table>_priority (status, priority DESC, created_at)`; every
  insert writes the column; `claim()`, `claimReady()`, `findPending()`,
  `findFailed()` and the stale-claim listing order by `priority DESC,
  created_at ASC`. The descending index lets the claim stop at its limit
  instead of sorting the backlog (`EXPLAIN` on MariaDB 12.2, 100k pending
  rows). `OutboxRowMapper` maps a row without the column to priority 0.
  The migration must run before the new code — see UPGRADE.md (#38).

## 2.5.0 — 2026-09-18

### Added

- `skipLocked: true` (params `skip_locked`): the claim's id select runs
  `FOR UPDATE SKIP LOCKED`, so concurrent workers take disjoint rows at once
  instead of waiting on each other's row locks. MySQL 8+ and PostgreSQL 9.5+
  only — SQLite has no `FOR` clause and rejects the claim with
  `NotSupportedException`. Verified on both engines by
  `CrossDatabaseMigrationTest`: a claim skips a row another transaction holds
  locked and takes it once the lock is gone (#33).

## 2.4.0 — 2026-09-18

### Added

- `DbOutboxStorage` implements the three optional capabilities of
  `rasuvaeff/yii3-outbox` 1.7: `BatchSavingStorageInterface::saveBatch()` as
  one multi-row `INSERT` (new rows only, no upsert),
  `RequeueableStorageInterface::findFailed()` / `requeue()` — the latter one
  `UPDATE ... WHERE id = ? AND status = 'failed'`, so the row's current
  status decides — and `StatsAwareStorageInterface::stats()` as one
  `GROUP BY status` query. The core constraint is `^1.7` (#32).
- `deleteByStatus()` takes an optional `$olderThan`: a `Published` purge can
  keep the recent rows an audit or a deduplication check still wants (#30).
- Three console commands, registered for `yiisoft/yii-console` in
  `config/params.php` (`symfony/console` is now a dependency):
  `outbox:purge [--status=published|failed] [--older-than=7d]`,
  `outbox:release-stale [--claimed-before=15m] [--limit=1000]` and
  `outbox:requeue [--type=T]... [--limit=1000]`. Ages are `<int><s|m|h|d>`;
  a malformed value exits `Command::INVALID` without touching a row (#30).
- `requireTransaction: true` (params `require_transaction`): a `save()` that
  would create a new row, or a `saveBatch()`, throws
  `Exception\OutboxWriteOutsideTransactionException` when no transaction is
  open on the connection — the cheap way to catch `Outbox::record()` placed
  outside the business transaction, in development and CI. Worker re-saves of
  existing rows pass; the mode costs one existence check per
  non-transactional `save()` (#31).
- `CrossDatabaseMigrationTest` applies both migrations up and down and drives
  the storage's engine-sensitive writes (`upsert`, `insertBatch`, the token
  claim, `stats()`) on MySQL 8.4 and PostgreSQL 17; the ungated
  `database-integration` matrix job in CI supplies both (#28).

### Fixed

- README: `yiisoft/db-migration` requirement is `^2.1`, not `^2.0` — 2.1.0 is
  where `setSourceNamespaces()` finds a vendor migration at all; the
  readiness-pushdown section claimed core `^1.5` while the package requires
  `^1.6`; the two params examples disagreed on the config path (#29).
- `release.yml` verifies that the tag points at validated `master` history
  before publishing a GitHub Release (template of 2026-08-22).
- `composer.json` declares `extra.branch-alias` (`dev-master` → `2.x-dev`) so
  the family's config-merge harness can resolve the package from a path
  repository (rasuvaeff/yii3-outbox#32).

## 2.3.0 — 2026-09-16

### Added

- `DbOutboxStorage` implements `BatchAcknowledgingStorageInterface` (new in
  `rasuvaeff/yii3-outbox` 1.6.0): `markPublishedBatch()` acknowledges a whole
  batch with one `UPDATE … WHERE id IN (…)` per distinct attempt stamp instead
  of one upsert per message
  ([#26](https://github.com/rasuvaeff/yii3-outbox-db/issues/26)).
- Constructor flag `deletePublished` (params key `delete_published`, default
  `false`): with `true`, `markPublished()` and `markPublishedBatch()` delete
  the acknowledged rows instead of keeping them as `Published`, so no
  `deleteByStatus(Published)` purge is needed and the table holds only
  `Pending`/`Processing`/`Failed` rows.

### Changed

- Requires `rasuvaeff/yii3-outbox` `^1.6`.
- `ConfigWiringTest` no longer imitates the cross-package merge with
  `array_intersect_key()`; that check is `bin/config-merge-harness @outbox`
  in the monorepo.

## 2.2.0 — 2026-08-20

### Added

- `DbOutboxStorage` implements `RetryAwareStorageInterface` (new in
  `rasuvaeff/yii3-outbox` 1.5.0), so `Processor` claims through `claimReady()`
  and a message whose retry delay has not elapsed is never taken from the table
  ([#22](https://github.com/rasuvaeff/yii3-outbox-db/issues/22)).

  Every `Pending` row used to be claimed and the core wrote the not-yet-due ones
  straight back — two writes per backing-off message per worker iteration, plus
  the row locks, and each one occupied a slot in `batchSize` that a ready
  message could have used, so delivery latency grew with the size of the retry
  queue. The predicate is now one `AND` clause in the claim query.

  No migration and no new index: `idx_<table>_pending` still narrows the scan
  and serves the ordering, and the added disjunction is an `OR` across two
  columns that no index satisfies as a whole.

- `composer test:integration`, and a CI step that runs it on every PHP version
  in the matrix. The Integration suite did already execute in CI, but only
  incidentally: `composer mutation` runs every suite, so a broken query surfaced
  as Infection failing to complete its initial test run, in the one job that
  also needs `pcov`, on one PHP version. `composer build` never touched it, so
  a version-specific SQL failure on 8.3 or 8.5 had nothing to catch it.

### Changed

- Requires `rasuvaeff/yii3-outbox` ^1.5 (was ^1.0): `RetryAwareStorageInterface`
  does not exist below it.
- `ProcessingResult::$skipped` reads `0` against this storage — the messages it
  counted are no longer claimed. Count `Pending` rows with a recent
  `last_attempt_at` to see how many are backing off.
- A message that has spent its attempts is marked `Failed` up to `delaySeconds`
  later than before, since it now waits for a batch that includes it.

## 2.1.0 — 2026-08-20

**Required migration.** `claim()` writes the new `claimed_at` column, so
`M260820000000AddOutboxClaimedAt` must run **before** the new code is deployed.
See [`UPGRADE.md`](UPGRADE.md) — it also explains what the first
`releaseStaleClaims()` call does to rows stuck from before the upgrade.

### Added

- `DbOutboxStorage::findStaleClaims()` and `releaseStaleClaims()`, plus the
  `claimed_at` column they need (migration
  `M260820000000AddOutboxClaimedAt`). A worker killed between `claim()` and the
  finalising write left its rows in `Processing` with no way out: `claimed_by`
  alone cannot tell a fresh claim from an abandoned one, and the API offered no
  way to find or release them, so the operator wrote SQL by hand in production
  ([#19](https://github.com/rasuvaeff/yii3-outbox-db/issues/19)).
- A property over `OutboxRowMapper`: every message the storage writes maps back
  to itself, for any id, type, payload, status, attempt count, aggregate id and
  datetime (including non-UTC input).
- An integration test claiming from two connections to one database — the
  conditional `UPDATE` that makes `claim()` safe for concurrent workers had no
  regression test, because a single connection cannot tell it from a plain
  `SELECT` + `UPDATE`.

### Changed

- `DbOutboxStorage` accepts an optional `Psr\Clock\ClockInterface`, used to
  stamp `claimed_at`. Without one it reads the system clock in UTC.
- `releaseStaleClaims()` repeats the staleness predicate in its `UPDATE`, not
  only in the `SELECT` that picks the ids. The two statements leave a window in
  which a concurrent recovery can release a row and a worker can claim it again;
  updating on the id list alone reset that live claim to `Pending` and handed
  the message to a second worker mid-delivery.
- Both migrations are `final readonly class`, as the package's own style rule
  requires.
- Document the MySQL `TEXT` ceiling on `payload` (65,535 bytes; unbounded on
  PostgreSQL and SQLite), what happens when a payload exceeds it — a failed
  insert that rolls back the business transaction under strict mode, a silent
  truncation that publishes a corrupted payload otherwise — and the one-line
  `ALTER` for installations that need more. Deliberately not a
  migration: 64 KB is generous for a domain event, and widening the column
  would force a table rebuild on every MySQL installation for a case most never
  hit ([#20](https://github.com/rasuvaeff/yii3-outbox-db/issues/20)).
- Correct the migration/DI warning in both READMEs: configuring the migration
  through a container definition keyed by its own class still has no effect
  (`Injector::make()` resolves by type), but it no longer breaks container
  build — migrations have lived under the package's PSR-4 namespace since 2.0.0,
  so the class autoloads like any other.
- Raise the Infection gate from `minMsi` 85 to 90 (the suite scores 93.6%).
- Development tooling: `rasuvaeff/rector-named-literals` in the rector set,
  `rasuvaeff/property-testing-testo` added, a narrow change filter for the
  mutation job, and a cached property regression corpus.

## 2.0.3 — 2026-08-04

### Fixed

- Require `yiisoft/db-migration` ^2.1, which fixes `setSourceNamespaces()` matching a sibling namespace as a parent (upstream [yiisoft/db-migration#350](https://github.com/yiisoft/db-migration/pull/350)). Drop the manual `Injector::make()` migration workaround from both READMEs.

## 2.0.2 — 2026-08-01

- Docs: the documented `setSourceNamespaces()` migration registration does not
  find the bundled migration and never has — `yiisoft/db-migration` matches the
  PSR-4 map by string prefix and resolves into the core package, so
  `./yii migrate:up` exits 0 having created nothing. Both READMEs now say so and
  give a working `Injector`-based recipe until the upstream fix ships.

## 2.0.1 — 2026-07-26

- Document `claim()`. It is the atomic primitive a worker must use — and the one
  `Processor` calls — but the storage API tables in `README.md`, `README.ru.md`
  and `llms.txt` omitted it entirely, and the worker example showed
  `findPending()` instead. Following the docs gave non-atomic polling: two
  workers pick up the same row and publish it twice.
- Spell out the operational consequences: every claimed message must reach a
  terminal state or it stays `Processing`, and independent consumers sharing one
  outbox must not overlap in their `types` sets.

## 2.0.0 — 2026-07-25

**Breaking.** See [UPGRADE.md](UPGRADE.md) — an installation that already
applied the migration must rewrite one row in the `migration` table.

- The bundled migration moved to `Rasuvaeff\Yii3OutboxDb\Migration\M260611000000CreateOutboxTable`
  (`src/Migration/`, PSR-4 autoloaded) from a global class in `migrations/`.
  Register it with `setSourceNamespaces()` instead of a `vendor/` path. Being
  autoloadable is what makes it safe to reference in DI at all: with the old
  global class, adding any container definition for it made
  `Yiisoft\Di\Container` fatal at build time in every request, because
  `new ReflectionClass()` ran before the migration runner had required the file.
- **The documented way to rename the table never worked.**
  `M...::class => ['__construct()' => ['table' => ...]]` is ignored:
  `yiisoft/db-migration` builds migrations through `Injector::make()`, which
  resolves arguments by name or type from the container and does not read
  definitions keyed by the migration's class — and a scalar `string $table` has
  no type to resolve. Users following the README silently got the default name.
- The table name is now a typed value object that `Injector` *can* resolve,
  built by `config/di.php` from params. One source of truth: the migration and
  `DbOutboxStorage` cannot disagree any more (in 1.x the runtime read params while the
  migration used its own default, so configuring params pointed the runtime at a
  table the migration had never created).
- New `table_prefix` param, prepended to `table` — a single place to keep
  package tables out of the way of an application's own.
- Index names are derived from the table name (`idx_<table>_pending`).
  Unchanged for the default table name; in PostgreSQL, where index names are
  unique per schema rather than per table, a hard-coded name collided between
  two installations sharing a schema.
- `DbOutboxStorage` validates the table name (through the same value object) —
  in 1.x it interpolated whatever string it was given straight into the query
  builder, with no identifier check at all.
- The row mapper's integer check is anchored with `\z` instead of `$`: PCRE's
  `$` also matches before a trailing newline.
- Fix `examples/basic-usage.php`: it created the table with a hand-written
  `CREATE TABLE` that had drifted from the migration (no `claimed_by` column),
  so running it fatalled on the first `claim()`. It now applies the bundled
  migration, which cannot drift.


## 1.0.2 — 2026-06-30

- Add `/benchmarks` and `/Makefile` to `.gitattributes` export-ignore.

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.1 — 2026-06-27

- Migrate test suite from PHPUnit to Testo. Internal change, no public API impact.

## 1.0.0 — 2026-06-12

- `DbOutboxStorage` — `StorageInterface` backed by `yiisoft/db`: `save` (upsert by id), `findPending(array $types, int $limit)` (status + optional type filter, ordered by `created_at`), `markPublished`, `markFailed`, `getById`, plus `deleteByStatus` for housekeeping.
- `OutboxRowMapper` — maps DB rows to `OutboxMessage`, validating status, datetimes and integer columns; throws `InvalidOutboxRowException` on corrupt rows.
- `migrations/M260611000000CreateOutboxTable` — `outbox` table (MergeTree-agnostic SQL) with the `idx_outbox_status_type` index backing the pending poll.
- Yii3 config-plugin: binds `StorageInterface` from `config/di.php`; table name in `config/params.php`.

