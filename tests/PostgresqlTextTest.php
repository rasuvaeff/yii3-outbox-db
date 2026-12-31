<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests;

use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

use function Rasuvaeff\Understudy\when;

/**
 * What PostgreSQL does with a text it cannot hold, scripted here;
 * `CrossDatabaseMigrationTest` meets the real server.
 */
#[Test]
#[Covers(DbOutboxStorage::class)]
final class PostgresqlTextTest
{
    /**
     * @param \Closure(DbOutboxStorage): mixed $call
     */
    #[DataProvider('callProvider')]
    public function aNulByteIsRefusedBeforeAnythingIsSent(\Closure $call, bool $deletePublished = false): void
    {
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns('pgsql');
        $thrown = null;

        try {
            $call(new DbOutboxStorage(db: $db, deletePublished: $deletePublished));
        } catch (\InvalidArgumentException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->getMessage(), 'PostgreSQL cannot hold a NUL byte in a text value');
        Assert::same(Understudy::calls(static fn() => $db->transaction(Arg::any(), Arg::any())), []);
        Assert::same(Understudy::calls(static fn() => $db->createQuery()), []);
    }

    /**
     * @return iterable<string, array{0: \Closure(DbOutboxStorage): mixed, 1?: bool}>
     */
    public static function callProvider(): iterable
    {
        $bad = self::message(id: "m\0");
        $now = new \DateTimeImmutable('2026-06-11 12:00:00');

        yield 'save: id' => [static fn(DbOutboxStorage $storage): mixed => $storage->save($bad)];
        yield 'save: type' => [static fn(DbOutboxStorage $storage): mixed => $storage->save(self::message(type: "t\0"))];
        yield 'save: payload' => [static fn(DbOutboxStorage $storage): mixed => $storage->save(self::message(payload: "a\0b"))];
        yield 'save: aggregate id' => [static fn(DbOutboxStorage $storage): mixed => $storage->save(self::message(aggregateId: "u\0"))];
        yield 'saveBatch' => [static fn(DbOutboxStorage $storage): mixed => $storage->saveBatch([self::message(), $bad])];
        yield 'getById' => [static fn(DbOutboxStorage $storage): mixed => $storage->getById("m\0")];
        yield 'findPending: types' => [static fn(DbOutboxStorage $storage): mixed => $storage->findPending(["t\0"])];
        yield 'claimReady: types' => [static fn(DbOutboxStorage $storage): mixed => $storage->claimReady($now, [], 3, ["t\0"])];
        yield 'release' => [static fn(DbOutboxStorage $storage): mixed => $storage->release($bad)];
        yield 'markFailed' => [static fn(DbOutboxStorage $storage): mixed => $storage->markFailed($bad)];
        yield 'requeue' => [static fn(DbOutboxStorage $storage): mixed => $storage->requeue($bad)];
        yield 'markPublishedBatch' => [static fn(DbOutboxStorage $storage): mixed => $storage->markPublishedBatch([self::message(), $bad])];
        yield 'markPublishedBatch, deleting' => [static fn(DbOutboxStorage $storage): mixed => $storage->markPublishedBatch([$bad]), true];
        yield 'deleteByAggregate: ids' => [static fn(DbOutboxStorage $storage): mixed => $storage->deleteByAggregate(['u', "u\0"])];
        yield 'deleteByAggregate: types' => [static fn(DbOutboxStorage $storage): mixed => $storage->deleteByAggregate(['u'], ['t', "t\0"])];
    }

    /**
     * yiisoft/db reports a statement the driver refused without an error as
     * one that touched no row.
     */
    public function aMessagePostgresqlDidNotStoreIsAnError(): void
    {
        Expect::exception(\RuntimeException::class)->withMessage('PostgreSQL did not store the outbox message');

        $this->storageTouching(0, 'pgsql')->save(self::message(payload: "\xFF"));
    }

    public function aStoredMessageIsNoError(): void
    {
        $this->storageTouching(1, 'pgsql')->save(self::message());

        Assert::true(actual: true);
    }

    /**
     * MySQL counts no row for an upsert that leaves the row as it was.
     */
    public function anUnchangedRowOnMysqlIsNoError(): void
    {
        $this->storageTouching(0, 'mysql')->save(self::message(payload: "a\0b"));

        Assert::true(actual: true);
    }

    private function storageTouching(int $rows, string $driver): DbOutboxStorage
    {
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->upsert(Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $command->execute())->returns($rows);
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        when(static fn() => $db->createCommand())->returns($command);

        return new DbOutboxStorage(db: $db);
    }

    private static function message(string $id = 'm-1', string $type = 'order.created', string $payload = '{}', ?string $aggregateId = null): OutboxMessage
    {
        return new OutboxMessage(
            id: $id,
            type: $type,
            payload: $payload,
            status: OutboxStatus::Pending,
            createdAt: new \DateTimeImmutable('2026-06-11 12:00:00'),
            aggregateId: $aggregateId,
        );
    }
}
