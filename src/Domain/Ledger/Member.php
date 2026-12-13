<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MemberStatus;

/**
 * A member of a ledger with its materialised balance `netMinor` (positive: the group owes the member).
 */
final readonly class Member
{
    /** Maximum characters of a label. */
    public const LABEL_MAX = 120;

    /**
     * @throws InvalidValueException
     */
    public function __construct(
        public MemberId $id,
        public LedgerId $ledgerId,
        public MemberRef $ref,
        public ?string $label,
        public MemberStatus $status,
        public int $netMinor,
        public DateTimeImmutable $joinedAt,
        public ?DateTimeImmutable $leftAt = null,
        public ?DateTimeImmutable $erasedAt = null,
    ) {
        ExactText::freeText($label, self::LABEL_MAX, 'label');
    }

    /**
     * Whether the member may pay or participate.
     */
    public function isActive(): bool
    {
        return $this->status === MemberStatus::Active;
    }

    /**
     * A copy with another balance.
     */
    public function withNet(int $netMinor): self
    {
        return new self($this->id, $this->ledgerId, $this->ref, $this->label, $this->status, $netMinor, $this->joinedAt, $this->leftAt, $this->erasedAt);
    }

    /**
     * A copy with another label.
     */
    public function withLabel(?string $label): self
    {
        return new self($this->id, $this->ledgerId, $this->ref, $label, $this->status, $this->netMinor, $this->joinedAt, $this->leftAt, $this->erasedAt);
    }

    /**
     * A copy with another status (left / rejoined).
     */
    public function withStatus(MemberStatus $status, ?DateTimeImmutable $leftAt): self
    {
        return new self($this->id, $this->ledgerId, $this->ref, $this->label, $status, $this->netMinor, $this->joinedAt, $leftAt, $this->erasedAt);
    }

    /**
     * The erased copy: pseudonymous ref, no label, status `Erased`, balance unchanged.
     */
    public function erased(MemberRef $pseudonym, DateTimeImmutable $at): self
    {
        return new self($this->id, $this->ledgerId, $pseudonym, null, MemberStatus::Erased, $this->netMinor, $this->joinedAt, $this->leftAt, $at);
    }
}
