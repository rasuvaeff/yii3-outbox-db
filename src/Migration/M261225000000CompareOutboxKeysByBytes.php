<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Migration;

use Rasuvaeff\Yii3OutboxDb\OutboxTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Makes `id`, `type` and `aggregate_id` compare byte for byte on MySQL and
 * MariaDB, by turning them from `VARCHAR` into `VARBINARY`.
 *
 * A `VARCHAR` there compares by the collation of the server, which ignores
 * case and accents: `Mail:7` and `mail:7` were one message, so the second
 * `save()` overwrote the first; a claim for the type `order.created` handed
 * out `Order.Created` too; `deleteByAggregate(['user:1'])` deleted the
 * messages of `User:1` (#53). PostgreSQL and SQLite always compared bytes.
 *
 * `VARBINARY` rather than a binary collation: no such collation has one name
 * on both servers, and `utf8mb4_bin` still ignores trailing spaces.
 *
 * All three columns change in one `ALTER TABLE`, so the table is rebuilt
 * once. A column that is not a `varchar` — already changed by hand — is left
 * alone. Values that were distinct stay distinct, so the change cannot fail on
 * existing rows.
 *
 * `down()` keeps the columns: back under a collation, messages that differ
 * only in case would collide on the primary key.
 *
 * @api
 */
final readonly class M261225000000CompareOutboxKeysByBytes implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    private const array COLUMNS = [
        'id' => 'varbinary(255) NOT NULL',
        'type' => 'varbinary(255) NOT NULL',
        'aggregate_id' => 'varbinary(255) NULL',
    ];

    public function __construct(
        private OutboxTableName $table = new OutboxTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        $db = $b->getDb();

        if ($db->getDriverName() !== 'mysql') {
            return;
        }

        $schema = $db->getTableSchema($this->table->value, true);
        $changes = [];

        foreach (self::COLUMNS as $column => $definition) {
            if ($schema?->getColumn($column)?->getDbType() === 'varchar') {
                $changes[] = sprintf('MODIFY `%s` %s', $column, $definition);
            }
        }

        if ($changes === []) {
            return;
        }

        $b->execute(sprintf(
            'ALTER TABLE `%s` %s',
            str_replace('.', '`.`', $this->table->value),
            implode(', ', $changes),
        ));
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
