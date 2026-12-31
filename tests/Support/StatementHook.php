<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxDb\Tests\Support;

use Yiisoft\Db\Profiler\ContextInterface;
use Yiisoft\Db\Profiler\ProfilerInterface;

/**
 * Calls back before every statement of a connection, so a test can let a rival
 * in between two statements of one call. What the callback executes itself is
 * not reported.
 */
final class StatementHook implements ProfilerInterface
{
    private bool $busy = false;

    /**
     * @param \Closure(string): void $before gets the SQL about to run
     */
    public function __construct(private readonly \Closure $before) {}

    #[\Override]
    public function begin(string $token, array|ContextInterface $context = []): void
    {
        if ($this->busy) {
            return;
        }

        $this->busy = true;

        try {
            ($this->before)(ltrim($token));
        } finally {
            $this->busy = false;
        }
    }

    #[\Override]
    public function end(string $token, array|ContextInterface $context = []): void {}
}
