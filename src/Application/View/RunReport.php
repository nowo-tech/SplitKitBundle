<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * The result of a resumable maintenance run (member erasure across ledgers, ledger purge): how much was done and
 * whether it finished; an unfinished run is resumed by running it again.
 */
final readonly class RunReport
{
    /**
     * @param int $done ledgers erased, or rows purged
     * @param string|null $failureCode the error code that stopped it (`CONFLICT_001`, ...)
     */
    public function __construct(public int $done, public bool $complete, public ?string $failureCode = null)
    {
    }
}
