<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;

use function is_object;
use function preg_match;
use function strtolower;

/**
 * Driver connection of {@see AfterCommitMiddleware}: reports the outermost COMMIT and ROLLBACK to the
 * {@see AfterCommitQueue}, and the savepoint statements DBAL runs for nested levels (`SAVEPOINT`, `RELEASE SAVEPOINT`,
 * `ROLLBACK TO SAVEPOINT`, sent through {@see exec()}), so work held inside a savepoint the host rolls back alone is
 * dropped (QDA-v-1 class). Unquoted names are compared case-insensitively, double-quoted ones as written. Savepoint
 * statements a host sends through a query or a prepared statement are not seen.
 */
final class AfterCommitConnection extends AbstractConnectionMiddleware
{
    /** `SAVEPOINT name`, `RELEASE [SAVEPOINT] name`, `ROLLBACK [WORK] TO [SAVEPOINT] name` (name optionally quoted). */
    private const SAVEPOINT_SQL = '/^\s*(?:(?<set>SAVEPOINT)|(?<release>RELEASE)(?:\s+SAVEPOINT)?|(?<rollback>ROLLBACK)(?:\s+WORK)?\s+TO(?:\s+SAVEPOINT)?)\s+(?<quote>["`]?)(?<name>[^\s"`;]+)\k<quote>\s*;?\s*$/i';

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
     * Runs the statement; a savepoint statement is reported to the queue (a `ROLLBACK TO SAVEPOINT` also when it
     * fails). The affected row count is returned as an int (DBAL 3 and 4).
     */
    public function exec(string $sql): int
    {
        $native = $this->getNativeConnection();
        if (!is_object($native) || preg_match(self::SAVEPOINT_SQL, $sql, $match) !== 1) {
            return (int) parent::exec($sql);
        }
        // Unquoted (and MySQL back-ticked) names are case-insensitive; a double-quoted name keeps its case (PostgreSQL).
        $name = $match['quote'] === '"' ? '"' . $match['name'] : strtolower($match['name']);
        if ($match['rollback'] !== '') {
            try {
                return (int) parent::exec($sql);
            } finally {
                $this->queue->rolledBackToSavepoint($native, $name);
            }
        }
        $result = (int) parent::exec($sql);
        if ($match['release'] !== '') {
            $this->queue->savepointReleased($native, $name);
        } else {
            $this->queue->savepointSet($native, $name);
        }

        return $result;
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
