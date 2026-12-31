<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests;

use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3OutboxDb\DbOutboxStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\QueryInterface;
use Yiisoft\Db\QueryBuilder\QueryBuilderInterface;
use Yiisoft\Db\Transaction\TransactionInterface;

use function Rasuvaeff\Understudy\when;

/**
 * Which selects a `skipLocked` claim sends when it finds nothing. SQLite has no
 * such clause; `CrossDatabaseMigrationTest` meets the real servers.
 */
#[Test]
#[Covers(DbOutboxStorage::class)]
final class SkipLockedClaimTest
{
    public function aClaimThatSkippedEverythingLooksAgainWithoutTheLock(): void
    {
        Assert::same($this->locksOfAnEmptyClaim(insideTransaction: false), [['UPDATE SKIP LOCKED'], []]);
    }

    public function insideTheCallersTransactionItLooksOnce(): void
    {
        Assert::same($this->locksOfAnEmptyClaim(insideTransaction: true), [['UPDATE SKIP LOCKED']]);
    }

    /**
     * @return list<array<array-key, mixed>> the FOR clauses of the selects, in order
     */
    private function locksOfAnEmptyClaim(bool $insideTransaction): array
    {
        $locks = [];
        $builder = Understudy::for(QueryBuilderInterface::class);
        when(static fn() => $builder->build(Arg::any()))->answers(static function (Invocation $call) use (&$locks): array {
            $query = $call->args[0];
            \assert($query instanceof QueryInterface);
            $locks[] = $query->getFor();

            return ['SELECT', []];
        });
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->withPhpTypecasting(Arg::any()))->returns($command);
        when(static fn() => $command->queryColumn())->returns([]);
        $transaction = Understudy::for(TransactionInterface::class);
        when(static fn() => $transaction->isActive())->returns(true);
        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns('mysql');
        when(static fn() => $db->getTransaction())->returns($insideTransaction ? $transaction : null);
        when(static fn() => $db->getQueryBuilder())->returns($builder);
        when(static fn() => $db->createCommand(Arg::any(), Arg::any()))->returns($command);
        when(static fn() => $db->transaction(Arg::any(), Arg::any()))->answers(static fn(Invocation $call): mixed => ($call->args[0])());

        $claimed = (new DbOutboxStorage(db: $db, skipLocked: true))->claimReady(new \DateTimeImmutable('2026-06-11 12:00:00'), [], 3);
        Assert::same($claimed, []);

        return $locks;
    }
}
