<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\Revision;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;

use function count;

/**
 * One revision of an expense (never edited in place). Invariant: the shares add up to the total.
 */
final readonly class ExpenseRevision
{
    /** Maximum characters of a label. */
    public const LABEL_MAX = 200;

    /** Maximum bytes of an external reference. */
    public const EXTERNAL_REF_MAX = 190;

    /**
     * @param list<ShareLine> $shares
     *
     * @throws InvalidValueException
     */
    public function __construct(
        public ExpenseId $expenseId,
        public Revision $revision,
        public MemberId $payer,
        public int $totalMinor,
        public SplitMode $mode,
        public array $shares,
        public ?string $label,
        public ?string $occurredOn,
        public ?string $externalRef,
        public ActorRef $author,
        public DateTimeImmutable $createdAt,
        public ?string $reason = null,
    ) {
        $sum  = 0;
        $seen = [];
        foreach ($shares as $share) {
            $sum += $share->amountMinor;
            $seen[$share->member->value] = true;
        }
        if ($totalMinor < 1 || $shares === [] || $sum !== $totalMinor || count($seen) !== count($shares)) {
            throw new InvalidValueException('shares');
        }
        ExactText::freeText($label, self::LABEL_MAX, 'label');
        ExactText::freeText($reason, self::LABEL_MAX, 'reason');
        if ($externalRef !== null) {
            ExactText::assert($externalRef, self::EXTERNAL_REF_MAX, 'external_ref');
        }
        if ($occurredOn !== null && !self::isDate($occurredOn)) {
            throw new InvalidValueException('occurred_on');
        }
    }

    /**
     * Whether `$value` is a valid `Y-m-d` calendar date.
     */
    public static function isDate(string $value): bool
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Whether a member is the payer or a participant.
     */
    public function involves(MemberId $member): bool
    {
        if ($this->payer->equals($member)) {
            return true;
        }
        foreach ($this->shares as $share) {
            if ($share->member->equals($member)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A copy with the author replaced when it equals `$actor` (erasure).
     */
    public function withActorReplaced(ActorRef $actor, ActorRef $pseudonym): self
    {
        return new self($this->expenseId, $this->revision, $this->payer, $this->totalMinor, $this->mode, $this->shares, $this->label, $this->occurredOn, $this->externalRef, $this->author->equals($actor) ? $pseudonym : $this->author, $this->createdAt, $this->reason);
    }

    /**
     * A copy without the label and the reason (redaction).
     */
    public function withoutTexts(): self
    {
        return new self($this->expenseId, $this->revision, $this->payer, $this->totalMinor, $this->mode, $this->shares, null, $this->occurredOn, $this->externalRef, $this->author, $this->createdAt);
    }
}
