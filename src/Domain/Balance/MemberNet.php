<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Balance;

use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * A member ref and its balance, the input of the {@see TransferPlanner}.
 */
final readonly class MemberNet
{
    /**
     * Builds the pair.
     */
    public function __construct(public MemberRef $member, public int $netMinor)
    {
    }
}
