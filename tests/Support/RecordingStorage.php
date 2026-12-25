<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests\Support;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\ManageableStorageInterface;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStats;
use Rasuvaeff\Outbox\OutboxStatus;

/**
 * An in-memory storage that remembers what `findFailed()` was asked for.
 */
final class RecordingStorage implements ManageableStorageInterface
{
    /** @var list<array{list<string>, int}> */
    public array $findFailedCalls = [];

    private readonly InMemoryStorage $inner;

    public function __construct()
    {
        $this->inner = new InMemoryStorage();
    }

    #[\Override]
    public function findFailed(array $types = [], int $limit = 1000): array
    {
        $this->findFailedCalls[] = [$types, $limit];

        return $this->inner->findFailed($types, $limit);
    }

    #[\Override]
    public function save(OutboxMessage $message): void
    {
        $this->inner->save($message);
    }

    #[\Override]
    public function saveBatch(array $messages): void
    {
        $this->inner->saveBatch($messages);
    }

    #[\Override]
    public function findPending(array $types = [], int $limit = 1000): array
    {
        return $this->inner->findPending($types, $limit);
    }

    #[\Override]
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        return $this->inner->claimReady($now, $readyThresholds, $maxAttempts, $types, $limit);
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        return $this->inner->release($message);
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->inner->markPublished($message);
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        $this->inner->markPublishedBatch($messages);
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        return $this->inner->markFailed($message);
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        return $this->inner->getById($id);
    }

    #[\Override]
    public function stats(): OutboxStats
    {
        return $this->inner->stats();
    }

    #[\Override]
    public function requeue(OutboxMessage $message): bool
    {
        return $this->inner->requeue($message);
    }

    #[\Override]
    public function findStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000): array
    {
        return $this->inner->findStaleClaims($claimedBefore, $limit);
    }

    #[\Override]
    public function releaseStaleClaims(DateTimeImmutable $claimedBefore, int $limit = 1000): int
    {
        return $this->inner->releaseStaleClaims($claimedBefore, $limit);
    }

    #[\Override]
    public function deleteByStatus(OutboxStatus $status, ?DateTimeImmutable $olderThan = null): int
    {
        return $this->inner->deleteByStatus($status, $olderThan);
    }

    #[\Override]
    public function deleteByAggregate(array $aggregateIds, array $types = []): int
    {
        return $this->inner->deleteByAggregate($aggregateIds, $types);
    }
}
