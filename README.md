# rasuvaeff/yii3-outbox-db

[![Stable Version](https://poser.pugx.org/rasuvaeff/yii3-outbox-db/v/stable)](https://packagist.org/packages/rasuvaeff/yii3-outbox-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-outbox-db/downloads)](https://packagist.org/packages/rasuvaeff/yii3-outbox-db)
[![Build](https://github.com/rasuvaeff/yii3-outbox-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-outbox-db/actions)
[![Static analysis](https://github.com/rasuvaeff/yii3-outbox-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-outbox-db/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/yii3-outbox-db/level.svg)](https://shepherd.dev/github/rasuvaeff/yii3-outbox-db)
[![License](https://poser.pugx.org/rasuvaeff/yii3-outbox-db/license)](https://packagist.org/packages/rasuvaeff/yii3-outbox-db)
[Русская версия](README.ru.md)

Database-backed storage for [`rasuvaeff/outbox`](https://github.com/rasuvaeff/outbox).
Durably persists outbox messages in a `yiisoft/db` table so a worker can publish
or export them asynchronously — surviving process restarts and downstream outages.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can use.

## Requirements

- PHP 8.3+
- `rasuvaeff/outbox` ^0.1
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.1 (2.1.0 is where
  `setSourceNamespaces()` finds a vendor migration at all)
- `symfony/console` ^6.4 || ^7.0 — for the three housekeeping commands

## Installation

```bash
composer require rasuvaeff/yii3-outbox-db
```

## Usage

### Migration

Register the bundled migration **by namespace** — no vendor paths:

```php
// config/common/di/migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [[
            'App\\Migration',
            'Rasuvaeff\\Yii3OutboxDb\\Migration',
        ]],
    ],
];
```

```bash
./yii migrate:up
```

`yiisoft/db-migration` resolves the migration through `Injector::make()`, so
it picks up the table-name value object from the container the same way the
storage does — no manual wiring needed beyond `setSourceNamespaces()` above.

Set the table name in params — the same value reaches the migration **and**
`DbOutboxStorage`:

```php
// config/common/params.php
'rasuvaeff/yii3-outbox-db' => [
    'table' => 'my_outbox',
    'table_prefix' => '',   // prepended to `table`; e.g. 'rsv_' → rsv_my_outbox
],
```

Index names follow the table name (`idx_my_outbox_pending`,
`idx_my_outbox_processing`), so two installations can share one PostgreSQL
schema — index names are unique per schema there, not per table.

Migrations, in order:

| Migration | What it does |
|---|---|
| `M260611000000CreateOutboxTable` | creates the table and the pending index |
| `M260820000000AddOutboxClaimedAt` | adds `claimed_at` and the processing index, for stale-claim recovery |
| `M261003000000AddOutboxPriority` | adds `priority` (`SMALLINT NOT NULL DEFAULT 0`) and the `(status, priority DESC, created_at)` index the claim scans |
| `M261223000000WidenOutboxPayload` | MySQL and MariaDB only: widens `payload` from `TEXT` to `LONGTEXT` |
| `M261225000000CompareOutboxKeysByBytes` | MySQL and MariaDB only: turns `id`, `type` and `aggregate_id` into `VARBINARY`, so they compare byte for byte |

`down()` of `M260820000000AddOutboxClaimedAt` and `M261003000000AddOutboxPriority`
works on MySQL and PostgreSQL only — `yiisoft/db-sqlite` cannot drop a column.
`down()` of `M261223000000WidenOutboxPayload` keeps the wider column: narrowing it
could cut stored messages.

`down()` of `M261225000000CompareOutboxKeysByBytes` keeps the binary columns: back under a
collation, messages that differ only in case would collide on the primary key.

#### Ids, types and aggregate ids compare byte for byte

`Mail:7` and `mail:7` are two messages, `Order.Created` and `order.created` are
two types, `User:1` and `user:1` are two aggregates. PostgreSQL and SQLite
always compared this way. On MySQL and MariaDB a `VARCHAR` compares by the
collation of the server, which ignores case and accents, so before
`M261225000000CompareOutboxKeysByBytes` the second `save()` overwrote the first
message, a claim for one type handed out the other, and
`deleteByAggregate()` deleted the other aggregate's messages. The migration
turns the three columns into `VARBINARY`; it rebuilds the table once (see
UPGRADE.md) and skips a column that is no longer a `VARCHAR`.

#### Message priority

Every listing and claim is ordered `priority DESC, created_at ASC`
(`Outbox::record(..., priority: 10)`). Equal
priorities keep the time order, so an installation that never sets one sees no
change. `idx_<table>_priority` is declared with `priority DESC`, which lets the
claim walk pending rows already in claim order and stop at its limit: on
MariaDB 12.2 with 100k pending rows, `EXPLAIN` shows a filesort over the whole
backlog with an ascending `(status, priority, created_at)` index and none with
this one. MySQL 8+, MariaDB 10.8+, PostgreSQL and SQLite honour `DESC` in an
index; older MySQL/MariaDB accept it and sort as before.

The order is strict — no aging — so give a priority above 0 only to low-volume
types. The migration is **mandatory** before deploying the code: every insert
writes `priority` (see UPGRADE.md).

#### Payload size

PostgreSQL has no NUL byte in a text value and would cut the value there. A
payload, id, type or aggregate id with one is refused with
`InvalidArgumentException`. Encode binary data, `serialize()` of an object with
private properties included, with `base64_encode()`.

`payload` is `TEXT` on PostgreSQL and SQLite, where it is unbounded, and
`LONGTEXT` on MySQL and MariaDB. There `TEXT` ends at 65,535 bytes, so
`M261223000000WidenOutboxPayload` widens the column. What an unmigrated table
does with a longer payload:

| Server, strict mode | `Outbox::record()` |
|---|---|
| MySQL | fails with error 1406; your business transaction rolls back with it |
| MariaDB | **stores the length modulo 65,536 without an error**: 70,000 bytes become 4,464, and 65,536 become an empty payload |

MariaDB cuts silently because `save()` is an `INSERT ... SELECT` upsert.
`Outbox::recordMany()` uses a plain `INSERT` and fails there as on MySQL.

The migration changes only a `text` column: one you already widened by hand
stays as it is and is not rebuilt. Changing the type rebuilds the table and
blocks writes meanwhile, so purge published messages first and run it at a quiet
time — see [UPGRADE.md](UPGRADE.md). An outbox payload should still carry a
reference, not a blob; `max_allowed_packet` limits it as well.

> **The DI entry point is `MigrationService`, not the migration class.**
> Registering the namespace on `MigrationService::setSourceNamespaces()`, as
> above, is the supported recipe. A definition keyed by the migration itself —
> `M...::class => ['__construct()' => ['table' => ...]]` — has no effect: the
> migration is built by `Injector::make()`, which resolves constructor
> arguments by type from the container and never reads a container definition
> keyed by the class being made. Set the table in params instead; the
> `OutboxTableName` built from them is what `Injector` resolves by type, for
> the migration and the storage alike.

### Recording and processing

```php
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;

$storage = new DbOutboxStorage(db: $connection);          // ConnectionInterface
$outbox = new Outbox(storage: $storage, clock: $clock);

// request path — durable, no network call to the sink
$outbox->record(type: 'ab.exposure', payload: '{"experiment":"checkout"}');

// worker — atomically claim a batch of one consumer's types and process them
$claimed = $storage->claimReady(
    now: $now = $clock->now(),                                 // stamps the claim
    readyThresholds: $policy->readyThresholds($now),           // RetryPolicy from the core
    maxAttempts: $policy->getMaxAttempts(),
    types: ['ab.exposure', 'ab.conversion'],
    limit: 1000,
);
```

### Storage API

| Method | Purpose |
|---|---|
| `save(OutboxMessage)` | the application's write: upsert by `id`. Replaces the row together with whatever claim it carried |
| `saveBatch(list<OutboxMessage>)` | one multi-row `INSERT`; what `Outbox::recordMany()` calls. New rows only: an id already stored, or twice in the list, throws the core's `DuplicateMessageException` and nothing of the batch is recorded. Inside your transaction the batch runs under a savepoint, so the transaction stays usable — on PostgreSQL too |
| `claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000)` | **what a worker calls.** Atomically flips up to `limit` ready `Pending` rows to `Processing` and returns them with a claim token, `priority` DESC then `created_at` ASC |
| `findPending(array $types = [], int $limit = 1000)` | read-only listing of pending rows, optional type filter, same order |
| `release(OutboxMessage): bool` | a worker returns a claimed message to `Pending` with its attempts. One guarded `UPDATE`; `false` when the claim is gone |
| `markFailed(OutboxMessage): bool` | one guarded `UPDATE` to `Failed`; `false` when the claim is gone, or the row is already `Published` or `Failed` |
| `markPublished(OutboxMessage)` | `UPDATE` to `Published` — or `DELETE`, with `deletePublished: true`. Not guarded by the claim |
| `markPublishedBatch(list<OutboxMessage>)` | the same for a whole batch in one statement; what `yii3-outbox-clickhouse` calls |
| `getById(string $id)` | single message or `null` |
| `findFailed(array $types = [], int $limit = 1000)` | `Failed` rows, `priority` DESC then `created_at` ASC |
| `requeue(OutboxMessage)` | one `UPDATE ... WHERE id = ? AND status = 'failed'`: back to `Pending`, attempts and claim cleared. `false` when the row is no longer `Failed` |
| `stats()` | one `GROUP BY status` query → `OutboxStats` |
| `deleteByStatus(OutboxStatus, ?DateTimeImmutable $olderThan = null)` | housekeeping (e.g. purge `Published`), optionally only rows created before `$olderThan`; unnecessary with `deletePublished: true` |
| `deleteByAggregate(list<string> $aggregateIds, list<string> $types = [])` | one `DELETE` of everything the outbox holds about the given aggregates, whatever the status |
| `findStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000)` | rows still `Processing` whose claim is older than the threshold |
| `releaseStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000)` | puts those rows back to `Pending`; returns how many |

`DbOutboxStorage` implements both interfaces of the core: `StorageInterface`
(the first nine methods, for the application and a worker) and
`ManageableStorageInterface` (the rest, for an operator).

#### The backoff never reaches PHP

`Processor` claims through `claimReady()`, so a message whose retry delay has
not elapsed is never taken from the table — rather than claimed, discarded in
PHP and written straight back, two writes per backing-off message per
iteration and a slot of `batchSize` a ready message could have used.

The extra condition is one clause:

```sql
AND (attempts >= :maxAttempts
     OR last_attempt_at IS NULL
     OR last_attempt_at <= :thresholdForItsAttemptCount)
```

`attempts >= :maxAttempts` is not an optimisation. A message out of attempts can
only ever be marked `Failed`, and `Processor` can only fail a message the
storage handed it — filter it out and nothing terminates it: it stays `Pending`
forever, invisible to an alert watching `Failed`.

No migration and no new index come with this. `idx_<table>_pending`
(`status`, `type`, `created_at`) still narrows the scan (since 2.6 the
ordering is served by `idx_<table>_priority`, see [Message priority](#message-priority)); the added disjunction is an `OR` across two columns, which no index
can satisfy as a whole, and it is evaluated on rows the existing index already
selected.

Two things change for an operator:

- `ProcessingResult::$skipped` reads `0` — the messages it used to count are no
  longer claimed. Count `Pending` rows whose `last_attempt_at` is recent if you
  want to know how many are backing off.
- A message that has spent its attempts is marked `Failed` up to
  `delaySeconds` later than before, since it waits for a batch that includes it.

#### `claimReady()` vs `findPending()`

`claimReady()` is the primitive a worker must use, and the one `Processor`
calls. It runs inside a transaction: it selects the ready pending ids, stamps
them `Processing` with a random `claimed_by` token, then re-reads exactly the
rows carrying that token. Two workers polling concurrently therefore never
receive the same message.

`findPending()` is a plain read. Nothing is locked or marked, so two workers
polling it both get the same rows and publish the same message twice. Use it
for dashboards, admin screens and diagnostics — never as a worker's fetch.

Every claimed message must reach an outcome: `markPublished()`, `markFailed()`,
or `release()` to put it back.

#### A worker's outcome never inserts and never overrides

`save()` is the application's write. Everything a worker writes is an `UPDATE`
(or a `DELETE`) with a `WHERE`, so two things that used to go wrong no longer
can:

| Situation | Before 3.0 | Now |
|---|---|---|
| `releaseStaleClaims()` took a slow worker's claim, another worker published the message, the slow one then reports a retry or a failure | the row went back to `Pending` or turned `Failed`; with `deletePublished: true` it was created again | `release()` and `markFailed()` return `false`: the claim token in their `WHERE` no longer matches |
| the application deleted a row while a worker was delivering it, and the delivery failed | the row was written back with its old payload | nothing matches the `WHERE`; the row stays deleted |

The token is what `claimReady()` wrote into `claimed_by`; every claimed
`OutboxMessage` carries it (`getClaimToken()`). `markPublished()` ignores it on
purpose — see [below](#acknowledging-a-batch-and-whether-to-keep-what-was-sent).
`Processor` logs a refused outcome as a warning and moves on.

#### Erasing what the outbox holds about a subject

```php
$db->transaction(static function () use ($users, $storage, $userId): void {
    $users->forget($userId);
    $storage->deleteByAggregate([$userId]);                     // every status
    // or only some types: deleteByAggregate([$userId], ['user.exported'])
});
```

A message a worker is delivering at that moment may still reach its consumer.
It cannot come back into the table: the worker's outcome is an `UPDATE` that
finds no row.

**Several workers on MySQL or PostgreSQL: `skipLocked: true`.** The token
scheme is correct with any number of workers, but their claims serialise on
row locks: a worker whose candidate rows overlap with another's waits for that
transaction to finish (on MySQL up to `innodb_lock_wait_timeout`, 50 s by
default) before it learns the rows are gone. With the flag the id select runs
`FOR UPDATE SKIP LOCKED`, so a claim takes whatever is free at once. It waits
only when every ready row is locked: MySQL and MariaDB may lock more rows than
the limit to sort them, so the claim then looks again without the lock. Inside
your own transaction it does not, and may answer with an empty list:

```php
new DbOutboxStorage(db: $connection, skipLocked: true);
// or params: 'skip_locked' => true
```

MySQL 8+ and PostgreSQL 9.5+ only. SQLite has no `FOR` clause and rejects the
claim with `NotSupportedException` at query time — keep the flag off in a
SQLite-backed test environment.

**An empty answer means nothing was ready.** When another worker takes every
row a claim has chosen, `claimReady()` chooses again, up to 100 times. Inside
your own transaction it does so up to five times, because under REPEATABLE READ
the transaction keeps seeing the same rows: there an empty answer may also mean
that other workers were faster.

**Isolation on MySQL and MariaDB.** `claimReady()` and
`releaseStaleClaims()` select ids and then update them under a guard
(`status = 'pending'`, the staleness predicate) that re-checks every row, so
they run their transaction as `READ COMMITTED` on the MySQL driver whatever the
session default is. Under REPEATABLE READ, MariaDB 11.6.2+ with
`innodb_snapshot_isolation=ON` (its default) fails the `UPDATE` with error 1020
"Record has changed since last read" whenever another connection changed a
selected row in between. The level is not set when the call runs inside a
transaction you already opened — `yiisoft/db` cannot change it there. PostgreSQL
already defaults to `READ COMMITTED`; SQLite is left alone. Writes under
`READ COMMITTED` need `binlog_format` `ROW` or `MIXED` (the MySQL and MariaDB
defaults), not `STATEMENT`.

#### Recovering stale claims

A worker killed between `claimReady()` and its outcome — SIGKILL under
supervisor or k8s, an OOM, a daemon timeout — leaves its rows in `Processing`,
and no amount of retry logic brings them back on its own. `claimReady()` stamps
`claimed_at`, so an abandoned claim is distinguishable from a fresh one:

```php
$threshold = $clock->now()->modify('-15 minutes');

// Look first — this is also what a monitoring endpoint should report.
$stuck = $storage->findStaleClaims($threshold);

// Then put them back; they return to Pending without spending an attempt.
$released = $storage->releaseStaleClaims($threshold);
```

Run the release from a cron or a supervisor hook, with a threshold comfortably
longer than the slowest batch: releasing a claim a live worker still holds
means the message is delivered twice, which the at-least-once contract permits
but nobody enjoys. That worker's `release()` and `markFailed()` are refused
afterwards; its `markPublished()` still lands. A `Processing` row with no timestamp counts as stale, whether
it was left by a version predating the column or written by `save()` — which
always clears `claimed_by` along with `claimed_at`. Neither row is held by a
live claim, which is exactly what the missing `claimed_by` says.

**A message that kills its worker.** `releaseStaleClaims()` spends no attempt,
so the retry policy does not stop a message that brings its worker down every
time, by memory for example. It comes back for ever, together with the messages
claimed in the same batch. Its id keeps turning up in `findStaleClaims()`. Fail
it by hand, then release the rest:

```php
$message = $storage->getById($id);

if ($message !== null) {
    $storage->markFailed($message);
}

$storage->releaseStaleClaims($threshold);
```

A smaller batch holds up fewer neighbours; with a batch of one only the message
itself is left stale, which is how to find it.

A growing `Processing` count still deserves an alert; now it also has a cure.
`stats()` is how to read it without SQL:

```php
$stats = $storage->stats();           // one GROUP BY query
$stats->processing;                   // what the alert watches
$stats->failed;                       // what the other alert watches
$stats->oldestPendingAgeSeconds($clock->now());   // how far behind the worker is
```

#### Console commands

Three housekeeping commands — `Console\PurgeOutboxCommand`,
`Console\ReleaseStaleOutboxClaimsCommand`, `Console\RequeueFailedOutboxCommand`
— are registered for `yiisoft/yii-console` (they work in any Symfony Console
application; they take a `ManageableStorageInterface`, which `config/di.php`
binds to `DbOutboxStorage`):

```bash
./yii outbox:release-stale --claimed-before=15m        # the cron above; default 15m, --limit=1000
./yii outbox:purge --older-than=7d                     # Published rows created more than 7 days ago
./yii outbox:purge --status=failed --older-than=30d    # or Failed ones; Pending/Processing are never purged
./yii outbox:requeue --type=order.created --limit=500  # Failed -> Pending with attempts reset; all types by default
```

Ages are `<count><unit>` with `s`, `m`, `h` or `d`; a malformed age or limit
exits `Command::INVALID` without touching a row. Without `--older-than`,
`outbox:purge` deletes every row in the status — the pre-2.4 behaviour.

#### Guarding the transaction in development

The outbox pattern only holds when `record()` runs inside the business
transaction, and nothing can enforce that in production without a cost. In
development and CI the cost is fine:

```php
new DbOutboxStorage(db: $connection, requireTransaction: true);
// or params: 'require_transaction' => true
```

`save()` and `saveBatch()` — what `record()` and `recordMany()` call — then
throw `Exception\OutboxWriteOutsideTransactionException` unless a transaction is
open on the connection. A worker is not affected: it never calls either, its
outcomes go through `release()`, `markFailed()` and `markPublished()`. Recording
an id that already exists is the application's write too, so it needs the
transaction as well.

The `$types` filter lets several consumers — a generic `Processor` and a
specialized exporter — share one outbox. Because `claimReady()` hands each message
to exactly one caller, their type sets must not overlap: a message matching
both is delivered only to whichever worker claimed it first.

#### Acknowledging a batch, and whether to keep what was sent

`markPublished()` is one statement per message. A consumer that delivers a
batch as a unit — `yii3-outbox-clickhouse` writes one bulk insert per group —
acknowledges the whole group through `markPublishedBatch()` instead: one
`UPDATE … WHERE id IN (…)` per distinct attempt stamp, which for a group
acknowledged together is one statement. Each row ends up exactly as
`markPublished()` would have left it.

What happens to an acknowledged row is a constructor flag:

```php
new DbOutboxStorage(db: $connection, deletePublished: true);
// or, through the config-plugin:
'rasuvaeff/yii3-outbox-db' => ['delete_published' => true],
```

| `deletePublished` | Acknowledged row | Housekeeping |
|---|---|---|
| `false` (default) | stays, as `Published` | `deleteByStatus(OutboxStatus::Published)` from a cron |
| `true` | deleted | none: the table holds only `Pending`/`Processing`/`Failed` rows, and the pending index stays small |

The flag governs `markPublished()` too, so `Processor` and a batching exporter
sharing one table agree on what it holds. The price of `true` is the audit
trail of what was sent — observe it at the sink instead (the ClickHouse event
id is the outbox id). At-least-once is unchanged either way: a crash between
the sink write and the acknowledgement leaves the row `Processing`, the
stale-claim release returns it to `Pending`, and it is delivered again and
deduplicated downstream.

The acknowledgement carries no `status = 'processing'` guard and no claim
token on purpose. It runs after a successful delivery, so acknowledging the
row is right whatever state it is in: a row the stale-claim
cron released and a second worker re-claimed is acknowledged by the first
worker's batch all the same, and the second worker's own acknowledgement then
finds nothing to do. A guard would only leave the released row in place — a
guaranteed second delivery.

### Yii3 DI

The config-plugin binds `StorageInterface` and `ManageableStorageInterface` to
one `DbOutboxStorage` from `config/di.php`. The core `rasuvaeff/outbox` ships no
config, so this backend (or the application) is their single source. Set the
table name in params:

```php
// config/common/params.php
'rasuvaeff/yii3-outbox-db' => [
    'table' => 'outbox',
    'delete_published' => false,    // true: acknowledged rows are deleted, no purge cron needed
    'require_transaction' => false, // true in dev/CI: record() outside a transaction throws
    'skip_locked' => false,         // true on MySQL 8+/PostgreSQL 9.5+ with several workers
],
```

The same file registers `outbox:purge`, `outbox:release-stale` and
`outbox:requeue` under `yiisoft/yii-console`.

## Security

- All values are written through `yiisoft/db` parameterized commands.
- `OutboxRowMapper` validates every column and rejects corrupt rows with
  `InvalidOutboxRowException` — no silent coercion.
- Payloads may contain PII; retention/purging is the application's responsibility
  (`deleteByStatus` helps, `deletePublished: true` removes a row the moment it
  is acknowledged).

## Examples

Runnable scripts live in [`examples/`](examples/).

## Development

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make test-coverage
make mutation
```

The Integration suite runs every scenario of
[`rasuvaeff/outbox-testing`](https://github.com/rasuvaeff/outbox-testing)
against the migrated table, on SQLite and — in the `database-integration` job —
on MySQL, MariaDB and PostgreSQL. See [AGENTS.md](AGENTS.md) for running it
locally.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
