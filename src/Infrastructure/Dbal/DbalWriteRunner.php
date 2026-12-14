<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitInterface;

use function is_object;

/**
 * A transaction-doctrine write unit (replay after a deadlock, lock-wait timeout or serialization failure; full jitter;
 * `ConcurrencyConflict` after the last attempt, `committed: true` when an attempt had committed) around one DBAL
 * transaction on the bundle's connection (`DoctrineTransactionRunner::forConnection()`: savepoint-aware nesting,
 * leftover levels rolled back, the original exception rethrown). Inside a host transaction the unit runs once, as a
 * nested level. No entity manager is touched ({@see ConnectionOnlyRegistry}).
 *
 * On MySQL / MariaDB a unit that opens its own transaction runs it at READ COMMITTED (`SET TRANSACTION`, next
 * transaction only): its plain reads after the ledger row lock see the latest committed rows (only ever written
 * under that lock) without locking anything, so writers of different ledgers never wait for each other (QSA-1). A
 * unit nested in a host transaction keeps the host's level and uses locking reads.
 *
 * {@see afterCommit()} holds events and audit when the unit joined a host transaction (REQ-ARCH-001 rule 7), through
 * the {@see AfterCommitQueue} of the connection's middleware: dropped if the host rolls back, run after its commit once
 * the connection is back at nesting level 0 (at the next write of the bundle or at the end of the request, command or
 * message; QSA-v-1).
 */
final readonly class DbalWriteRunner implements WriteRunnerInterface
{
    /**
     * @param WriteUnitInterface $writeUnit the bundle's write unit
     * @param TransactionRunnerInterface $transactions `DoctrineTransactionRunner::forConnection()` on the same connection
     * @param Connection $connection the bundle's connection
     * @param AfterCommitQueue|null $afterCommit the queue of the connection's {@see AfterCommit\AfterCommitMiddleware}
     */
    public function __construct(
        private WriteUnitInterface $writeUnit,
        private TransactionRunnerInterface $transactions,
        private Connection $connection,
        private ?AfterCommitQueue $afterCommit = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function write(callable $work): mixed
    {
        // Work of an earlier host transaction that has committed since runs first (only at nesting level 0).
        $this->afterCommit?->drain();

        // @igor-ignore - the write unit only calls the closure (once per attempt) and keeps nothing.
        return $this->writeUnit->run(function () use ($work): mixed {
            if (!$this->connection->isTransactionActive() && $this->isMySql()) {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            return $this->transactions->run($work);
        });
    }

    /**
     * {@inheritDoc}
     */
    public function afterCommit(callable $work): void
    {
        if ($this->connection->isTransactionActive() && $this->afterCommit instanceof AfterCommitQueue) {
            $native = $this->connection->getNativeConnection();
            if (is_object($native) && $this->afterCommit->observes($native)) {
                $this->afterCommit->hold($native, $this->connection, Closure::fromCallable($work));

                return;
            }
        }
        $this->afterCommit?->drain();
        $work();
    }

    /**
     * Whether the connection is MySQL or MariaDB.
     *
     * @throws DbalException
     */
    private function isMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
