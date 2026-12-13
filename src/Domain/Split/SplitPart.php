<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Split;

use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * One participant of a split input: the member and its value (exact minor amount, basis points or share count; null
 * for an equal split).
 */
final readonly class SplitPart
{
    /**
     * Builds the part.
     */
    public function __construct(public MemberRef $member, public ?int $value = null)
    {
    }
}
