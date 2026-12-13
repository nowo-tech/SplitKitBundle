<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use Nowo\SplitKitBundle\Domain\Balance\BalanceSheet;

/**
 * The facts that make the balances of a ledger: the current revision of every active expense and every recorded
 * settlement. Input of {@see BalanceSheet::nets()} (`verify`).
 */
final readonly class BalanceFacts
{
    /**
     * @param list<ExpenseRevision> $revisions
     * @param list<Settlement> $settlements
     */
    public function __construct(public array $revisions, public array $settlements)
    {
    }
}
