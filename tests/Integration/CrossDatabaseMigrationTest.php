<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\OutboxTesting\StorageContract;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;
use Rasuvaeff\Yii3OutboxDb\Migration\M260611000000CreateOutboxTable;
use Rasuvaeff\Yii3OutboxDb\Migration\M260820000000AddOutboxClaimedAt;
use Rasuvaeff\Yii3OutboxDb\Migration\M261003000000AddOutboxPriority;
use Rasuvaeff\Yii3OutboxDb\Migration\M261223000000WidenOutboxPayload;
use Rasuvaeff\Yii3OutboxDb\Migration\M261225000000CompareOutboxKeysByBytes;
use Rasuvaeff\Yii3OutboxDb\Tests\Support\StatementHook;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Db\Profiler\ContextInterface;
use Yiisoft\Db\Profiler\ProfilerInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The bundled migrations are otherwise only ever applied to SQLite, which
 * accepts DDL the other engines reject and cannot run `down()` of the second
 * migration at all (`dropColumn`). This applies both, up and down, and drives
 * the storage through the writes that differ most between engines — the
 * `upsert()` behind `save()`, the multi-row `insertBatch()`, the token claim,
 * the aggregate `stats()` — on MySQL, MariaDB and PostgreSQL. Runs only when
 * `OUTBOX_TEST_DB` names a live server; CI supplies all three.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseMigrationTest
{
    public function migrationsAndStorageWorkOnTheConfiguredDatabase(): void
    {
        $database = getenv('OUTBOX_TEST_DB');

        if (!\in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true)) {
            Assert::true($database === false || $database === '');

            return;
        }

        $db = $this->connection($database);
        $db->open();

        try {
            $db->createCommand('DROP TABLE IF EXISTS outbox')->execute();

            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
            $create = new M260611000000CreateOutboxTable();
            $addClaimedAt = new M260820000000AddOutboxClaimedAt();
            $addPriority = new M261003000000AddOutboxPriority();

            $create->up($builder);
            $addClaimedAt->up($builder);
            $addPriority->up($builder);
            $this->payloadIsWidenedOnceAndNeverNarrowed($database, $db, $builder);
            $this->keysCompareByBytesAfterTheMigration($database, $db, $builder);

            $schema = $db->getTableSchema('outbox', true);
            Assert::notNull($schema);
            Assert::notNull($schema->getColumn('claimed_at'));

            $storage = new DbOutboxStorage(db: $db);

            // upsert: insert, then the same id again with new state
            $message = $this->message('m1', '2026-06-11 12:00:00');
            $storage->save($message);
            $storage->save($message->withAttempt(new \DateTimeImmutable('2026-06-11 12:05:00')));
            Assert::same($storage->getById('m1')?->getAttempts(), 1);

            // multi-row insert
            $storage->saveBatch([
                $this->message('m2', '2026-06-11 12:01:00'),
                $this->message('m3', '2026-06-11 12:02:00'),
            ]);
            Assert::count($storage->findPending(), 3);

            // token claim, then a batch acknowledgement
            $claimed = $storage->claimReady(new \DateTimeImmutable('2026-06-11 12:10:00'), [1 => new \DateTimeImmutable('2026-06-11 12:10:00')], 3, limit: 2);
            Assert::count($claimed, 2);
            Assert::same($claimed[0]->getStatus(), OutboxStatus::Processing);
            $storage->markPublishedBatch($claimed);
            Assert::count($storage->findPending(), 1);

            // Failed -> requeue, decided by the row's status in one UPDATE
            $storage->markFailed($storage->getById('m3') ?? throw new \RuntimeException('m3 missing'));
            Assert::count($storage->findFailed(), 1);
            Assert::true($storage->requeue($storage->getById('m3') ?? throw new \RuntimeException('m3 missing')));
            Assert::false($storage->requeue($storage->getById('m3') ?? throw new \RuntimeException('m3 missing')));

            // aggregate
            $stats = $storage->stats();
            // m1 and m2 published, m3 requeued
            Assert::same([$stats->pending, $stats->processing, $stats->published, $stats->failed], [1, 0, 2, 0]);
            Assert::same($stats->oldestPendingCreatedAt?->format('Y-m-d H:i:s'), '2026-06-11 12:02:00');

            // retention with a threshold
            Assert::same($storage->deleteByStatus(OutboxStatus::Published, new \DateTimeImmutable('2026-06-11 12:00:30')), 1);

            $this->skipLockedClaimsAroundAConcurrentLock($database, $db);
            $this->aClaimThatSkippedEverythingLooksAgainWithoutTheLock($database, $db);
            $this->claimSurvivesACandidateChangedAfterItsSelect($database, $db);
            $this->priorityOrdersTheClaim($db);
            $this->aCollidingBatchIsUndoneAloneInsideATransaction($db);
            $this->aNulByteIsKeptOrRefusedButNeverCut($database, $db);

            $addPriority->down($builder);
            Assert::null($db->getTableSchema('outbox', true)?->getColumn('priority'));
            $addClaimedAt->down($builder);
            Assert::null($db->getTableSchema('outbox', true)?->getColumn('claimed_at'));

            $create->down($builder);
            Assert::null($db->getTableSchema('outbox', true));
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS outbox')->execute();
            $db->close();
        }
    }

    /**
     * The whole storage contract of `rasuvaeff/outbox-testing` on the
     * configured server, under both policies for an acknowledged row. What
     * differs between engines here is what the fences rest on: the row count
     * an `UPDATE` reports, and how a `WHERE` on a nullable `claimed_by`
     * compares.
     */
    public function storageMeetsTheContractOnTheConfiguredDatabase(): void
    {
        $database = getenv('OUTBOX_TEST_DB');

        if (!\in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true)) {
            Assert::true($database === false || $database === '');

            return;
        }

        $db = $this->connection($database);
        $db->open();
        $passed = 0;

        try {
            $db->createCommand('DROP TABLE IF EXISTS outbox')->execute();
            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
            (new M260611000000CreateOutboxTable())->up($builder);
            (new M260820000000AddOutboxClaimedAt())->up($builder);
            (new M261003000000AddOutboxPriority())->up($builder);
            (new M261223000000WidenOutboxPayload())->up($builder);
            (new M261225000000CompareOutboxKeysByBytes())->up($builder);

            foreach ([false, true] as $deletePublished) {
                $factory = static function (ClockInterface $clock) use ($db, $deletePublished): DbOutboxStorage {
                    $db->createCommand()->delete('outbox')->execute();

                    return new DbOutboxStorage(db: $db, deletePublished: $deletePublished);
                };

                foreach ([...StorageContract::scenarios(), ...StorageContract::manageableScenarios()] as $scenario) {
                    $scenario->run($factory);
                    $passed++;
                }
            }
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS outbox')->execute();
            $db->close();
        }

        Assert::same($passed, 86);
    }

    /**
     * With `skipLocked: true` a claim does not wait for rows another
     * transaction holds locked: a second connection locks one pending row
     * with `FOR UPDATE`, and the claim takes the others at once rather than
     * blocking on it (MySQL would wait `innodb_lock_wait_timeout`, 50 s by
     * default). Once the lock is gone the skipped row is claimed normally.
     */
    private function skipLockedClaimsAroundAConcurrentLock(string $database, ConnectionInterface $db): void
    {
        $db->createCommand()->delete('outbox')->execute();
        $storage = new DbOutboxStorage(db: $db, skipLocked: true);
        $storage->saveBatch([
            $this->message('locked', '2026-06-11 12:00:00'),
            $this->message('free-1', '2026-06-11 12:01:00'),
            $this->message('free-2', '2026-06-11 12:02:00'),
        ]);

        $other = $this->connection($database);
        $other->open();
        $lock = $other->beginTransaction();

        try {
            $held = (new Query($other))->select('id')->from('outbox')->where(['id' => 'locked'])->for('UPDATE')->column();
            Assert::same($held, ['locked']);

            $started = microtime(as_float: true);
            $claimed = $storage->claimReady(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), [], 1000, limit: 10);
            $elapsed = microtime(as_float: true) - $started;

            Assert::same(array_map(static fn(OutboxMessage $m): string => $m->getId(), $claimed), ['free-1', 'free-2']);
            Assert::true($elapsed < 5.0, sprintf('claim waited %.1fs on a locked row instead of skipping it', $elapsed));
            Assert::same($storage->getById('locked')?->getStatus(), OutboxStatus::Pending);
        } finally {
            $lock->rollBack();
            $other->close();
        }

        $afterUnlock = $storage->claimReady(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), [], 1000, limit: 10);
        Assert::same(array_map(static fn(OutboxMessage $m): string => $m->getId(), $afterUnlock), ['locked']);
    }

    /**
     * Another worker holds every ready row and lets go right before the second
     * look. Inside the caller's transaction there is no second look.
     */
    private function aClaimThatSkippedEverythingLooksAgainWithoutTheLock(string $database, ConnectionInterface $db): void
    {
        $db->createCommand()->delete('outbox')->execute();
        $storage = new DbOutboxStorage(db: $db, skipLocked: true);
        $storage->saveBatch([$this->message('m-1', '2026-06-11 12:00:00'), $this->message('m-2', '2026-06-11 12:01:00')]);
        $now = new \DateTimeImmutable('2026-06-11 12:10:00');

        $other = $this->connection($database);
        $other->open();
        $lock = $other->beginTransaction();

        try {
            Assert::count((new Query($other))->select('id')->from('outbox')->for('UPDATE')->column(), 2);

            $own = $db->beginTransaction();
            Assert::same($storage->claimReady($now, [], 1000), []);
            $own->rollBack();

            $selects = 0;
            $db->setProfiler(new StatementHook(static function (string $sql) use (&$selects, $lock): void {
                if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'LIMIT') && ++$selects === 2) {
                    $lock->rollBack();
                }
            }));

            Assert::count($storage->claimReady($now, [], 1000), 2);
            Assert::same($selects, 2);
        } finally {
            $db->setProfiler(null);
            $other->close();
        }
    }

    /**
     * Another connection changes a candidate row between the claim's id
     * select and its `UPDATE` — here a competing claimer taking it. Under
     * REPEATABLE READ MariaDB 11.6.2+ (`innodb_snapshot_isolation=ON`, the
     * default) fails that `UPDATE` with error 1020 "Record has changed since
     * last read"; the claim runs under READ COMMITTED so the
     * `status = 'pending'` guard skips the row instead (#40). A profiler is the
     * seam: it sees the claim's UPDATE coming and lets the competitor in
     * first. MySQL and PostgreSQL pass either way — the regression is
     * only observable on MariaDB.
     */
    private function claimSurvivesACandidateChangedAfterItsSelect(string $database, ConnectionInterface $db): void
    {
        $db->createCommand()->delete('outbox')->execute();

        $other = $this->connection($database);
        $other->open();

        try {
            // fires once, right before the claim's UPDATE: by then the
            // candidates have been selected
            $competitor = new class ($other) implements ProfilerInterface {
                public bool $fired = false;

                public function __construct(
                    private readonly ConnectionInterface $other,
                ) {}

                #[\Override]
                public function begin(string $token, array|ContextInterface $context = []): void
                {
                    $sql = \is_array($context) ? $token : (string) ($context->asArray()['sql'] ?? $token);

                    if ($this->fired || !str_starts_with(ltrim($sql), 'UPDATE')) {
                        return;
                    }

                    $this->fired = true;
                    $this->other->createCommand()->update(
                        table: 'outbox',
                        columns: ['status' => OutboxStatus::Processing->value, 'claimed_by' => 'competitor'],
                        condition: ['id' => 'taken'],
                    )->execute();
                }

                #[\Override]
                public function end(string $token, array|ContextInterface $context = []): void {}
            };

            $storage = new DbOutboxStorage(db: $db);
            $storage->saveBatch([
                $this->message('taken', '2026-10-14 11:00:00'),
                $this->message('left-1', '2026-10-14 11:00:01'),
                $this->message('left-2', '2026-10-14 11:00:02'),
            ]);

            $db->setProfiler($competitor);

            try {
                $claimed = $storage->claimReady(new \DateTimeImmutable('2026-10-14 12:00:00'), [], 1000, limit: 10);
            } finally {
                $db->setProfiler(null);
            }

            Assert::true($competitor->fired);
            Assert::same(array_map(static fn(OutboxMessage $m): string => $m->getId(), $claimed), ['left-1', 'left-2']);
            Assert::same((new Query($db))->select('claimed_by')->from('outbox')->where(['id' => 'taken'])->scalar(), 'competitor');
        } finally {
            $other->close();
        }

        $db->createCommand()->delete('outbox')->execute();
    }

    /**
     * The claim order on a real server: `priority DESC, created_at ASC`, with
     * the descending index from `M261003000000AddOutboxPriority` in place.
     */
    private function priorityOrdersTheClaim(ConnectionInterface $db): void
    {
        $db->createCommand()->delete('outbox')->execute();
        $storage = new DbOutboxStorage(db: $db);
        $storage->saveBatch([
            $this->message('p-bulk-old', '2026-10-03 10:00:00'),
            $this->message('p-urgent-new', '2026-10-03 10:00:02', priority: 10),
            $this->message('p-urgent-old', '2026-10-03 10:00:01', priority: 10),
            $this->message('p-bulk-new', '2026-10-03 10:00:03'),
        ]);

        $claimed = $storage->claimReady(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), [], 1000, limit: 3);

        Assert::same(array_map(static fn(OutboxMessage $m): string => $m->getId(), $claimed), ['p-urgent-old', 'p-urgent-new', 'p-bulk-old']);
        Assert::same($storage->getById('p-urgent-old')?->getPriority(), 10);
        $db->createCommand()->delete('outbox')->execute();
    }

    /**
     * `TEXT` ends at 65,535 bytes on MySQL and MariaDB, and `save()` on MariaDB
     * cuts a longer payload without an error, so the payload is read back rather
     * than only written (#37). Leaves the column widened.
     */
    private function payloadIsWidenedOnceAndNeverNarrowed(string $database, ConnectionInterface $db, MigrationBuilder $builder): void
    {
        $widen = new M261223000000WidenOutboxPayload();
        $payloadType = static fn(): ?string => $db->getTableSchema('outbox', true)?->getColumn('payload')?->getDbType();

        if ($database !== 'pgsql') {
            $db->createCommand('ALTER TABLE outbox MODIFY payload MEDIUMTEXT NOT NULL')->execute();
            $widen->up($builder);
            Assert::same($payloadType(), 'mediumtext');
            $db->createCommand('ALTER TABLE outbox MODIFY payload TEXT NOT NULL')->execute();
        }

        $widen->up($builder);
        $widen->down($builder);
        Assert::same($payloadType(), $database === 'pgsql' ? 'text' : 'longtext');
        Assert::true($db->getTableSchema('outbox', true)?->getColumn('payload')?->isNotNull());

        $payload = str_repeat('a', 70_000);
        $storage = new DbOutboxStorage(db: $db);
        $storage->save($this->message('long', '2026-06-11 12:00:00', payload: $payload));
        Assert::true($storage->getById('long')?->getPayload() === $payload);
        $db->createCommand()->delete('outbox')->execute();
    }

    /**
     * A batch that collides inside the caller's transaction is taken back
     * through a savepoint: what the caller wrote before stays, the caller gets
     * the core's exception, and the transaction goes on — on PostgreSQL, where
     * a failed statement would otherwise abort it, as well. Leaves the table
     * empty.
     */
    private function aCollidingBatchIsUndoneAloneInsideATransaction(ConnectionInterface $db): void
    {
        $db->createCommand()->delete('outbox')->execute();
        $storage = new DbOutboxStorage(db: $db);
        $thrown = null;

        $db->transaction(function () use ($storage, &$thrown): void {
            $storage->save($this->message('before', '2026-06-11 12:00:00'));

            try {
                $storage->saveBatch([
                    $this->message('new', '2026-06-11 12:00:01'),
                    $this->message('before', '2026-06-11 12:00:02'),
                ]);
            } catch (DuplicateMessageException $e) {
                $thrown = $e;
            }

            $storage->save($this->message('after', '2026-06-11 12:00:03'));
        });

        Assert::notNull($thrown);
        Assert::same(array_map(static fn(OutboxMessage $m): string => $m->getId(), $storage->findPending()), ['before', 'after']);

        $db->createCommand()->delete('outbox')->execute();
    }

    /**
     * On MySQL and MariaDB a `VARCHAR` compares by the server's collation, so
     * ids, types and aggregate ids that differ only in case were the same
     * (#53). The migration is applied to a table that already holds rows, a
     * second run changes nothing, and a column changed by hand is left alone.
     * Leaves the table empty with the columns changed.
     */
    private function keysCompareByBytesAfterTheMigration(string $database, ConnectionInterface $db, MigrationBuilder $builder): void
    {
        $migration = new M261225000000CompareOutboxKeysByBytes();
        $storage = new DbOutboxStorage(db: $db);
        $types = static fn(): array => array_map(
            static fn(string $column): ?string => $db->getTableSchema('outbox', true)?->getColumn($column)?->getDbType(),
            ['id', 'type', 'aggregate_id'],
        );
        $message = static fn(string $id, string $type, ?string $aggregateId, string $payload): OutboxMessage => new OutboxMessage(
            id: $id,
            type: $type,
            payload: $payload,
            status: OutboxStatus::Pending,
            createdAt: new \DateTimeImmutable('2026-06-11 12:00:00'),
            aggregateId: $aggregateId,
        );

        $storage->save($message('Mail:7', 'Order.Created', 'User:1', 'first'));

        if ($database !== 'pgsql') {
            // before: the second message overwrites the first
            $storage->save($message('mail:7', 'order.created', 'user:1', 'second'));
            Assert::same($storage->stats()->pending, 1);
            Assert::same($storage->getById('Mail:7')?->getPayload(), 'second');

            $db->createCommand('ALTER TABLE outbox MODIFY type varbinary(100) NOT NULL')->execute();
        }

        $migration->up($builder);
        $migration->up($builder);
        $migration->down($builder);

        Assert::same($types(), $database === 'pgsql' ? ['varchar', 'varchar', 'varchar'] : ['varbinary', 'varbinary', 'varbinary']);
        Assert::same($db->getTableSchema('outbox', true)?->getColumn('type')?->getSize(), $database === 'pgsql' ? 255 : 100);
        Assert::same($db->getTableSchema('outbox', true)?->getPrimaryKey(), ['id']);
        Assert::true($db->getTableSchema('outbox', true)?->getColumn('aggregate_id')?->isNotNull() === false);
        // the row written before the change is still there, and only under the id it has
        Assert::notNull($storage->getById('Mail:7'));
        Assert::null($storage->getById('mail:7'));

        $db->createCommand()->delete('outbox')->execute();

        if ($database !== 'pgsql') {
            $db->createCommand('ALTER TABLE outbox MODIFY type varbinary(255) NOT NULL')->execute();
        }

        $storage->save($message('Mail:7', 'Order.Created', 'User:1', 'first'));
        $storage->save($message('mail:7', 'order.created', 'user:1', 'second'));
        Assert::same($storage->stats()->pending, 2);
        Assert::same($storage->getById('Mail:7')?->getPayload(), 'first');
        Assert::same($storage->deleteByAggregate(['user:1']), 1);
        $claimed = $storage->claimReady(new \DateTimeImmutable('2026-06-11 12:10:00'), [1 => new \DateTimeImmutable('2026-06-11 12:10:00')], 3, types: ['order.created'], limit: 5);
        Assert::same($claimed, []);
        Assert::same(\count($storage->claimReady(new \DateTimeImmutable('2026-06-11 12:10:00'), [1 => new \DateTimeImmutable('2026-06-11 12:10:00')], 3, types: ['Order.Created'], limit: 5)), 1);

        $db->createCommand()->delete('outbox')->execute();
    }

    /**
     * PostgreSQL alone cuts a text at the NUL byte, so there it is refused.
     */
    private function aNulByteIsKeptOrRefusedButNeverCut(string $database, ConnectionInterface $db): void
    {
        $storage = new DbOutboxStorage(db: $db);
        $refused = false;

        try {
            $storage->save($this->message('nul', '2026-06-11 12:00:00', payload: "a\0b"));
        } catch (\InvalidArgumentException) {
            $refused = true;
        }

        Assert::same($refused, $database === 'pgsql');
        Assert::same($storage->getById('nul')?->getPayload(), $refused ? null : "a\0b");
    }

    private function message(string $id, string $createdAt, int $priority = 0, string $payload = '{"experiment":"x"}'): OutboxMessage
    {
        return new OutboxMessage(
            id: $id,
            type: 'ab.exposure',
            payload: $payload,
            status: OutboxStatus::Pending,
            createdAt: new \DateTimeImmutable($createdAt),
            priority: $priority,
        );
    }

    private function connection(string $database): ConnectionInterface
    {
        $cache = new SchemaCache(psrCache: new MemorySimpleCache());
        $mysqlPort = $database === 'mariadb'
            ? (getenv('OUTBOX_TEST_MARIADB_PORT') ?: '3307')
            : (getenv('OUTBOX_TEST_MYSQL_PORT') ?: '3306');
        $pgsqlPort = getenv('OUTBOX_TEST_PGSQL_PORT') ?: '5432';

        return $database !== 'pgsql'
            ? new MysqlConnection(
                driver: new MysqlDriver(
                    dsn: sprintf('mysql:host=127.0.0.1;port=%s;dbname=outbox;charset=utf8mb4', $mysqlPort),
                    username: 'root',
                    password: 'outbox',
                ),
                schemaCache: $cache,
            )
            : new PgsqlConnection(
                driver: new PgsqlDriver(
                    dsn: sprintf('pgsql:host=127.0.0.1;port=%s;dbname=outbox', $pgsqlPort),
                    username: 'postgres',
                    password: 'outbox',
                ),
                schemaCache: $cache,
            );
    }
}
