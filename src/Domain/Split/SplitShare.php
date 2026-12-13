<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Split;

use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * One participant of a split result: member, weight used and amount in minor units.
 */
final readonly class SplitShare
{
    /**
     * Builds the share.
     */
    public function __construct(public MemberRef $member, public int $weight, public int $amountMinor)
    {
    }
}
