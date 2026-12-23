<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests;

use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3OutboxDb\Migration\M261223000000WidenOutboxPayload;
use Rasuvaeff\Yii3OutboxDb\OutboxTableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Schema\Column\StringColumn;
use Yiisoft\Db\Schema\TableSchema;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

/**
 * Which columns the migration touches, without a server. What the type change
 * does to real data is checked by `CrossDatabaseMigrationTest`.
 */
#[Test]
#[Covers(M261223000000WidenOutboxPayload::class)]
final class M261223000000WidenOutboxPayloadTest
{
    public function widensATextColumnOfTheConfiguredTableOnMysql(): void
    {
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->alterColumn(Arg::any(), Arg::any(), Arg::any()))->returns($command);

        $this->migrate(driver: 'mysql', schema: self::schema(type: 'text'), command: $command);

        verify(static fn() => $command->alterColumn('custom_tbl', 'payload', 'longtext NOT NULL'), times: 1);
        verify(static fn() => $command->execute(), times: 1);
    }

    #[DataProvider('untouchedProvider')]
    public function leavesEverythingElseAlone(string $driver, ?TableSchema $schema): void
    {
        $command = Understudy::for(CommandInterface::class);

        $this->migrate(driver: $driver, schema: $schema, command: $command);

        verify(static fn() => $command->alterColumn(Arg::any(), Arg::any(), Arg::any()), never: true);
        Assert::same(Understudy::calls(static fn() => $command->execute()), []);
    }

    public static function untouchedProvider(): iterable
    {
        yield 'pgsql' => ['pgsql', self::schema(type: 'text')];
        yield 'sqlite' => ['sqlite', self::schema(type: 'text')];
        yield 'already mediumtext' => ['mysql', self::schema(type: 'mediumtext')];
        yield 'already longtext' => ['mysql', self::schema(type: 'longtext')];
        yield 'no such column' => ['mysql', new TableSchema(name: 'custom_tbl')];
        yield 'no such table' => ['mysql', null];
    }

    private function migrate(string $driver, ?TableSchema $schema, CommandInterface $command): void
    {
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        // refresh: true — a cached schema could still describe the old column
        when(static fn() => $db->getTableSchema('custom_tbl', true))->returns($schema);
        when(static fn() => $db->createCommand())->returns($command);

        (new M261223000000WidenOutboxPayload(table: new OutboxTableName('custom_tbl')))->up(
            new MigrationBuilder(db: $db, informer: new NullMigrationInformer()),
        );
    }

    private static function schema(string $type): TableSchema
    {
        $schema = new TableSchema(name: 'custom_tbl');
        $schema->column('payload', new StringColumn(dbType: $type));

        return $schema;
    }
}
