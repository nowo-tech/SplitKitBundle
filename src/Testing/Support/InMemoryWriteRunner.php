<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Testing\Support;

use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Throwable;

/**
 * A write runner for {@see InMemoryLedgerStore}: runs the unit once and restores the store's state when the unit
 * throws (the atomicity of a database transaction, without locks).
 */
final readonly class InMemoryWriteRunner implements WriteRunnerInterface
{
    /**
     * Builds the runner.
     */
    public function __construct(private InMemoryLedgerStore $store)
    {
    }

    /**
     * {@inheritDoc}
     *
     * @throws Throwable the unit's own exception, after the restore
     */
    public function write(callable $work): mixed
    {
        $state = $this->store->snapshot();
        try {
            return $work();
        } catch (Throwable $e) {
            $this->store->restore($state);

            throw $e;
        }
    }

    /**
     * {@inheritDoc}
     *
     * Runs at once (the in-memory store has no host transaction).
     */
    public function afterCommit(callable $work): void
    {
        $work();
    }
}
