<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;

use function is_object;

/**
 * Driver connection of {@see AfterCommitMiddleware}: reports the outermost COMMIT and ROLLBACK to the
 * {@see AfterCommitQueue} (savepoints are SQL statements and never reach these methods).
 */
final class AfterCommitConnection extends AbstractConnectionMiddleware
{
    /**
     * Wraps a driver connection and registers it with the queue.
     */
    public function __construct(Connection $wrapped, private readonly AfterCommitQueue $queue)
    {
        parent::__construct($wrapped);
        $native = $wrapped->getNativeConnection();
        if (is_object($native)) {
            $queue->observe($native);
        }
    }

    /**
     * Commits, then marks the work held for this connection as committed (it runs later, once DBAL is back at nesting
     * level 0: never inside this driver commit).
     */
    public function commit(): void
    {
        parent::commit();
        $native = $this->getNativeConnection();
        if (is_object($native)) {
            $this->queue->committed($native);
        }
    }

    /**
     * Rolls back and drops the work held for this connection (also when the rollback itself fails).
     */
    public function rollBack(): void
    {
        try {
            parent::rollBack();
        } finally {
            $native = $this->getNativeConnection();
            if (is_object($native)) {
                $this->queue->rolledBack($native);
            }
        }
    }
}
