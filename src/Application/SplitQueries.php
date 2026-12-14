<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application;

use Nowo\SplitKitBundle\Application\Internal\Access;
use Nowo\SplitKitBundle\Application\Internal\Views;
use Nowo\SplitKitBundle\Application\View\BalanceView;
use Nowo\SplitKitBundle\Application\View\ExpenseHistory;
use Nowo\SplitKitBundle\Application\View\ExpenseView;
use Nowo\SplitKitBundle\Application\View\LedgerView;
use Nowo\SplitKitBundle\Application\View\MemberBalance;
use Nowo\SplitKitBundle\Application\View\MemberLedgerExport;
use Nowo\SplitKitBundle\Application\View\Page;
use Nowo\SplitKitBundle\Application\View\SettlementView;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Balance\MemberNet;
use Nowo\SplitKitBundle\Domain\Balance\TransferPlanner;
use Nowo\SplitKitBundle\Domain\Exception\FactNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\SplitKitException;
use Nowo\SplitKitBundle\Domain\Ledger\Expense;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;

use function array_slice;
use function count;

/**
 * The read use cases of a ledger: balances with suggested transfers, expenses, history, settlements (one or a page),
 * and the GDPR export of a member. Every read checks `SPLIT_VIEW` (`ACCESS_001` as "not found"). Reads are not
 * locking: balances are the materialised rows, O(members). Stateless.
 */
final readonly class SplitQueries
{
    /** Default page size of the keyset lists. */
    public const PAGE_SIZE = 50;

    private Access $access;

    /**
     * Builds the service.
     */
    public function __construct(
        private LedgerStoreInterface $store,
        SplitAccessGateInterface $gate,
        SplitActorResolverInterface $actors,
        private SplitKitConfigProviderInterface $config,
    ) {
        $this->access = new Access($store, $gate, $actors);
    }

    /**
     * The ledger.
     *
     * @throws SplitKitException
     */
    public function ledger(LedgerRef $ref, ?SplitContext $context = null): LedgerView
    {
        return LedgerView::of($this->visible($ref, $context));
    }

    /**
     * Balances in member ref byte order and the suggested transfers (Q-SPL-2).
     *
     * @throws SplitKitException
     */
    public function balances(LedgerRef $ref, ?SplitContext $context = null): BalanceView
    {
        $ledger   = $this->visible($ref, $context);
        $balances = [];
        $nets     = [];
        foreach ($this->store->members($ledger->id) as $member) {
            $balances[] = MemberBalance::of($member);
            $nets[]     = new MemberNet($member->ref, $member->netMinor);
        }

        return new BalanceView(
            $ledger->ref->value,
            $ledger->revision->value,
            $ledger->currency->value,
            $ledger->minorUnits->value,
            $balances,
            TransferPlanner::plan($nets, $this->config->settings()->exactMaxMembers),
        );
    }

    /**
     * One expense at its current revision.
     *
     * @throws SplitKitException
     */
    public function expense(LedgerRef $ref, ExpenseId $id, ?SplitContext $context = null): ExpenseView
    {
        $ledger  = $this->visible($ref, $context);
        $expense = $this->store->findExpense($ledger->id, $id) ?? throw new FactNotFoundException('expense');

        return $this->expenseView(new Views($this->store->members($ledger->id)), $expense, $this->store->latestRecordedSettlementRevision($ledger->id));
    }

    /**
     * Expenses, newest first, `$limit` per page (keyset; `$after` = the `next` cursor of the previous page).
     *
     * @throws SplitKitException
     *
     * @return Page<ExpenseView>
     */
    public function expenses(LedgerRef $ref, ?ExpenseId $after = null, int $limit = self::PAGE_SIZE, ?SplitContext $context = null): Page
    {
        $ledger = $this->visible($ref, $context);
        $limit  = max(1, min($limit, 200));
        $views  = new Views($this->store->members($ledger->id));
        $rows   = $this->store->expenses($ledger->id, $after, $limit + 1);
        $latest = $this->store->latestRecordedSettlementRevision($ledger->id);
        $items  = [];
        foreach (array_slice($rows, 0, $limit) as $expense) {
            $items[] = $this->expenseView($views, $expense, $latest);
        }

        return new Page($items, count($rows) > $limit ? $rows[$limit - 1]->id->value : null);
    }

    /**
     * Every revision of an expense, oldest first, with the void data (contract section 12.2).
     *
     * @throws SplitKitException
     */
    public function history(LedgerRef $ref, ExpenseId $id, ?SplitContext $context = null): ExpenseHistory
    {
        $ledger    = $this->visible($ref, $context);
        $expense   = $this->store->findExpense($ledger->id, $id) ?? throw new FactNotFoundException('expense');
        $views     = new Views($this->store->members($ledger->id));
        $revisions = [];
        foreach ($this->store->revisions($id) as $revision) {
            $revisions[] = $views->revision($revision);
        }

        return new ExpenseHistory($this->expenseView($views, $expense, $this->store->latestRecordedSettlementRevision($ledger->id)), $revisions);
    }

    /**
     * One settlement.
     *
     * @throws SplitKitException
     */
    public function settlement(LedgerRef $ref, SettlementId $id, ?SplitContext $context = null): SettlementView
    {
        $ledger     = $this->visible($ref, $context);
        $settlement = $this->store->findSettlement($ledger->id, $id) ?? throw new FactNotFoundException('settlement');

        return (new Views($this->store->members($ledger->id)))->settlement($settlement);
    }

    /**
     * Settlements, newest first (keyset).
     *
     * @throws SplitKitException
     *
     * @return Page<SettlementView>
     */
    public function settlements(LedgerRef $ref, ?SettlementId $after = null, int $limit = self::PAGE_SIZE, ?SplitContext $context = null): Page
    {
        $ledger = $this->visible($ref, $context);
        $limit  = max(1, min($limit, 200));
        $views  = new Views($this->store->members($ledger->id));
        $rows   = $this->store->settlements($ledger->id, $after, $limit + 1);
        $items  = [];
        foreach (array_slice($rows, 0, $limit) as $settlement) {
            $items[] = $views->settlement($settlement);
        }

        return new Page($items, count($rows) > $limit ? $rows[$limit - 1]->id->value : null);
    }

    /**
     * Everything the ledgers hold about a member (GDPR Art. 15 / 20), for the host's DSAR file. Action
     * `ManageMembers` per ledger (host and console code).
     *
     * @throws SplitKitException
     *
     * @return list<MemberLedgerExport>
     */
    public function exportMemberData(MemberRef $member, ?SplitContext $context = null): array
    {
        $context = $this->access->context($context);
        $actor   = $this->access->actor($context);
        $out     = [];
        foreach ($this->store->ledgerIdsOfMember($member) as $ledgerId) {
            $ledger = $this->store->findLedgerById($ledgerId);
            if (!$ledger instanceof Ledger || $ledger->status === LedgerStatus::Purging) {
                continue;
            }
            $members = $this->store->members($ledger->id);
            $this->access->authorize(SplitAction::ManageMembers, $ledger->ref, new SplitSubject(actorMember: Access::actorMember($members, $actor)), $context, $actor);
            foreach ($members as $candidate) {
                if ($candidate->ref->equals($member)) {
                    $out[] = $this->exportLedger($ledger, $candidate, new Views($members));
                }
            }
        }

        return $out;
    }

    /**
     * The export of one ledger.
     */
    private function exportLedger(Ledger $ledger, Member $member, Views $views): MemberLedgerExport
    {
        $revisions = [];
        $after     = null;
        do {
            $page = $this->store->expenses($ledger->id, $after, 200);
            foreach ($page as $expense) {
                foreach ($this->store->revisions($expense->id) as $revision) {
                    if ($revision->involves($member->id)) {
                        $revisions[] = $views->revision($revision);
                    }
                }
                $after = $expense->id;
            }
        } while ($page !== []);
        $settlements = [];
        $after       = null;
        do {
            $page = $this->store->settlements($ledger->id, $after, 200);
            foreach ($page as $settlement) {
                if ($settlement->from->equals($member->id) || $settlement->to->equals($member->id)) {
                    $settlements[] = $views->settlement($settlement);
                }
                $after = $settlement->id;
            }
        } while ($page !== []);

        return new MemberLedgerExport(LedgerView::of($ledger), MemberBalance::of($member), $revisions, $settlements);
    }

    /**
     * The expense view at its current revision, with "has a later settlement" and "reason required" (Q-SPL-4).
     *
     * @throws FactNotFoundException
     */
    private function expenseView(Views $views, Expense $expense, ?int $latestSettlement): ExpenseView
    {
        $current = $this->store->revision($expense->id, $expense->currentRevision) ?? throw new FactNotFoundException('expense');

        return $views->expense($expense, $current, $latestSettlement, $this->config->settings()->requireReasonAfterSettlement);
    }

    /**
     * The visible ledger.
     *
     * @throws SplitKitException
     */
    private function visible(LedgerRef $ref, ?SplitContext $context): Ledger
    {
        $context = $this->access->context($context);

        return $this->access->visibleLedger($ref, $context, $this->access->actor($context));
    }
}
