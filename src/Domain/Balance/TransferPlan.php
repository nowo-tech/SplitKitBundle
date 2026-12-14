<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Balance;

/**
 * The suggested transfers of a ledger (contract section 8.2), sorted by (`from` ref, `to` ref).
 */
final readonly class TransferPlan
{
    /**
     * @param string $algorithm `sk-min-1` (exact) or `sk-greedy-1`
     * @param bool $minimal whether the transfer count is the proven minimum
     * @param list<Transfer> $transfers
     */
    public function __construct(public string $algorithm, public bool $minimal, public array $transfers)
    {
    }
}
