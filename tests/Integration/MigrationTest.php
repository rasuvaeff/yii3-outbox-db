<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests\Integration;

use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;
use Rasuvaeff\Yii3OutboxDb\Migration\M260611000000CreateOutboxTable;
use Rasuvaeff\Yii3OutboxDb\Migration\M260820000000AddOutboxClaimedAt;
use Rasuvaeff\Yii3OutboxDb\Migration\M261003000000AddOutboxPriority;
use Rasuvaeff\Yii3OutboxDb\OutboxTableName;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

#[Test]
#[CoversNothing]
final class MigrationTest
{
    private ConnectionInterface $db;

    private MigrationBuilder $builder;

    #[BeforeTest]
    public function setUp(): void
    {
        $driver = new SqliteDriver(dsn: 'sqlite::memory:');
        $schemaCache = new SchemaCache(psrCache: new MemorySimpleCache());
        $this->db = new SqliteConnection(driver: $driver, schemaCache: $schemaCache);
        $this->db->open();

        $this->builder = new MigrationBuilder(db: $this->db, informer: new NullMigrationInformer());
    }

    #[AfterTest]
    public function tearDown(): void
    {
        $this->db->close();
    }

    public function createsAndDropsOutboxTable(): void
    {
        $migration = new M260611000000CreateOutboxTable();

        $migration->up($this->builder);

        $schema = $this->db->getTableSchema('outbox', true);
        Assert::notNull($schema);

        foreach (['id', 'type', 'payload', 'status', 'created_at', 'attempts', 'last_attempt_at', 'aggregate_id', 'claimed_by'] as $column) {
            Assert::notNull($schema->getColumn($column), "Missing column {$column}");
        }

        Assert::same($schema->getPrimaryKey(), ['id']);

        $migration->down($this->builder);

        Assert::null($this->db->getTableSchema('outbox', true));
    }

    public function createsTableWithCustomName(): void
    {
        (new M260611000000CreateOutboxTable(table: new OutboxTableName('custom_outbox')))->up($this->builder);

        Assert::notNull($this->db->getTableSchema('custom_outbox', true));
        Assert::null($this->db->getTableSchema('outbox', true));
    }

    public function addsAndDropsTheClaimedAtColumn(): void
    {
        (new M260611000000CreateOutboxTable())->up($this->builder);
        $migration = new M260820000000AddOutboxClaimedAt();

        $migration->up($this->builder);

        $schema = $this->db->getTableSchema('outbox', true);
        Assert::notNull($schema);
        Assert::notNull($schema->getColumn('claimed_at'));

        // down() is not exercised here: yiisoft/db-sqlite cannot drop a
        // column at all, so the rollback is a MySQL/PostgreSQL-only path.
        Assert::notNull($this->db->getTableSchema('outbox', true)?->getColumn('claimed_by'));
    }

    public function addsTheClaimedAtColumnToACustomlyNamedTable(): void
    {
        $table = new OutboxTableName('custom_outbox');
        (new M260611000000CreateOutboxTable(table: $table))->up($this->builder);

        (new M260820000000AddOutboxClaimedAt(table: $table))->up($this->builder);

        $schema = $this->db->getTableSchema('custom_outbox', true);
        Assert::notNull($schema);
        Assert::notNull($schema->getColumn('claimed_at'));
    }

    public function addsThePriorityColumnWithDefaultZeroAndTheDescendingIndex(): void
    {
        (new M260611000000CreateOutboxTable())->up($this->builder);
        (new M260820000000AddOutboxClaimedAt())->up($this->builder);
        $this->db->createCommand(sql: "INSERT INTO outbox (id, type, payload, status, created_at, attempts) VALUES ('legacy', 't', '{}', 'pending', '2026-10-03 10:00:00', 0)")->execute();

        (new M261003000000AddOutboxPriority())->up($this->builder);

        Assert::notNull($this->db->getTableSchema('outbox', true)?->getColumn('priority'));
        Assert::same((new DbOutboxStorage(db: $this->db))->getById('legacy')?->getPriority(), 0, 'rows written before the migration get priority 0');
        $indexSql = $this->db->createCommand(sql: "SELECT sql FROM sqlite_master WHERE type = 'index' AND name = 'idx_outbox_priority'")->queryScalar();
        Assert::string($indexSql);
        Assert::true(str_contains($indexSql, '`priority` DESC') || str_contains($indexSql, '"priority" DESC'), $indexSql);
    }

    public function addsThePriorityColumnToACustomlyNamedTable(): void
    {
        $table = new OutboxTableName('custom_outbox');
        (new M260611000000CreateOutboxTable(table: $table))->up($this->builder);

        (new M261003000000AddOutboxPriority(table: $table))->up($this->builder);

        Assert::notNull($this->db->getTableSchema('custom_outbox', true)?->getColumn('priority'));
    }

    public function migratedTableIsUsableByStorage(): void
    {
        (new M260611000000CreateOutboxTable())->up($this->builder);
        (new M260820000000AddOutboxClaimedAt())->up($this->builder);
        (new M261003000000AddOutboxPriority())->up($this->builder);

        $storage = new DbOutboxStorage(db: $this->db);

        $message = OutboxMessage::create(
            type: 'ab.exposure',
            payload: '{}',
            createdAt: new \DateTimeImmutable('2026-06-11 12:00:00'),
        );
        $storage->save($message);

        Assert::count($storage->findPending(), 1);
        Assert::count($storage->claimReady(new \DateTimeImmutable('now', new \DateTimeZone('UTC')), [], 1000), 1);
        Assert::count($storage->findStaleClaims(new \DateTimeImmutable('2099-01-01 00:00:00')), 1);
    }
}
