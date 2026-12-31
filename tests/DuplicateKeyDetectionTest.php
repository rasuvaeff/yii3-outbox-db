<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests;

use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;

use function Rasuvaeff\Understudy\when;

/**
 * `saveBatch()` turns a collision on the id into the core's
 * `DuplicateMessageException` and passes every other integrity violation on.
 * Each driver reports a collision its own way; the failures are scripted here,
 * and `CrossDatabaseMigrationTest` meets the real ones.
 */
#[Test]
#[Covers(DbOutboxStorage::class)]
final class DuplicateKeyDetectionTest
{
    /**
     * @param array<int, int|string>|null $errorInfo
     */
    #[DataProvider('failureProvider')]
    public function tellsACollisionOnTheIdFromEveryOtherViolation(string $driver, ?array $errorInfo, string $message, bool $duplicate): void
    {
        $failure = new IntegrityException($message, $errorInfo);
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        when(static fn() => $db->transaction(Arg::any()))->throws($failure);
        $thrown = null;

        try {
            (new DbOutboxStorage(db: $db))->saveBatch([$this->message('a'), $this->message('b')]);
        } catch (DuplicateMessageException|IntegrityException $e) {
            $thrown = $e;
        }

        if ($duplicate) {
            Assert::instanceOf($thrown, DuplicateMessageException::class);
            Assert::same($thrown->getPrevious(), $failure);
            // the database says that some row collided, not which one
            Assert::null($thrown->messageId);
        } else {
            Assert::same($thrown, $failure);
        }
    }

    public static function failureProvider(): iterable
    {
        yield 'mysql: duplicate entry' => ['mysql', ['23000', 1062, "Duplicate entry 'a' for key 'PRIMARY'"], '', true];
        yield 'mysql: the number as a string' => ['mysql', ['23000', '1062', ''], '', false];
        yield 'mysql: the error before it' => ['mysql', ['23000', 1061, ''], '', false];
        yield 'mysql: the error after it' => ['mysql', ['23000', 1063, ''], '', false];
        yield 'mysql: a foreign key violation' => ['mysql', ['23000', 1452, ''], '', false];
        yield 'mysql: the words of another driver' => ['mysql', ['23000', 1048, ''], 'UNIQUE constraint failed', false];
        yield 'mysql: no details' => ['mysql', [], '', false];
        yield 'mysql: details unknown' => ['mysql', null, '', false];
        yield 'pgsql: unique violation' => ['pgsql', ['23505', 7, 'ERROR:  duplicate key value violates unique constraint'], '', true];
        yield 'pgsql: not-null violation' => ['pgsql', ['23502', 7, ''], '', false];
        yield 'pgsql: the state as a number' => ['pgsql', [23505, 7, ''], '', false];
        yield 'pgsql: the MySQL number' => ['pgsql', ['23000', 1062, ''], '', false];
        yield 'pgsql: no details' => ['pgsql', [], '', false];
        yield 'sqlite: the primary key' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: outbox.id'], '', true];
        yield 'sqlite: NOT NULL' => ['sqlite', ['23000', 19, 'NOT NULL constraint failed: outbox.type'], '', false];
        yield 'sqlite: locked, the payload quotes a collision' => ['sqlite', ['HY000', 5, 'database is locked'], 'The SQL being executed was: INSERT ... UNIQUE constraint failed', false];
        yield 'sqlite: details unknown' => ['sqlite', null, 'UNIQUE constraint failed', false];
    }

    /**
     * An id twice in the list never reaches the database: the storage can
     * name it, and on PostgreSQL the caller's transaction is not aborted.
     */
    public function anIdTwiceInTheListIsRefusedBeforeAnythingIsSent(): void
    {
        $db = Understudy::for(ConnectionInterface::class);
        $thrown = null;

        try {
            (new DbOutboxStorage(db: $db))->saveBatch([$this->message('a'), $this->message('b'), $this->message('a')]);
        } catch (DuplicateMessageException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->messageId, 'a');
        Assert::same(Understudy::calls(static fn() => $db->transaction(Arg::any())), []);
        Assert::same(Understudy::calls(static fn() => $db->createCommand()), []);
    }

    private function message(string $id): OutboxMessage
    {
        return new OutboxMessage(
            id: $id,
            type: 'order.created',
            payload: '{}',
            status: OutboxStatus::Pending,
            createdAt: new \DateTimeImmutable('2026-06-11 12:00:00'),
        );
    }
}
