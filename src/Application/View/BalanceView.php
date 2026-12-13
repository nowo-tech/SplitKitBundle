<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use Nowo\SplitKitBundle\Domain\Balance\TransferPlan;

/**
 * The balances of a ledger in member ref byte order and the suggested transfers (contract section 5.3).
 */
final readonly class BalanceView
{
    /**
     * @param list<MemberBalance> $balances
     */
    public function __construct(
        public string $ledgerRef,
        public int $ledgerRevision,
        public string $currency,
        public int $minorUnits,
        public array $balances,
        public TransferPlan $suggested,
    ) {
    }
}
