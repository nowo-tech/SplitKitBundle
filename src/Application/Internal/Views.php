<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Internal;

use Nowo\SplitKitBundle\Application\View\ExpenseView;
use Nowo\SplitKitBundle\Application\View\RevisionView;
use Nowo\SplitKitBundle\Application\View\SettlementView;
use Nowo\SplitKitBundle\Application\View\ShareView;
use Nowo\SplitKitBundle\Domain\Ledger\Expense;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Model\MemberId;

/**
 * Maps facts to views, member ids to the current member refs.
 *
 * @internal
 */
final readonly class Views
{
    /** @var array<string, string> member id ⇒ ref */
    private array $refs;

    /**
     * @param list<Member> $members
     */
    public function __construct(array $members)
    {
        $refs = [];
        foreach ($members as $member) {
            $refs[$member->id->value] = $member->ref->value;
        }
        $this->refs = $refs;
    }

    /**
     * The ref of a member id (the id itself when the member row is gone).
     */
    public function ref(MemberId $member): string
    {
        return $this->refs[$member->value] ?? $member->value;
    }

    /**
     * A revision view; shares in member ref byte order.
     */
    public function revision(ExpenseRevision $revision): RevisionView
    {
        $shares = [];
        foreach ($revision->shares as $share) {
            $shares[] = new ShareView($this->ref($share->member), $share->weight, $share->amountMinor);
        }
        usort($shares, static fn (ShareView $a, ShareView $b): int => strcmp($a->memberRef, $b->memberRef));

        return new RevisionView(
            $revision->revision->value,
            $this->ref($revision->payer),
            $revision->totalMinor,
            $revision->mode,
            $shares,
            $revision->label,
            $revision->occurredOn,
            $revision->externalRef,
            $revision->author->value,
            $revision->createdAt,
            $revision->reason,
        );
    }

    /**
     * An expense view at its current revision. `$latestSettlement`: the highest ledger revision of a still-recorded
     * settlement of the ledger (null: none); `$reasonAfterSettlement`: `audit.require_reason_after_settlement`.
     */
    public function expense(Expense $expense, ExpenseRevision $current, ?int $latestSettlement = null, bool $reasonAfterSettlement = false): ExpenseView
    {
        $later = $latestSettlement !== null && $latestSettlement > $expense->ledgerRevision;

        return new ExpenseView(
            $expense->id->value,
            $expense->status,
            $expense->createdBy->value,
            $expense->createdAt,
            $this->revision($current),
            $expense->voidedAt,
            $expense->voidedBy?->value,
            $expense->voidReason,
            $expense->ledgerRevision,
            $later,
            $later && $reasonAfterSettlement,
        );
    }

    /**
     * A settlement view.
     */
    public function settlement(Settlement $settlement): SettlementView
    {
        return new SettlementView(
            $settlement->id->value,
            $this->ref($settlement->from),
            $this->ref($settlement->to),
            $settlement->amountMinor,
            $settlement->note,
            $settlement->status,
            $settlement->recordedBy->value,
            $settlement->recordedAt,
            $settlement->voidedAt,
            $settlement->voidedBy?->value,
            $settlement->voidReason,
            $settlement->ledgerRevision,
        );
    }
}
