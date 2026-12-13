<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Model\MemberStatus;

/**
 * A member and its balance (positive: is owed; negative: owes).
 */
final readonly class MemberBalance
{
    /**
     * Builds the view.
     */
    public function __construct(public string $memberRef, public ?string $label, public MemberStatus $status, public int $netMinor)
    {
    }

    /**
     * The view of a member.
     */
    public static function of(Member $member): self
    {
        return new self($member->ref->value, $member->label, $member->status, $member->netMinor);
    }
}
