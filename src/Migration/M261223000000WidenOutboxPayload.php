<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Migration;

use Rasuvaeff\Yii3OutboxDb\OutboxTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Widens `payload` to `LONGTEXT` on MySQL and MariaDB, where `TEXT` ends at
 * 65,535 bytes.
 *
 * MySQL rejects a longer payload. MariaDB does not, even in strict mode: the
 * upsert behind {@see \Rasuvaeff\Yii3OutboxDb\DbOutboxStorage::save()} is an
 * `INSERT ... SELECT` from a derived table, and there it stores the length
 * modulo 65,536 without an error — 70,000 bytes become 4,464 (#37).
 *
 * Only a `text` column on the MySQL driver is changed. A column already widened
 * by hand is left alone, so nobody pays for a second table rebuild and a
 * `longtext` is never narrowed. PostgreSQL and SQLite do not limit `text`.
 *
 * `down()` keeps the wider column: narrowing it could cut stored data.
 *
 * @api
 */
final readonly class M261223000000WidenOutboxPayload implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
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

        if ($db->getTableSchema($this->table->value, true)?->getColumn('payload')?->getDbType() !== 'text') {
            return;
        }

        $b->alterColumn($this->table->value, 'payload', 'longtext NOT NULL');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
