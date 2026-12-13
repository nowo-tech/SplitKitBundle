<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Input;

use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * One participant of an expense input: `value` = exact minor amount, basis points or share count; null for `equal`.
 */
final readonly class ParticipantInput
{
    /**
     * Builds the participant.
     */
    public function __construct(public MemberRef $member, public ?int $value = null)
    {
    }
}
