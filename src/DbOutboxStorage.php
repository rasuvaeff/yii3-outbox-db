<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb;

use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\ManageableStorageInterface;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStats;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\Yii3OutboxDb\Exception\OutboxWriteOutsideTransactionException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * SQL-backed {@see StorageInterface} and {@see ManageableStorageInterface}.
 *
 * The two kinds of writes the core tells apart are two kinds of statements
 * here. {@see self::save()} and {@see self::saveBatch()} — the application's —
 * insert. Everything a worker writes — {@see self::release()},
 * {@see self::markFailed()}, {@see self::markPublished()},
 * {@see self::markPublishedBatch()} — is an `UPDATE` (or a `DELETE`) with a
 * `WHERE` clause and never creates a row: a message erased or recorded again
 * while it was being delivered does not come back with the worker's outcome.
 *
 * {@see self::claimReady()} writes one random token per call into
 * `claimed_by` and hands it out on every message. `release()` and
 * `markFailed()` put it into their `WHERE`, so a worker whose claim
 * {@see self::releaseStaleClaims()} took away changes nothing and gets
 * `false`. `markPublished()` deliberately ignores it.
 *
 * Whether an acknowledged row stays as `Published` or is deleted is
 * `$deletePublished`, and it governs both `markPublished()` and
 * `markPublishedBatch()` — every producer of acknowledgements then agrees on
 * what the table holds.
 *
 * With `skipLocked: true` the claim selects its candidate ids with
 * `FOR UPDATE SKIP LOCKED`, so two workers claiming at once take disjoint rows
 * without one waiting on the other's row locks. Only a claim that found every
 * ready row locked looks again without it, and waits. MySQL 8+ and PostgreSQL 9.5+
 * only: SQLite has no `FOR` clause and rejects the claim at query time.
 *
 * With `requireTransaction: true` {@see self::save()} and
 * {@see self::saveBatch()} throw {@see OutboxWriteOutsideTransactionException}
 * unless a transaction is open on the connection. The outbox pattern only holds
 * when that write commits with the business row, and this is the cheap way to
 * catch a `record()` that was placed outside the transaction, in the
 * environment where it is cheap to catch: development and CI. A worker calls
 * neither method, so its writes are not subject to it.
 *
 * @api
 */
final readonly class DbOutboxStorage implements ManageableStorageInterface
{
    /**
     * How many times {@see self::claimReady()} chooses candidates before it
     * gives up on a queue where rivals take every one of them first.
     */
    private const int CLAIM_ROUNDS = 100;

    /** The same inside the caller's transaction, where the snapshot may stand still. */
    private const int CLAIM_ROUNDS_IN_A_TRANSACTION = 5;

    private const int MYSQL_DUPLICATE_ENTRY = 1062;

    private const string PGSQL_UNIQUE_VIOLATION = '23505';

    private OutboxRowMapper $mapper;

    private string $table;

    /**
     * @param non-empty-string $table
     * @param bool $deletePublished delete an acknowledged row instead of keeping
     *                              it as `Published`: the table then holds only
     *                              `Pending`/`Processing`/`Failed` rows and needs
     *                              no `deleteByStatus(Published)` purge, at the
     *                              price of the audit trail of what was sent
     * @param bool $requireTransaction throw {@see OutboxWriteOutsideTransactionException}
     *                                 when a message is recorded with no
     *                                 transaction open — see the class description
     * @param bool $skipLocked claim with `FOR UPDATE SKIP LOCKED` (MySQL 8+,
     *                         PostgreSQL 9.5+; not SQLite) — see the class description
     *
     * @throws \InvalidArgumentException when the name is not a valid identifier
     */
    public function __construct(
        private ConnectionInterface $db,
        string $table = 'outbox',
        private bool $deletePublished = false,
        private bool $requireTransaction = false,
        private bool $skipLocked = false,
    ) {
        // validation lives in the value object, so the storage and the bundled
        // migration cannot disagree about what a valid table name is
        $this->table = (new OutboxTableName($table))->value;
        $this->mapper = new OutboxRowMapper();
    }

    /**
     * An upsert by id: the row is inserted, or replaced together with whatever
     * claim it carried.
     */
    #[\Override]
    public function save(OutboxMessage $message): void
    {
        if ($this->requireTransaction && !$this->inTransaction()) {
            throw new OutboxWriteOutsideTransactionException(sprintf(
                'Outbox message "%s" is being recorded outside a transaction; Outbox::record() must run inside the business transaction',
                $message->getId(),
            ));
        }

        $this->refuseLost($this->db->createCommand()->upsert(
            table: $this->table,
            insertColumns: $this->toColumns(message: $message),
        )->execute());
    }

    /**
     * One multi-row `INSERT`. The rows are new by contract — this is what
     * `Outbox::recordMany()` writes — so unlike {@see self::save()} it does not
     * upsert, and a duplicate id is the database's error to raise.
     */
    #[\Override]
    public function saveBatch(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        if ($this->requireTransaction && !$this->inTransaction()) {
            throw new OutboxWriteOutsideTransactionException(sprintf(
                '%d outbox messages are being recorded outside a transaction; Outbox::recordMany() must run inside the business transaction',
                \count($messages),
            ));
        }

        $rows = [];
        $ids = [];

        foreach ($messages as $message) {
            // an id twice in the list: refused before anything is sent, with
            // the id named — the database would only say that some row collided
            if (isset($ids[$message->getId()])) {
                throw new DuplicateMessageException($message->getId());
            }

            $ids[$message->getId()] = true;
            $rows[] = $this->toColumns(message: $message);
        }

        try {
            // A transaction of its own, or a savepoint inside the caller's:
            // a large batch may go out as several statements, and a collision
            // in a later one must take the earlier ones back. On PostgreSQL
            // the savepoint is also what keeps the caller's transaction
            // usable after the failed statement.
            $this->db->transaction(function () use ($rows): void {
                $this->refuseLost($this->db->createCommand()->insertBatch(table: $this->table, rows: $rows)->execute());
            });
        } catch (IntegrityException $failure) {
            if ($this->isDuplicateKey($failure)) {
                throw new DuplicateMessageException(previous: $failure);
            }

            throw $failure;
        }
    }

    /**
     * Whether the failure says "a row with this primary key is already there"
     * and nothing else: an integrity violation is also a NOT NULL or a foreign
     * key one.
     */
    private function isDuplicateKey(IntegrityException $failure): bool
    {
        $errorInfo = $failure->errorInfo ?? [];

        return match ($this->db->getDriverName()) {
            'mysql' => ($errorInfo[1] ?? null) === self::MYSQL_DUPLICATE_ENTRY,
            'pgsql' => ($errorInfo[0] ?? null) === self::PGSQL_UNIQUE_VIOLATION,
            // not the message: yiisoft/db appends the SQL to it, payload included
            default => str_contains((string) ($errorInfo[2] ?? ''), 'UNIQUE constraint failed'),
        };
    }

    #[\Override]
    public function findPending(
        array $types = [],
        int $limit = 1000,
    ): array {
        return $this->findByStatus(OutboxStatus::Pending, $types, $limit);
    }

    #[\Override]
    public function findFailed(
        array $types = [],
        int $limit = 1000,
    ): array {
        return $this->findByStatus(OutboxStatus::Failed, $types, $limit);
    }

    /**
     * One `UPDATE ... WHERE id = :id AND status = 'failed'`: the row's current
     * status decides, not the caller's snapshot, so a message a worker or
     * another operator moved meanwhile is left alone.
     */
    #[\Override]
    public function requeue(OutboxMessage $message): bool
    {
        $this->refuseNul([$message->getId()]);

        $updated = $this->db->createCommand()->update(
            table: $this->table,
            columns: $this->outcomeColumns(OutboxStatus::Pending, 0, null),
            condition: ['id' => $message->getId(), 'status' => OutboxStatus::Failed->value],
        )->execute();

        return $updated > 0;
    }

    #[\Override]
    public function stats(): OutboxStats
    {
        $counts = [
            OutboxStatus::Pending->value => 0,
            OutboxStatus::Processing->value => 0,
            OutboxStatus::Published->value => 0,
            OutboxStatus::Failed->value => 0,
        ];
        $oldestPending = null;

        $rows = (new Query($this->db))
            ->select(['status', 'total' => 'COUNT(*)', 'oldest' => 'MIN(created_at)'])
            ->from($this->table)
            ->groupBy(['status'])
            ->all();

        foreach ($rows as $row) {
            /** @var array<array-key, mixed> $row */
            $status = $this->mapper->extractStatus(row: $row);
            $counts[$status->value] = $this->mapper->extractInt(row: $row, column: 'total');

            if ($status === OutboxStatus::Pending) {
                $oldestPending = $this->mapper->extractNullableDateTime(row: $row, column: 'oldest');
            }
        }

        return new OutboxStats(
            pending: $counts[OutboxStatus::Pending->value],
            processing: $counts[OutboxStatus::Processing->value],
            published: $counts[OutboxStatus::Published->value],
            failed: $counts[OutboxStatus::Failed->value],
            oldestPendingCreatedAt: $oldestPending,
        );
    }

    /**
     * Selects the candidate ids, updates them under a `status = 'pending'`
     * guard with a fresh token, and reads back what the token now marks. The
     * `UPDATE` decides who got a row, so two workers never share one. When a
     * rival took every candidate, the selection is repeated, up to 100 times:
     * an empty answer means the queue had nothing ready, not that the race was
     * lost. Inside the caller's transaction it is repeated up to five times,
     * and there an empty answer may mean either.
     */
    #[\Override]
    public function claimReady(
        \DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        array $types = [],
        int $limit = 1000,
    ): array {
        $this->refuseNul($types);
        $waitedLongEnough = $this->thresholdConditions($readyThresholds);
        // With no thresholds nothing is held back for its delay, and every
        // pending message qualifies: there is no condition to add.
        $ready = $waitedLongEnough === [] ? null : [
            'or',
            // Not an optimisation: an exhausted message can only ever be
            // marked Failed, and the caller can only fail what this method
            // returned. Leave it out and nothing terminates it — it stays
            // Pending forever, invisible to an alert watching Failed.
            ['>=', 'attempts', $maxAttempts],
            ['last_attempt_at' => null],
            ...$waitedLongEnough,
        ];
        // the moment the caller's clock shows, not one read here: the
        // thresholds and the age of a claim are measured by one clock
        $claimedAt = $this->mapper->formatDateTime($now);

        $alone = !$this->inTransaction();

        return $this->db->transaction(function () use ($types, $limit, $ready, $claimedAt, $alone): array {
            $query = (new Query($this->db))
                ->select('id')
                ->from($this->table)
                ->where(condition: ['status' => OutboxStatus::Pending->value])
                ->orderBy(['priority' => SORT_DESC, 'created_at' => SORT_ASC])
                ->limit($limit);

            if ($ready !== null) {
                $query->andWhere($ready);
            }

            if ($types !== []) {
                $query->andWhere(['type' => $types]);
            }

            // Candidates chosen a moment ago may all have gone to a rival by
            // the time the UPDATE runs. An empty answer would then say "the
            // queue is empty" while it is not, so the choice is made again.
            // Inside the caller's transaction the snapshot may never change,
            // and repeating is pointless after a few rounds.
            $rounds = $alone ? self::CLAIM_ROUNDS : self::CLAIM_ROUNDS_IN_A_TRANSACTION;

            for ($round = 0; $round < $rounds; ++$round) {
                $ids = $this->candidates($query, $alone);

                if ($ids === []) {
                    return [];
                }

                $token = bin2hex(random_bytes(8));

                $this->db->createCommand()->update(
                    table: $this->table,
                    columns: [
                        'status' => OutboxStatus::Processing->value,
                        'claimed_by' => $token,
                        'claimed_at' => $claimedAt,
                    ],
                    condition: ['id' => $ids, 'status' => OutboxStatus::Pending->value],
                )->execute();

                $rows = (new Query($this->db))
                    ->from($this->table)
                    ->where(condition: ['claimed_by' => $token, 'status' => OutboxStatus::Processing->value])
                    ->orderBy(['priority' => SORT_DESC, 'created_at' => SORT_ASC])
                    ->all();

                if ($rows === []) {
                    continue;
                }

                $messages = [];

                foreach ($rows as $row) {
                    /** @var array<array-key, mixed> $row */
                    $messages[] = $this->mapper->map(row: $row)->withClaimToken($token);
                }

                return $messages;
            }

            return [];
        }, $this->selectThenUpdateIsolation());
    }

    /**
     * With `skipLocked` rows another worker holds locked are skipped rather
     * than waited for; the `status = 'pending'` guard on the UPDATE of the
     * claim still decides, so the token scheme is unchanged.
     *
     * Nothing unlocked is not nothing ready: to sort, MySQL and MariaDB may
     * lock every row that matches, not only the LIMIT. So a claim that skipped
     * everything looks again without the lock, and its UPDATE waits for that
     * worker. Not inside the caller's transaction: its snapshot would be too
     * old for it.
     *
     * @return array<array-key, mixed>
     */
    private function candidates(Query $query, bool $alone): array
    {
        if (!$this->skipLocked) {
            return $query->column();
        }

        $unlocked = (clone $query)->for('UPDATE SKIP LOCKED')->column();

        return $unlocked === [] && $alone ? $query->column() : $unlocked;
    }

    /**
     * One `UPDATE ... WHERE id = :id AND status = 'processing' AND claimed_by = :token`.
     * The row decides, not the caller's copy: nothing matches once the claim
     * was released as stale, taken over, or the row was deleted or recorded
     * again.
     */
    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        $condition = ['id' => $message->getId(), 'status' => OutboxStatus::Processing->value];
        $token = $message->getClaimToken();

        if ($token !== null) {
            $condition['claimed_by'] = $token;
        }

        return $this->settle($message, OutboxStatus::Pending, $condition);
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->markPublishedBatch([$message]);
    }

    /**
     * No `status = 'processing'` guard and no claim token, on purpose. The
     * acknowledgement comes after a successful delivery, so it is right
     * whatever state the row is in and whoever claimed it since — a guard
     * would only leave a row that `releaseStaleClaims()` put back to `Pending`
     * in place, and that is a guaranteed second delivery.
     *
     * An `UPDATE` (or a `DELETE`) by id all the same: a row that is gone is
     * not created.
     */
    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $ids = array_map(static fn(OutboxMessage $message): string => $message->getId(), $messages);
        $this->refuseNul($ids);

        if ($this->deletePublished) {
            $this->db->createCommand()->delete(table: $this->table, condition: ['id' => $ids])->execute();

            return;
        }

        // One UPDATE per distinct (attempts, last_attempt_at) pair, so each row
        // ends up with the attempts its own message carries. A batch
        // acknowledged by one consumer shares the attempt stamp, so in practice
        // that is one statement.
        /** @var array<int, array<string, non-empty-list<string>>> $batches attempts → last_attempt_at ('' for none) → ids */
        $batches = [];

        foreach ($messages as $message) {
            $batches[$message->getAttempts()][$this->stamp($message) ?? ''][] = $message->getId();
        }

        foreach ($batches as $attempts => $byStamp) {
            foreach ($byStamp as $stamp => $sameStamp) {
                $this->db->createCommand()->update(
                    table: $this->table,
                    columns: $this->outcomeColumns(OutboxStatus::Published, $attempts, $stamp === '' ? null : $stamp),
                    condition: ['id' => $sameStamp],
                )->execute();
            }
        }
    }

    /**
     * One guarded `UPDATE`, as {@see self::release()}. A copy without a claim
     * token — read with {@see self::getById()} or {@see self::findPending()} —
     * fails a row that is `Pending` or `Processing`; nothing fails a row that
     * is `Published` or already `Failed`.
     */
    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        $token = $message->getClaimToken();
        $condition = $token === null
            ? ['id' => $message->getId(), 'status' => [OutboxStatus::Pending->value, OutboxStatus::Processing->value]]
            : ['id' => $message->getId(), 'status' => OutboxStatus::Processing->value, 'claimed_by' => $token];

        return $this->settle($message, OutboxStatus::Failed, $condition);
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        $this->refuseNul([$id]);

        $row = (new Query($this->db))
            ->from($this->table)
            ->where(condition: ['id' => $id])
            ->one();

        if ($row === null) {
            return null;
        }

        /** @var array<array-key, mixed> $row */
        return $this->mapper->map(row: $row);
    }

    /**
     * Messages still `Processing` whose claim is older than `$claimedBefore` —
     * the ones a worker took and never finished, because it was killed, ran out
     * of memory or hit an exception nothing caught.
     *
     * A `Processing` row with no timestamp counts as stale. Two things produce
     * one: a worker from a version that predates the column, and a caller that
     * passed a `Processing` message to {@see self::save()}, which always clears
     * `claimed_by` and `claimed_at`. Neither is owned by a live claim — that is
     * what the missing `claimed_by` says — so releasing them is right in both
     * cases.
     */
    #[\Override]
    public function findStaleClaims(
        \DateTimeImmutable $claimedBefore,
        int $limit = 1000,
    ): array {
        $messages = [];

        foreach ($this->staleQuery($claimedBefore)->limit($limit)->all() as $row) {
            /** @var array<array-key, mixed> $row */
            $messages[] = $this->mapper->map(row: $row);
        }

        return $messages;
    }

    /**
     * Puts stale claims back to `Pending` so the next claim picks them up, and
     * returns how many rows were released.
     *
     * Attempts are left untouched: the row does not say whether the worker
     * died before, during or after the delivery. So
     * {@see \Rasuvaeff\Outbox\RetryPolicy} does not cap these returns: a
     * message that kills its worker every time comes back for ever, and holds
     * up the messages claimed with it. Fail it by hand with
     * {@see self::markFailed()}.
     *
     * Run it from a cron or a supervisor hook with a threshold comfortably
     * longer than the slowest batch — releasing a claim a live worker still
     * holds means the message is delivered twice, which the at-least-once
     * contract allows but nobody enjoys. That worker's `release()` and
     * `markFailed()` are refused afterwards; its `markPublished()` still lands.
     */
    #[\Override]
    public function releaseStaleClaims(
        \DateTimeImmutable $claimedBefore,
        int $limit = 1000,
    ): int {
        return $this->db->transaction(function () use ($claimedBefore, $limit): int {
            /** @var list<string> $ids */
            $ids = $this->staleQuery($claimedBefore)->select('id')->limit($limit)->column();

            if ($ids === []) {
                return 0;
            }

            // The staleness predicate is repeated here on purpose. Selecting
            // the ids and updating them are two statements, and between them a
            // concurrent recovery can release a row and a worker can claim it
            // again with a fresh timestamp. Updating on the id list alone would
            // then reset that live claim to Pending and hand the message to a
            // second worker while the first is still delivering it.
            $released = $this->db->createCommand()->update(
                table: $this->table,
                columns: ['status' => OutboxStatus::Pending->value, 'claimed_by' => null, 'claimed_at' => null],
                condition: [
                    'and',
                    ['id' => $ids],
                    ['status' => OutboxStatus::Processing->value],
                    $this->staleCondition($claimedBefore),
                ],
            )->execute();

            return max(0, $released);
        }, $this->selectThenUpdateIsolation());
    }

    /**
     * Deletes every row in the given status — or, with $olderThan, only those
     * created before that moment, so a `Published` purge can keep the recent
     * rows an audit or a deduplication check may still want to see.
     */
    #[\Override]
    public function deleteByStatus(OutboxStatus $status, ?\DateTimeImmutable $olderThan = null): int
    {
        $condition = ['status' => $status->value];

        if ($olderThan !== null) {
            $condition = ['and', $condition, ['<', 'created_at', $this->mapper->formatDateTime($olderThan)]];
        }

        return $this->delete($condition);
    }

    /**
     * One `DELETE ... WHERE aggregate_id IN (...)`, whatever the status. Run
     * it inside the transaction that erases the subject: a message a worker is
     * delivering at that moment may still reach its consumer, but the worker's
     * outcome cannot bring the row back.
     */
    #[\Override]
    public function deleteByAggregate(array $aggregateIds, array $types = []): int
    {
        if ($aggregateIds === []) {
            return 0;
        }

        $this->refuseNul([...$aggregateIds, ...$types]);
        $condition = ['aggregate_id' => $aggregateIds];

        if ($types !== []) {
            $condition['type'] = $types;
        }

        return $this->delete($condition);
    }

    /**
     * @param array<array-key, mixed> $condition
     *
     * @return int<0, max>
     */
    private function delete(array $condition): int
    {
        return max(0, $this->db->createCommand()->delete(table: $this->table, condition: $condition)->execute());
    }

    /**
     * A worker's outcome as one guarded `UPDATE`; false when no row matched.
     *
     * @param array<string, mixed> $condition
     */
    private function settle(OutboxMessage $message, OutboxStatus $status, array $condition): bool
    {
        $this->refuseNul([$message->getId()]);

        $updated = $this->db->createCommand()->update(
            table: $this->table,
            columns: $this->outcomeColumns($status, $message->getAttempts(), $this->stamp($message)),
            condition: $condition,
        )->execute();

        return $updated > 0;
    }

    /**
     * What an outcome writes: the new status, the attempt stamp, and no claim.
     *
     * @return array<string, int|string|null>
     */
    private function outcomeColumns(OutboxStatus $status, int $attempts, ?string $lastAttemptAt): array
    {
        return [
            'status' => $status->value,
            'attempts' => $attempts,
            'last_attempt_at' => $lastAttemptAt,
            'claimed_by' => null,
            'claimed_at' => null,
        ];
    }

    private function stamp(OutboxMessage $message): ?string
    {
        $lastAttemptAt = $message->getLastAttemptAt();

        return $lastAttemptAt === null ? null : $this->mapper->formatDateTime($lastAttemptAt);
    }

    /**
     * PostgreSQL has no NUL byte in a text value, and libpq takes a parameter
     * as a C string: what follows the byte would be dropped without an error,
     * and a payload, an id or an aggregate id would become another one.
     *
     * @param array<array-key, string> $values
     *
     * @throws \InvalidArgumentException when a value has a NUL byte and the database is PostgreSQL
     */
    private function refuseNul(array $values): void
    {
        if ($this->db->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($values as $value) {
            if (str_contains($value, "\0")) {
                throw new \InvalidArgumentException('PostgreSQL cannot hold a NUL byte in a text value');
            }
        }
    }

    /**
     * With emulated prepares pdo_pgsql answers a value that is not valid UTF-8
     * with false instead of an error, and yiisoft/db does not look at the
     * answer. On PostgreSQL an insert or an upsert always counts its rows,
     * so none means that nothing was stored. MySQL counts none for an upsert
     * that changes nothing.
     */
    private function refuseLost(int $affected): void
    {
        if ($affected < 1 && $this->db->getDriverName() === 'pgsql') {
            throw new \RuntimeException('PostgreSQL did not store the outbox message');
        }
    }

    private function inTransaction(): bool
    {
        return $this->db->getTransaction()?->isActive() === true;
    }

    /**
     * @param list<string> $types
     *
     * @return list<OutboxMessage>
     */
    private function findByStatus(OutboxStatus $status, array $types, int $limit): array
    {
        $this->refuseNul($types);

        $query = (new Query($this->db))
            ->from($this->table)
            ->where(condition: ['status' => $status->value])
            ->orderBy(['priority' => SORT_DESC, 'created_at' => SORT_ASC])
            ->limit($limit);

        if ($types !== []) {
            $query->andWhere(['type' => $types]);
        }

        $messages = [];

        foreach ($query->all() as $row) {
            /** @var array<array-key, mixed> $row */
            $messages[] = $this->mapper->map(row: $row);
        }

        return $messages;
    }

    private function staleQuery(\DateTimeImmutable $claimedBefore): Query
    {
        return (new Query($this->db))
            ->from($this->table)
            ->where(condition: ['status' => OutboxStatus::Processing->value])
            ->andWhere($this->staleCondition($claimedBefore))
            ->orderBy(['priority' => SORT_DESC, 'created_at' => SORT_ASC]);
    }

    /**
     * @return array{0: string, 1: array{claimed_at: null}, 2: array{0: string, 1: string, 2: string}}
     */
    private function staleCondition(\DateTimeImmutable $claimedBefore): array
    {
        return [
            'or',
            ['claimed_at' => null],
            ['<', 'claimed_at', $this->mapper->formatDateTime($claimedBefore)],
        ];
    }

    /**
     * The isolation level for a transaction that selects ids and then updates
     * them under a guard in the `WHERE` clause.
     *
     * Such a transaction never relies on its snapshot: the guard re-checks
     * every row at update time, and a row another connection changed in
     * between is simply not updated. Under InnoDB's default REPEATABLE READ
     * that is still what MySQL does, but MariaDB 11.6.2+ with
     * `innodb_snapshot_isolation=ON` (the default) instead fails the `UPDATE`
     * with error 1020 "Record has changed since last read" as soon as a
     * selected row was changed after the snapshot. READ COMMITTED gives each
     * statement a fresh view, so the guard decides as it was meant to (#40).
     *
     * MySQL-family only. SQLite supports only READ UNCOMMITTED and
     * SERIALIZABLE and throws on anything else; PostgreSQL already defaults to
     * READ COMMITTED, and `yiisoft/db` sets the level before `BEGIN`, where
     * PostgreSQL ignores it.
     */
    private function selectThenUpdateIsolation(): ?string
    {
        return $this->db->getDriverName() === 'mysql' ? TransactionInterface::READ_COMMITTED : null;
    }

    /**
     * The conditions that say a message has waited out the delay after its
     * last attempt, one per key of the map: the threshold of the highest key
     * at or below a message's attempt count applies, and the lowest key covers
     * every smaller count. Empty for an empty map.
     *
     * @param array<int, \DateTimeImmutable> $readyThresholds
     *
     * @return list<array<array-key, mixed>>
     */
    private function thresholdConditions(array $readyThresholds): array
    {
        ksort($readyThresholds);
        $counts = array_keys($readyThresholds);
        $last = \count($counts) - 1;
        $conditions = [];

        foreach ($counts as $index => $count) {
            $condition = ['and'];

            // the first segment has no lower bound, the last no upper one
            if ($index > 0) {
                $condition[] = ['>=', 'attempts', $count];
            }

            if ($index < $last) {
                $condition[] = ['<', 'attempts', $counts[$index + 1]];
            }

            $condition[] = ['<=', 'last_attempt_at', $this->mapper->formatDateTime($readyThresholds[$count])];
            $conditions[] = $condition;
        }

        return $conditions;
    }

    /**
     * @return array<string, int|string|null>
     */
    private function toColumns(OutboxMessage $message): array
    {
        $this->refuseNul([$message->getId(), $message->getType(), $message->getPayload(), $message->getAggregateId() ?? '']);

        return [
            'id' => $message->getId(),
            'type' => $message->getType(),
            'payload' => $message->getPayload(),
            'status' => $message->getStatus()->value,
            'created_at' => $this->mapper->formatDateTime($message->getCreatedAt()),
            'attempts' => $message->getAttempts(),
            'last_attempt_at' => $this->stamp($message),
            'aggregate_id' => $message->getAggregateId(),
            'priority' => $message->getPriority(),
            'claimed_by' => null,
            'claimed_at' => null,
        ];
    }
}
