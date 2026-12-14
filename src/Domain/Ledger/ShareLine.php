<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\MemberId;

/**
 * One participant's part of an expense revision: the weight given (1 for equal, the amount for exact, basis points,
 * share count) and the amount in minor units.
 */
final readonly class ShareLine
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public MemberId $member, public int $weight, public int $amountMinor)
    {
        if ($weight < 0 || $amountMinor < 0) {
            throw new InvalidValueException('share');
        }
    }
}
