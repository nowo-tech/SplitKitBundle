<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\ExpenseStatus;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\Revision;

/**
 * The head of an expense: its current revision and status; the content lives in {@see ExpenseRevision}.
 */
final readonly class Expense
{
    /** Maximum characters of a void reason. */
    public const REASON_MAX = 200;

    /**
     * @param int $ledgerRevision the ledger revision the expense was created at (Q-SPL-4 compares it with settlements)
     *
     * @throws InvalidValueException
     */
    public function __construct(
        public ExpenseId $id,
        public LedgerId $ledgerId,
        public Revision $currentRevision,
        public ExpenseStatus $status,
        public ActorRef $createdBy,
        public DateTimeImmutable $createdAt,
        public int $ledgerRevision,
        public ?DateTimeImmutable $voidedAt = null,
        public ?ActorRef $voidedBy = null,
        public ?string $voidReason = null,
    ) {
        ExactText::freeText($voidReason, self::REASON_MAX, 'reason');
    }

    /**
     * A copy at another revision.
     */
    public function withRevision(Revision $revision): self
    {
        return new self($this->id, $this->ledgerId, $revision, $this->status, $this->createdBy, $this->createdAt, $this->ledgerRevision, $this->voidedAt, $this->voidedBy, $this->voidReason);
    }

    /**
     * The voided copy.
     *
     * @throws InvalidValueException
     */
    public function voided(ActorRef $by, DateTimeImmutable $at, ?string $reason): self
    {
        return new self($this->id, $this->ledgerId, $this->currentRevision, ExpenseStatus::Voided, $this->createdBy, $this->createdAt, $this->ledgerRevision, $at, $by, $reason);
    }

    /**
     * A copy with the actor refs that equal `$actor` replaced (erasure).
     */
    public function withActorReplaced(ActorRef $actor, ActorRef $pseudonym): self
    {
        return new self(
            $this->id,
            $this->ledgerId,
            $this->currentRevision,
            $this->status,
            $this->createdBy->equals($actor) ? $pseudonym : $this->createdBy,
            $this->createdAt,
            $this->ledgerRevision,
            $this->voidedAt,
            $this->voidedBy instanceof ActorRef && $this->voidedBy->equals($actor) ? $pseudonym : $this->voidedBy,
            $this->voidReason,
        );
    }

    /**
     * A copy without the void reason (redaction).
     */
    public function withoutReason(): self
    {
        return new self($this->id, $this->ledgerId, $this->currentRevision, $this->status, $this->createdBy, $this->createdAt, $this->ledgerRevision, $this->voidedAt, $this->voidedBy);
    }
}
