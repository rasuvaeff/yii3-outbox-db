<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\OutboxTesting\ManageableStorageScenario;
use Rasuvaeff\OutboxTesting\StorageContract;
use Rasuvaeff\OutboxTesting\StorageScenario;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;
use Rasuvaeff\Yii3OutboxDb\Migration\M260611000000CreateOutboxTable;
use Rasuvaeff\Yii3OutboxDb\Migration\M260820000000AddOutboxClaimedAt;
use Rasuvaeff\Yii3OutboxDb\Migration\M261003000000AddOutboxPriority;
use Rasuvaeff\Yii3OutboxDb\Migration\M261223000000WidenOutboxPayload;
use Rasuvaeff\Yii3OutboxDb\Migration\M261225000000CompareOutboxKeysByBytes;
use Rasuvaeff\Yii3OutboxDb\OutboxTableName;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The contract of `rasuvaeff/outbox` storages, as `rasuvaeff/outbox-testing`
 * states it, against the table the bundled migrations create — under both
 * policies for an acknowledged row.
 */
#[Test]
#[Covers(DbOutboxStorage::class)]
final class StorageContractTest
{
    #[ExpectNoAssertions]
    #[DataProvider('scenarioProvider')]
    public function meetsTheContract(StorageScenario|ManageableStorageScenario $scenario, bool $deletePublished): void
    {
        $scenario->run(fn(ClockInterface $clock): DbOutboxStorage => new DbOutboxStorage(
            db: $this->migratedDatabase(),
            clock: $clock,
            deletePublished: $deletePublished,
        ));
    }

    /**
     * @return iterable<string, array{StorageScenario|ManageableStorageScenario, bool}>
     */
    public static function scenarioProvider(): iterable
    {
        foreach ([...StorageContract::scenarios(), ...StorageContract::manageableScenarios()] as $name => $scenario) {
            yield $name . ' (keep as Published)' => [$scenario, false];
            yield $name . ' (delete)' => [$scenario, true];
        }
    }

    private function migratedDatabase(): ConnectionInterface
    {
        $db = new SqliteConnection(
            driver: new SqliteDriver(dsn: 'sqlite::memory:'),
            schemaCache: new SchemaCache(psrCache: new MemorySimpleCache()),
        );
        $builder = new MigrationBuilder($db, new NullMigrationInformer());
        $table = new OutboxTableName('outbox');

        (new M260611000000CreateOutboxTable($table))->up($builder);
        (new M260820000000AddOutboxClaimedAt($table))->up($builder);
        (new M261003000000AddOutboxPriority($table))->up($builder);
        (new M261223000000WidenOutboxPayload($table))->up($builder);
        (new M261225000000CompareOutboxKeysByBytes($table))->up($builder);

        return $db;
    }
}
