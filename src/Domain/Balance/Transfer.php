<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Balance;

use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * One suggested payment: `from` pays `to` the amount.
 */
final readonly class Transfer
{
    /**
     * Builds the transfer.
     */
    public function __construct(public MemberRef $from, public MemberRef $to, public int $amountMinor)
    {
    }
}
