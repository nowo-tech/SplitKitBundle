<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use RuntimeException;

use function in_array;

/**
 * Delegates to an inner runner and throws a lock conflict on the write units listed in `$failOn` (1-based).
 */
final class FailingWriteRunner implements WriteRunnerInterface
{
    private int $calls = 0;

    /**
     * @param list<int> $failOn
     */
    public function __construct(private readonly WriteRunnerInterface $inner, public array $failOn = [])
    {
    }

    public function write(callable $work): mixed
    {
        ++$this->calls;
        if (in_array($this->calls, $this->failOn, true)) {
            throw new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('deadlock'));
        }

        return $this->inner->write($work);
    }

    public function afterCommit(callable $work): void
    {
        $this->inner->afterCommit($work);
    }
}
