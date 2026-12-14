<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SettlementStatus;

/**
 * A payment made outside the app from one member to another (contract section 8.3).
 */
final readonly class Settlement
{
    /** Maximum characters of a note or a void reason. */
    public const TEXT_MAX = 200;

    /**
     * @param int $ledgerRevision the ledger revision the settlement was recorded at (Q-SPL-4)
     *
     * @throws InvalidValueException
     */
    public function __construct(
        public SettlementId $id,
        public LedgerId $ledgerId,
        public MemberId $from,
        public MemberId $to,
        public int $amountMinor,
        public ?string $note,
        public ActorRef $recordedBy,
        public DateTimeImmutable $recordedAt,
        public int $ledgerRevision,
        public SettlementStatus $status = SettlementStatus::Recorded,
        public ?DateTimeImmutable $voidedAt = null,
        public ?ActorRef $voidedBy = null,
        public ?string $voidReason = null,
    ) {
        if ($amountMinor < 1 || $from->equals($to)) {
            throw new InvalidValueException('settlement');
        }
        ExactText::freeText($note, self::TEXT_MAX, 'note');
        ExactText::freeText($voidReason, self::TEXT_MAX, 'reason');
    }

    /**
     * The voided copy.
     *
     * @throws InvalidValueException
     */
    public function voided(ActorRef $by, DateTimeImmutable $at, ?string $reason): self
    {
        return new self($this->id, $this->ledgerId, $this->from, $this->to, $this->amountMinor, $this->note, $this->recordedBy, $this->recordedAt, $this->ledgerRevision, SettlementStatus::Voided, $at, $by, $reason);
    }

    /**
     * A copy with the actor refs that equal `$actor` replaced (erasure).
     */
    public function withActorReplaced(ActorRef $actor, ActorRef $pseudonym): self
    {
        return new self(
            $this->id,
            $this->ledgerId,
            $this->from,
            $this->to,
            $this->amountMinor,
            $this->note,
            $this->recordedBy->equals($actor) ? $pseudonym : $this->recordedBy,
            $this->recordedAt,
            $this->ledgerRevision,
            $this->status,
            $this->voidedAt,
            $this->voidedBy instanceof ActorRef && $this->voidedBy->equals($actor) ? $pseudonym : $this->voidedBy,
            $this->voidReason,
        );
    }

    /**
     * A copy without the note and the void reason (redaction).
     */
    public function withoutTexts(): self
    {
        return new self($this->id, $this->ledgerId, $this->from, $this->to, $this->amountMinor, null, $this->recordedBy, $this->recordedAt, $this->ledgerRevision, $this->status, $this->voidedAt, $this->voidedBy);
    }
}
