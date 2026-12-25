# Upgrade guide

## 3.x → 4.0

Raise the core with the storage, in one update:

```bash
composer require rasuvaeff/outbox:^1.0 rasuvaeff/yii3-outbox-db:^4.0
```

No migration: the table is unchanged. `rasuvaeff/outbox` 1.0 has its own
UPGRADE.md; what concerns this package:

- **`claimReady()` follows the core's new signature.** If you call the storage
  directly:

  ```php
  // before
  $storage->claimReady($policy->readyThreshold($now), $policy->getMaxAttempts(), $types, $limit);

  // after
  $storage->claimReady($now, $policy->readyThresholds($now), $policy->getMaxAttempts(), $types, $limit);
  ```

  `Processor` does this for you.
- **`DbOutboxStorage` has no `clock` argument.** A claim is stamped with the
  `$now` given to `claimReady()`. Remove `clock:` from the constructor call;
  if you pass arguments by position, `deletePublished` is now the third one.
  The bundled `config/di.php` never passed a clock, so configuration built
  from it needs no change.
- **`saveBatch()` / `Outbox::recordMany()`** throw the core's
  `DuplicateMessageException` for an id already stored or repeated in the
  list, instead of `IntegrityException`, and record nothing of the batch.

## 3.0 → 3.1

### MySQL and MariaDB: compare ids, types and aggregate ids byte for byte

```bash
./yii migrate:up
```

`M261225000000CompareOutboxKeysByBytes` turns `id`, `type` and `aggregate_id` from
`VARCHAR` into `VARBINARY`. It does nothing on PostgreSQL and SQLite, nor to a
column that is no longer a `VARCHAR`. The order against the code deploy does
not matter: the storage code is the same.

All three columns change in one `ALTER TABLE`, which rebuilds the table and its
primary key and blocks writes until it is done, and `Outbox::record()` writes
inside your business transactions. Purge published messages first, then run it
at a quiet time.

What changes for the application: values that differ only in case or accents
stop being the same. If your code relied on that — recording `Order.Created`
and claiming `order.created` — make the spelling match before migrating. Rows
already overwritten by a collision cannot be recovered.

Clients that show a `VARBINARY` as hex (some GUI tools) will show these columns
that way; the values are the same bytes.

## 2.7 → 3.0

No migration: the table is unchanged. Old and new workers can share it during a
rollout; the old ones simply write without the claim check.

### Replace the core package

```bash
composer remove rasuvaeff/yii3-outbox
composer require rasuvaeff/outbox:^0.1 rasuvaeff/yii3-outbox-db:^3.0
```

The two cores cannot be installed together. Rename the namespace
`Rasuvaeff\Yii3Outbox\` to `Rasuvaeff\Outbox\` in your code; class names are the
same. `rasuvaeff/outbox` has its own UPGRADE.md for the core API.

### Calls that changed

| Before | Now |
|---|---|
| `$storage->claim($types, $limit)` | `$storage->claimReady($policy->readyThreshold($now), $policy->getMaxAttempts(), $types, $limit)` |
| `$storage->save($claimed->withStatus(OutboxStatus::Pending))` to give a message back | `$storage->release($claimed)` |
| `$storage->markFailed($message)` returned nothing | returns `bool`; `false` means the claim is gone or the row is already `Published` or `Failed` |
| `$storage instanceof DbOutboxStorage` before `deleteByStatus()`, `findStaleClaims()`, `releaseStaleClaims()` | type-hint `ManageableStorageInterface` |
| `RequeueableStorageInterface`, `StatsAwareStorageInterface` | `ManageableStorageInterface` |
| `DELETE FROM outbox WHERE aggregate_id = …` by hand | `$storage->deleteByAggregate([$aggregateId])` |

Keep the claimed `OutboxMessage` object and pass it, or a `with*()` copy of it,
to `release()` and `markFailed()`: it carries the claim token. A message built
anew or read with `getById()` has none, and is then checked by status only.

### Behaviour to review

- `markPublished()` and `markFailed()` no longer create a missing row. Code that
  relied on them to insert must call `save()` first.
- `require_transaction: true`: recording an id that already exists outside a
  transaction now throws too.
- An application that binds its own `StorageInterface` (a decorator, a test
  double) must bind `ManageableStorageInterface` as well if the console commands
  or its own maintenance code should go through it.

## 2.6 → 2.7

### MySQL and MariaDB: widen `payload`

```bash
./yii migrate:up
```

`M261223000000WidenOutboxPayload` changes `payload` from `TEXT` to `LONGTEXT`. It
does nothing on PostgreSQL and SQLite, nor on a column you already widened. The
order against the code deploy does not matter.

The type change rebuilds the table and blocks writes until it is done, and
`Outbox::record()` writes inside your business transactions. Purge published
messages first, then run it at a quiet time.

On MariaDB, messages over 65,535 bytes recorded through `Outbox::record()` were
stored cut, without an error. The migration cannot restore them. A cut payload
that was JSON no longer parses, so this finds the ones still in the table (the
name is `table_prefix` + `table` from params):

```sql
SELECT id, type, status, created_at FROM outbox WHERE NOT JSON_VALID(payload);
```

## 2.5 → 2.6

Adds message priority (`rasuvaeff/yii3-outbox` ^1.8). Every insert writes the
new `priority` column, so the schema change is **mandatory**.

### Run the migration before deploying the new code

```bash
./yii migrate:up
```

`M261003000000AddOutboxPriority` adds `priority SMALLINT NOT NULL DEFAULT 0`
and the `idx_<table>_priority (status, priority DESC, created_at)` index.
Existing rows get priority 0 and keep their order. Workers on the previous
version keep working against the migrated table: their inserts omit the column
and take the default, their claims ignore it.

The reverse order breaks recording: new code inserting into an unmigrated
table fails with `no column named priority` — and since `Outbox::record()` runs
inside your business transaction, that rolls the business write back too. So:

1. deploy the migration and run it;
2. then deploy the code.

On a large table the index build takes time (MySQL/MariaDB build it online,
PostgreSQL locks writes unless you create it `CONCURRENTLY` by hand before
running the migration under the same name).

Nothing calls for a priority: without one every message is 0 and the claim
order is the 2.5 order.

## 2.0 → 2.1

This release adds the `claimed_at` column and the API that uses it. `claim()`
writes that column on every call, so the schema change is **mandatory** — not
optional like a new index would be.

### Run the migration before deploying the new code

```bash
./yii migrate:up
```

`M260820000000AddOutboxClaimedAt` adds `claimed_at` and the
`idx_<table>_processing` index. It is additive: no data is rewritten, and
workers running the previous version keep working against the migrated table
(they simply never write the new column).

The reverse order breaks the outbox: a worker on the new code claiming against
an unmigrated table fails with `table outbox has no column named claimed_at` on
**every** claim, and `Outbox::record()` — which runs inside your business
transaction — is unaffected only because it does not touch that column. So:

1. deploy the migration and run it;
2. then deploy the workers.

If you upgrade in the opposite order, run the migration; nothing is lost, the
claims simply fail until the column exists.

### The first recovery run releases every pre-existing stuck row

Rows already sitting in `Processing` from before the upgrade have no
`claimed_at`. `findStaleClaims()` and `releaseStaleClaims()` treat a NULL
timestamp as stale, so the first call releases all of them back to `Pending`.

That is intended — those rows were left behind by a worker that no longer
exists, and until now nothing could return them. Just be aware of what the
first run does before you schedule it: if any of those messages were in fact
delivered by a worker that died after publishing but before `markPublished()`,
releasing them delivers those messages again. At-least-once delivery already
requires the receiver to deduplicate on the message id; this is the moment that
requirement is exercised.

To look before you leap:

```php
$stuck = $storage->findStaleClaims($clock->now()->modify('-15 minutes'));
```

### Rolling back

`M260820000000AddOutboxClaimedAt::down()` works on MySQL and PostgreSQL.
`yiisoft/db-sqlite` cannot drop a column, so on SQLite the rollback throws
`NotSupportedException` — recreate the table instead.

## 1.x → 2.0

Only for installations still on 1.x. Do these steps first, then the section
above.

The bundled migration moved into the package namespace:

```
M260611000000CreateOutboxTable
→ Rasuvaeff\Yii3OutboxDb\Migration\M260611000000CreateOutboxTable
```

`yiisoft/db-migration` stores the applied migration's class name verbatim in the
`migration` table. Without the two steps below, `migrate:up` sees the namespaced
class as a *new* migration and fails with "table already exists".

### 1. Rewrite the applied migration's name

```sql
UPDATE migration
SET name = 'Rasuvaeff\\Yii3OutboxDb\\Migration\\M260611000000CreateOutboxTable'
WHERE name = 'M260611000000CreateOutboxTable';
```

Run this **before** the first `migrate:up` on 2.0. If you have never applied the
migration, skip it — there is nothing to rename.

### 2. Register by namespace instead of by path

```diff
 MigrationService::class => [
-    'setSourcePaths()' => [[__DIR__ . '/../vendor/rasuvaeff/yii3-outbox-db/migrations']],
+    'setSourceNamespaces()' => [['Rasuvaeff\\Yii3OutboxDb\\Migration']],
 ],
```

The path form no longer resolves: `migrations/` is gone and the class lives
under `src/Migration/`, autoloaded via PSR-4.

### 3. Remove any DI definition of the migration

```diff
-M260611000000CreateOutboxTable::class => [
-    '__construct()' => ['table' => 'my_table'],
-],
```

That recipe was documented in 1.x and **never worked** — the migration is built
by `Injector::make()`, which resolves arguments by type and ignores container
definitions keyed by the migration's class, so the definition has no effect
whatsoever. (In 1.x it was worse than inert: the class lived outside PSR-4 and
the definition took the container down at build time. Since 2.0 the migration
autoloads normally, so a leftover definition is merely dead configuration.)
`MigrationService::setSourceNamespaces()`, shown in step 2, is the supported
entry point.

Set the table name in params instead; the same value now reaches the migration
and `DbOutboxStorage`:

```php
'rasuvaeff/yii3-outbox-db' => [
    'table' => 'my_table',
    'table_prefix' => '',
],
```

### Defaults are unchanged

The default table and index names are exactly what 1.x produced, so 2.0 itself
needed no schema migration — only the `migration` table row above. The
`claimed_at` column arrives with the release covered by the first section.
