<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

/**
 * Runs one write unit on the bundle's connection (contract section 9.1): one transaction, replayed after a deadlock,
 * lock wait timeout or serialization failure; a `ConcurrencyConflict` of transaction-contract after the last attempt.
 * Inside a host transaction the unit runs once as a savepoint.
 */
interface WriteRunnerInterface
{
    /**
     * Runs `$work` in a write unit; `$work` re-reads (and locks) what it changes on every attempt.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function write(callable $work): mixed;

    /**
     * Runs `$work` (events, audit) after the commit of the last write: at once when no transaction is open; when the
     * unit joined a host transaction, after the host's outermost commit, once no transaction is open on the connection
     * any more (dropped when the host rolls back; REQ-ARCH-001 rule 7). Never inside a commit.
     *
     * @param callable(): void $work
     */
    public function afterCommit(callable $work): void;
}
