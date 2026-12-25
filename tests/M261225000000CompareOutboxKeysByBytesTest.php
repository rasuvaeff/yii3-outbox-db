<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests;

use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3OutboxDb\Migration\M261225000000CompareOutboxKeysByBytes;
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

use function Rasuvaeff\Understudy\when;

/**
 * Which statement the migration issues, without a server. What the type change
 * does to comparisons is checked by `CrossDatabaseMigrationTest`.
 */
#[Test]
#[Covers(M261225000000CompareOutboxKeysByBytes::class)]
final class M261225000000CompareOutboxKeysByBytesTest
{
    private const array VARCHAR = ['id' => 'varchar', 'type' => 'varchar', 'aggregate_id' => 'varchar'];

    public function changesAllThreeColumnsInOneStatementOnMysql(): void
    {
        Assert::same($this->migrate(driver: 'mysql', schema: self::schema(self::VARCHAR)), [
            'ALTER TABLE `custom_tbl` MODIFY `id` varbinary(255) NOT NULL, MODIFY `type` varbinary(255) NOT NULL, MODIFY `aggregate_id` varbinary(255) NULL',
        ]);
    }

    public function aSchemaQualifiedTableIsQuotedPartByPart(): void
    {
        Assert::same($this->migrate(driver: 'mysql', schema: self::schema(['id' => 'varchar']), table: 'app.custom_tbl'), [
            'ALTER TABLE `app`.`custom_tbl` MODIFY `id` varbinary(255) NOT NULL',
        ]);
    }

    /**
     * @param array<string, string> $types
     */
    #[DataProvider('partlyChangedProvider')]
    public function aColumnAlreadyChangedIsLeftAlone(array $types, string $expected): void
    {
        Assert::same($this->migrate(driver: 'mysql', schema: self::schema($types)), ['ALTER TABLE `custom_tbl` ' . $expected]);
    }

    public static function partlyChangedProvider(): iterable
    {
        yield 'id done by hand' => [
            ['id' => 'varbinary'] + self::VARCHAR,
            'MODIFY `type` varbinary(255) NOT NULL, MODIFY `aggregate_id` varbinary(255) NULL',
        ];
        yield 'only the aggregate left' => [
            ['id' => 'varbinary', 'type' => 'varbinary', 'aggregate_id' => 'varchar'],
            'MODIFY `aggregate_id` varbinary(255) NULL',
        ];
        yield 'a column of another type is not ours to change' => [
            ['type' => 'char'] + self::VARCHAR,
            'MODIFY `id` varbinary(255) NOT NULL, MODIFY `aggregate_id` varbinary(255) NULL',
        ];
    }

    #[DataProvider('untouchedProvider')]
    public function leavesEverythingElseAlone(string $driver, ?TableSchema $schema): void
    {
        Assert::same($this->migrate(driver: $driver, schema: $schema), []);
    }

    public static function untouchedProvider(): iterable
    {
        yield 'pgsql' => ['pgsql', self::schema(self::VARCHAR)];
        yield 'sqlite' => ['sqlite', self::schema(self::VARCHAR)];
        yield 'already binary' => ['mysql', self::schema(['id' => 'varbinary', 'type' => 'varbinary', 'aggregate_id' => 'varbinary'])];
        yield 'no such columns' => ['mysql', new TableSchema(name: 'custom_tbl')];
        yield 'no such table' => ['mysql', null];
    }

    public function downKeepsTheColumns(): void
    {
        $db = Understudy::for(ConnectionInterface::class);

        (new M261225000000CompareOutboxKeysByBytes())->down(new MigrationBuilder(db: $db, informer: new NullMigrationInformer()));

        Assert::same(Understudy::calls(static fn() => $db->createCommand(Arg::any())), []);
    }

    /**
     * @return list<string> the statements executed
     */
    private function migrate(string $driver, ?TableSchema $schema, string $table = 'custom_tbl'): array
    {
        $executed = [];
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->bindValues(Arg::any()))->returns($command);
        when(static fn() => $command->getRawSql())->returns('');

        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        // refresh: true — a cached schema could still describe the old columns
        when(static fn() => $db->getTableSchema($table, true))->returns($schema);
        when(static fn() => $db->createCommand(Arg::any()))->returns($command);

        (new M261225000000CompareOutboxKeysByBytes(table: new OutboxTableName($table)))->up(
            new MigrationBuilder(db: $db, informer: new NullMigrationInformer()),
        );

        foreach (Understudy::calls(static fn() => $db->createCommand(Arg::any())) as $call) {
            $executed[] = (string) $call->arg(0);
        }

        Assert::same(\count(Understudy::calls(static fn() => $command->execute())), \count($executed));

        return $executed;
    }

    /**
     * @param array<string, string> $types column => database type
     */
    private static function schema(array $types): TableSchema
    {
        $schema = new TableSchema(name: 'custom_tbl');

        foreach ($types as $column => $type) {
            $schema->column($column, new StringColumn(dbType: $type));
        }

        return $schema;
    }
}
