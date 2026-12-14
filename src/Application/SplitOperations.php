<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\Internal\Access;
use Nowo\SplitKitBundle\Application\Internal\Idempotency;
use Nowo\SplitKitBundle\Application\Internal\LedgerUnit;
use Nowo\SplitKitBundle\Application\Internal\UnitWork;
use Nowo\SplitKitBundle\Application\View\LedgerView;
use Nowo\SplitKitBundle\Application\View\MemberBalance;
use Nowo\SplitKitBundle\Application\View\OperationResult;
use Nowo\SplitKitBundle\Application\View\RunReport;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Audit\SplitAuditRecord;
use Nowo\SplitKitBundle\Domain\Balance\BalanceSheet;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Event\ExpenseCorrectedEvent;
use Nowo\SplitKitBundle\Domain\Event\ExpenseRecordedEvent;
use Nowo\SplitKitBundle\Domain\Event\ExpenseVoidedEvent;
use Nowo\SplitKitBundle\Domain\Event\LedgerBalancesChangedEvent;
use Nowo\SplitKitBundle\Domain\Event\LedgerCreatedEvent;
use Nowo\SplitKitBundle\Domain\Event\MemberAddedEvent;
use Nowo\SplitKitBundle\Domain\Event\MemberErasedEvent;
use Nowo\SplitKitBundle\Domain\Event\MemberLeftEvent;
use Nowo\SplitKitBundle\Domain\Event\SettlementRecordedEvent;
use Nowo\SplitKitBundle\Domain\Event\SettlementVoidedEvent;
use Nowo\SplitKitBundle\Domain\Exception\AlreadyVoidedException;
use Nowo\SplitKitBundle\Domain\Exception\AmountOutOfRangeException;
use Nowo\SplitKitBundle\Domain\Exception\CurrencyChangeRefusedException;
use Nowo\SplitKitBundle\Domain\Exception\FactNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\IdempotencyKeyRequiredException;
use Nowo\SplitKitBundle\Domain\Exception\IdempotencyKeyReusedException;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerFullException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerLockedException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\MemberHasBalanceException;
use Nowo\SplitKitBundle\Domain\Exception\SamePartyException;
use Nowo\SplitKitBundle\Domain\Exception\SettlementExceedsPendingException;
use Nowo\SplitKitBundle\Domain\Exception\SplitKitException;
use Nowo\SplitKitBundle\Domain\Exception\StaleRevisionException;
use Nowo\SplitKitBundle\Domain\Exception\UnknownMemberException;
use Nowo\SplitKitBundle\Domain\Ledger\Expense;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\IdempotencyRecord;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Ledger\ShareLine;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\ExpenseStatus;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MemberStatus;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Model\Revision;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SettlementStatus;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\CurrencyExponentProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\SplitKitBundle\Domain\Split\SplitPart;
use Nowo\SplitKitBundle\Domain\Split\SplitShare;
use Nowo\SplitKitBundle\Domain\Split\Splitter;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The write use cases of a ledger (contract sections 5–13): one method per use case, each one write unit on the
 * bundle connection with the ledger row lock first, then the idempotency lookup, then the locked rows, the access
 * decision on those rows, the business checks, the writes, the Σ net = 0 check and the ledger revision bump. Events
 * and audit follow the commit (the host's outermost commit when the unit joined a host transaction). Inputs are validated and split before the unit. Stateless (worker safe).
 */
final readonly class SplitOperations
{
    /** Rows per purge chunk. */
    public const PURGE_CHUNK = 500;

    private Access $access;

    /**
     * Builds the service.
     */
    public function __construct(
        private LedgerStoreInterface $store,
        private WriteRunnerInterface $writer,
        SplitAccessGateInterface $gate,
        SplitActorResolverInterface $actors,
        private SplitAuditSinkInterface $audit,
        private SplitKitConfigProviderInterface $config,
        private IdGeneratorInterface $ids,
        private ClockInterface $clock,
        private ?EventDispatcherInterface $events = null,
        private ?LoggerInterface $logger = null,
        private ?CurrencyExponentProviderInterface $exponents = null,
    ) {
        $this->access = new Access($store, $gate, $actors);
    }

    /**
     * Creates the ledger of a host ref, or returns it when it exists with the same currency (`SPLIT_010` otherwise).
     * Action `ManageLedger` (granted to host and console code).
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function ensureLedger(LedgerRef $ref, CurrencyCode $currency, MinorUnits $minorUnits, ?SplitContext $context = null): LedgerView
    {
        $context = $this->access->context($context);
        $actor   = $this->access->actor($context);
        $this->access->authorize(SplitAction::ManageLedger, $ref, new SplitSubject(), $context, $actor);
        $this->assertExponent($currency, $minorUnits);
        $now = $this->now();
        // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
        $created = $this->writer->write(function () use ($ref, $currency, $minorUnits, $now): bool {
            return $this->store->insertLedger(new Ledger(new LedgerId($this->ids->next()), $ref, $currency, $minorUnits, LedgerStatus::Open, Revision::first(), $now, $now));
        });
        $ledger = $this->store->findLedger($ref) ?? throw new LedgerNotFoundException();
        if ($ledger->status === LedgerStatus::Purging) {
            throw new LedgerNotFoundException();
        }
        if (!$ledger->currency->equals($currency) || $ledger->minorUnits->value !== $minorUnits->value) {
            throw new CurrencyChangeRefusedException();
        }
        if ($created) {
            // @igor-ignore - the write runner runs the closure after the commit and keeps nothing.
            $this->writer->afterCommit(function () use ($ref, $actor, $context, $now, $ledger): void {
                $this->emit([new LedgerCreatedEvent($ref, 1, $actor, $context->channel, $now, $ledger->id)]);
                $this->auditRecord(new SplitAuditRecord('ensure_ledger', $ref, $ledger->id->value, 1, null, $actor, $context->channel));
            });
        }

        return LedgerView::of($ledger);
    }

    /**
     * Changes the currency of a ledger that has no expense and no settlement yet (`SPLIT_010` otherwise).
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function changeLedgerCurrency(LedgerRef $ref, CurrencyCode $currency, MinorUnits $minorUnits, ?SplitContext $context = null): LedgerView
    {
        $this->assertExponent($currency, $minorUnits);

        return $this->manageLedger($ref, $context, 'change_currency', function (LedgerUnit $unit) use ($currency, $minorUnits): Ledger {
            if ($this->store->hasFacts($unit->ledger->id)) {
                throw new CurrencyChangeRefusedException();
            }

            return $unit->ledger->with(currency: $currency, minorUnits: $minorUnits);
        });
    }

    /**
     * Locks a ledger: no new expense, correction, void or settlement (`SPLIT_009`) until unlocked.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function lockLedger(LedgerRef $ref, ?SplitContext $context = null): LedgerView
    {
        return $this->manageLedger($ref, $context, 'lock_ledger', static fn (LedgerUnit $unit): Ledger => $unit->ledger->with(status: LedgerStatus::Locked));
    }

    /**
     * Unlocks a ledger.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function unlockLedger(LedgerRef $ref, ?SplitContext $context = null): LedgerView
    {
        return $this->manageLedger($ref, $context, 'unlock_ledger', static fn (LedgerUnit $unit): Ledger => $unit->ledger->with(status: LedgerStatus::Open));
    }

    /**
     * Adds a member (status `Active`, balance 0), re-activates a member that left, or returns the existing one. The
     * label is set on insert only ({@see renameMember()}). Action `ManageMembers`.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function ensureMember(LedgerRef $ref, MemberRef $member, ?string $label = null, ?SplitContext $context = null): MemberBalance
    {
        ExactText::freeText($label, Member::LABEL_MAX, 'label');

        return $this->manageMember($ref, $context, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($member, $label): array {
            $existing = $unit->member($member);
            if ($existing instanceof Member && $existing->status !== MemberStatus::Left) {
                return [$existing, []];
            }
            if ($existing instanceof Member) {
                $rejoined = $existing->withStatus(MemberStatus::Active, null);
                $unit->replace($rejoined);

                return [$rejoined, [new MemberAddedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $member)]];
            }
            $max = $this->settings()->maxMembersPerLedger;
            if ($unit->memberCount() >= $max) {
                throw new LedgerFullException($max);
            }
            $new = new Member(new MemberId($this->ids->next()), $unit->ledger->id, $member, $label, MemberStatus::Active, 0, $now);
            $this->store->insertMember($new);
            $unit->added($new);

            return [$new, [new MemberAddedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $member)]];
        });
    }

    /**
     * Sets or clears the display label of a member.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function renameMember(LedgerRef $ref, MemberRef $member, ?string $label, ?SplitContext $context = null): MemberBalance
    {
        ExactText::freeText($label, Member::LABEL_MAX, 'label');

        return $this->manageMember($ref, $context, static function (LedgerUnit $unit) use ($member, $label): array {
            $existing = $unit->member($member) ?? throw new UnknownMemberException('member');
            $renamed  = $existing->withLabel($label);
            $unit->replace($renamed);

            return [$renamed, []];
        });
    }

    /**
     * A member leaves the ledger (`SPLIT_011` with a balance while `members.leave_requires_zero`). It keeps its
     * balance, may still settle, and can never be a new payer or participant.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function leaveMember(LedgerRef $ref, MemberRef $member, ?SplitContext $context = null): MemberBalance
    {
        return $this->manageMember($ref, $context, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($member): array {
            $existing = $unit->member($member) ?? throw new UnknownMemberException('member');
            if (!$existing->isActive()) {
                return [$existing, []];
            }
            if ($existing->netMinor !== 0 && $this->settings()->leaveRequiresZero) {
                throw new MemberHasBalanceException($existing->netMinor);
            }
            $left = $existing->withStatus(MemberStatus::Left, $now);
            $unit->replace($left);

            return [$left, [new MemberLeftEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $member)]];
        });
    }

    /**
     * Records an expense (revision 1). Action `CreateExpense`; payer and participants must be `Active` members.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function createExpense(LedgerRef $ref, ExpenseInput $input, ?IdempotencyKey $key = null, ?SplitContext $context = null): OperationResult
    {
        $settings = $this->settings();
        $shares   = $this->split($input, $settings);
        $idem     = $this->idempotency(OperationName::CreateExpense, $key, $input->canonical(), $settings);

        return $this->write($ref, $context, $idem, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($input, $shares): UnitWork {
            self::assertOpen($unit->ledger);
            [$payer, $lines] = $this->members($unit, $input, $shares, null);
            $this->access->authorize(SplitAction::CreateExpense, $unit->ledger->ref, new SplitSubject(
                actorMember: $unit->actorMember($actor),
                payer: $input->payer,
                participants: array_map(static fn (ShareLine $line): MemberRef => self::refOf($unit, $line->member), $lines),
                createdBy: $actor,
            ), $context, $actor);
            $id       = new ExpenseId($this->ids->next());
            $revision = new ExpenseRevision($id, Revision::first(), $payer->id, $input->totalMinor, $input->mode, $lines, $input->label, $input->occurredOn, $input->externalRef, $actor, $now);
            $this->store->insertExpense(new Expense($id, $unit->ledger->id, Revision::first(), ExpenseStatus::Active, $actor, $now, $unit->nextRevision()), $revision);
            $unit->apply(BalanceSheet::revisionDeltas($revision));

            return new UnitWork(
                new OperationResult($id->value, 1),
                [new ExpenseRecordedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $id, $input->totalMinor)],
                OperationName::CreateExpense->value,
                $id->value,
                $input->totalMinor,
            );
        });
    }

    /**
     * Corrects an expense as a new revision (nothing is edited in place) when `expectedRevision` is still current
     * (`SPLIT_005`). After a later still-recorded settlement the action is `CorrectSettledExpense` (Q-SPL-4) and a
     * reason is required while `audit.require_reason_after_settlement`. Members of the new revision must be `Active`
     * or already part of the current one.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function correctExpense(LedgerRef $ref, ExpenseId $expenseId, int $expectedRevision, ExpenseInput $input, ?string $reason = null, ?IdempotencyKey $key = null, ?SplitContext $context = null): OperationResult
    {
        $settings = $this->settings();
        $shares   = $this->split($input, $settings);
        ExactText::freeText($reason, ExpenseRevision::LABEL_MAX, 'reason');
        $idem = $this->idempotency(OperationName::CorrectExpense, $key, ['expense' => $expenseId->value, 'expected' => $expectedRevision, 'reason' => $reason] + $input->canonical(), $settings);

        return $this->write($ref, $context, $idem, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($expenseId, $expectedRevision, $input, $reason, $shares, $settings): UnitWork {
            [$expense, $current] = $this->expenseForChange($unit, $expenseId, $expectedRevision, $reason, $actor, $context, $settings);
            [$payer, $lines]     = $this->members($unit, $input, $shares, $current);
            $next                = $expense->currentRevision->next();
            $revision            = new ExpenseRevision($expenseId, $next, $payer->id, $input->totalMinor, $input->mode, $lines, $input->label, $input->occurredOn, $input->externalRef, $actor, $now, $reason);
            $this->store->insertRevision($revision);
            $this->store->updateExpense($expense->withRevision($next));
            $unit->apply(BalanceSheet::add(BalanceSheet::revisionDeltas($current, -1), BalanceSheet::revisionDeltas($revision)));

            return new UnitWork(
                new OperationResult($expenseId->value, $next->value),
                [new ExpenseCorrectedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $expenseId, $current->revision->value, $next->value)],
                OperationName::CorrectExpense->value,
                $expenseId->value,
                $input->totalMinor,
            );
        });
    }

    /**
     * Voids an expense (kept for the history, out of the balances) when `expectedRevision` is still current. Same
     * access rule as a correction (`VoidExpense`, or `CorrectSettledExpense` after a later settlement).
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function voidExpense(LedgerRef $ref, ExpenseId $expenseId, int $expectedRevision, ?string $reason = null, ?IdempotencyKey $key = null, ?SplitContext $context = null): OperationResult
    {
        $settings = $this->settings();
        ExactText::freeText($reason, Expense::REASON_MAX, 'reason');
        $idem = $this->idempotency(OperationName::VoidExpense, $key, ['expense' => $expenseId->value, 'expected' => $expectedRevision, 'reason' => $reason], $settings);

        return $this->write($ref, $context, $idem, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($expenseId, $expectedRevision, $reason, $settings): UnitWork {
            [$expense, $current] = $this->expenseForChange($unit, $expenseId, $expectedRevision, $reason, $actor, $context, $settings, true);
            $this->store->updateExpense($expense->voided($actor, $now, $reason));
            $unit->apply(BalanceSheet::revisionDeltas($current, -1));

            return new UnitWork(
                new OperationResult($expenseId->value, $current->revision->value),
                [new ExpenseVoidedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $expenseId)],
                OperationName::VoidExpense->value,
                $expenseId->value,
                $current->totalMinor,
            );
        });
    }

    /**
     * Records a payment made outside the app (Q-06, P-05): up to the pending amount of the pair (Q-SPL-3,
     * `SPLIT_007`); idempotent by (ledger, actor, operation, key), the key required by default. Action
     * `RecordSettlement` (default: only a party, Q-SPL-6).
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function recordSettlement(LedgerRef $ref, SettlementInput $input, ?IdempotencyKey $key = null, ?SplitContext $context = null): OperationResult
    {
        $settings = $this->settings();
        if ($input->from->equals($input->to)) {
            throw new SamePartyException();
        }
        $this->assertAmount($input->amountMinor, $settings);
        $idem = $this->idempotency(OperationName::RecordSettlement, $key, $input->canonical(), $settings);

        return $this->write($ref, $context, $idem, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($input): UnitWork {
            self::assertOpen($unit->ledger);
            $from = $unit->member($input->from) ?? throw new UnknownMemberException('from');
            $to   = $unit->member($input->to) ?? throw new UnknownMemberException('to');
            $this->access->authorize(SplitAction::RecordSettlement, $unit->ledger->ref, new SplitSubject(
                actorMember: $unit->actorMember($actor),
                createdBy: $actor,
                from: $from->ref,
                to: $to->ref,
            ), $context, $actor);
            $pending = BalanceSheet::pending($from->netMinor, $to->netMinor);
            if ($input->amountMinor > $pending) {
                throw new SettlementExceedsPendingException($pending);
            }
            $settlement = new Settlement(new SettlementId($this->ids->next()), $unit->ledger->id, $from->id, $to->id, $input->amountMinor, $input->note, $actor, $now, $unit->nextRevision());
            $this->store->insertSettlement($settlement);
            $unit->apply(BalanceSheet::settlementDeltas($settlement));

            return new UnitWork(
                new OperationResult($settlement->id->value, $unit->nextRevision()),
                [new SettlementRecordedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $settlement->id, $input->amountMinor)],
                OperationName::RecordSettlement->value,
                $settlement->id->value,
                $input->amountMinor,
            );
        });
    }

    /**
     * Voids a recorded settlement (kept for the history; the balances move back). Action `VoidSettlement` (default:
     * the recorder within `settlement.void_window`, or a manager).
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function voidSettlement(LedgerRef $ref, SettlementId $settlementId, ?string $reason = null, ?IdempotencyKey $key = null, ?SplitContext $context = null): OperationResult
    {
        $settings = $this->settings();
        ExactText::freeText($reason, Settlement::TEXT_MAX, 'reason');
        $idem = $this->idempotency(OperationName::VoidSettlement, $key, ['settlement' => $settlementId->value, 'reason' => $reason], $settings);

        return $this->write($ref, $context, $idem, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($settlementId, $reason, $settings): UnitWork {
            $settlement = $this->store->lockSettlement($unit->ledger->id, $settlementId) ?? throw new FactNotFoundException('settlement');
            if ($settlement->status === SettlementStatus::Voided) {
                throw new AlreadyVoidedException();
            }
            self::assertOpen($unit->ledger);
            $this->access->authorize(SplitAction::VoidSettlement, $unit->ledger->ref, new SplitSubject(
                actorMember: $unit->actorMember($actor),
                factId: $settlementId->value,
                createdBy: $settlement->recordedBy,
                from: self::refOf($unit, $settlement->from),
                to: self::refOf($unit, $settlement->to),
                withinVoidWindow: $now->getTimestamp() - $settlement->recordedAt->getTimestamp() <= $settings->voidWindowSeconds,
            ), $context, $actor);
            $this->store->updateSettlement($settlement->voided($actor, $now, $reason));
            $unit->apply(BalanceSheet::settlementDeltas($settlement, -1));

            return new UnitWork(
                new OperationResult($settlementId->value, $unit->nextRevision()),
                [new SettlementVoidedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $settlementId)],
                OperationName::VoidSettlement->value,
                $settlementId->value,
                $settlement->amountMinor,
            );
        });
    }

    /**
     * Blanks the free text of an expense (labels and reasons of every revision, void reason) or of a settlement
     * (note, void reason) on request (Q-SPL-10). Action `ManageLedger`; audited.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    public function redactText(LedgerRef $ref, ExpenseId|SettlementId $fact, ?SplitContext $context = null): void
    {
        $this->write($ref, $context, null, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor) use ($fact): UnitWork {
            $this->access->authorize(SplitAction::ManageLedger, $unit->ledger->ref, new SplitSubject(actorMember: $unit->actorMember($actor), factId: $fact->value), $context, $actor);
            if ($fact instanceof ExpenseId) {
                $this->store->lockExpense($unit->ledger->id, $fact) ?? throw new FactNotFoundException('expense');
                $this->store->redactExpense($fact);
            } else {
                $settlement = $this->store->lockSettlement($unit->ledger->id, $fact) ?? throw new FactNotFoundException('settlement');
                $this->store->updateSettlement($settlement->withoutTexts());
            }
            $unit->touch();

            return new UnitWork(new OperationResult($fact->value, $unit->nextRevision()), [], 'redact_text', $fact->value);
        }, false);
    }

    /**
     * Erases a member in every ledger (GDPR, Q-SPL-10), one write unit per ledger in id order: ref ⇒ unlinkable
     * pseudonym, label removed, the member's actor refs ⇒ the same pseudonym, its idempotency records deleted;
     * amounts, shares and settlements unchanged. Resumable: an unfinished run reports what it did.
     *
     * @param ActorRef|null $actorRef the member's actor identifier when it differs from the member ref
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure when it fails before the first ledger
     */
    public function eraseMember(MemberRef $member, ?ActorRef $actorRef = null, ?SplitContext $context = null): RunReport
    {
        $done = 0;
        foreach ($this->store->ledgerIdsOfMember($member) as $ledgerId) {
            $ledger = $this->store->findLedgerById($ledgerId);
            if (!$ledger instanceof Ledger || $ledger->status === LedgerStatus::Purging) {
                continue;
            }
            try {
                $done += $this->eraseMemberInLedger($ledger->ref, $member, $actorRef, $context) ? 1 : 0;
            } catch (TransientStorageFailure $failure) {
                if ($done === 0) {
                    throw $failure;
                }

                return new RunReport($done, false, 'CONFLICT_002');
            }
        }

        return new RunReport($done, true);
    }

    /**
     * Erases a member in one ledger (see {@see eraseMember()}). Action `ManageMembers`.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     *
     * @return bool whether the member was found and erased
     */
    public function eraseMemberInLedger(LedgerRef $ref, MemberRef $member, ?ActorRef $actorRef = null, ?SplitContext $context = null): bool
    {
        $result = $this->write($ref, $context, null, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($member, $actorRef): UnitWork {
            $this->access->authorize(SplitAction::ManageMembers, $unit->ledger->ref, new SplitSubject(actorMember: $unit->actorMember($actor)), $context, $actor);
            $existing = $unit->member($member);
            if (!$existing instanceof Member) {
                return new UnitWork(new OperationResult('', 0), [], 'erase_member', written: false);
            }
            $pseudonym = new MemberRef('erased:' . $this->ids->next());
            $alias     = $actorRef ?? new ActorRef($member->value);
            $unit->replace($existing->erased($pseudonym, $now));
            $this->store->replaceActor($unit->ledger->id, $alias, new ActorRef($pseudonym->value));
            $this->store->deleteIdempotencyOfActor($unit->ledger->id, $alias);

            return new UnitWork(
                new OperationResult($existing->id->value, $unit->nextRevision()),
                [new MemberErasedEvent($unit->ledger->ref, $unit->nextRevision(), $actor, $context->channel, $now, $pseudonym)],
                'erase_member',
                $existing->id->value,
            );
        }, false);

        return $result->id !== '';
    }

    /**
     * Deletes a ledger and all its facts (a host purge), in chunks of 500 rows, one write unit each, the ledger
     * row last; the ledger answers "not found" from the first step. Resumable. Action `ManageLedger`.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure when it fails before the first chunk
     */
    public function purgeLedger(LedgerRef $ref, ?SplitContext $context = null): RunReport
    {
        $context = $this->access->context($context);
        $actor   = $this->access->actor($context);
        $ledger  = $this->store->findLedger($ref) ?? throw new LedgerNotFoundException();
        $this->access->authorize(SplitAction::ManageLedger, $ref, new SplitSubject(actorMember: Access::actorMember($this->store->members($ledger->id), $actor)), $context, $actor);
        $rows = 0;
        try {
            // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
            $this->writer->write(function () use ($ledger): void {
                $locked = $this->store->lockLedger($ledger->id) ?? throw new LedgerNotFoundException();
                $this->store->updateLedger($locked->with(status: LedgerStatus::Purging, updatedAt: $this->now()));
            });
            do {
                // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
                $deleted = $this->writer->write(fn (): int => $this->store->purgeChunk($ledger->id, self::PURGE_CHUNK));
                $rows += $deleted;
            } while ($deleted > 0);
            // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
            $this->writer->write(function () use ($ledger): void {
                $this->store->deleteLedger($ledger->id);
            });
        } catch (TransientStorageFailure $failure) {
            if ($rows === 0) {
                throw $failure;
            }
            $this->logger?->warning('Split ledger purge stopped; run it again to resume.', ['rows' => $rows]);

            return new RunReport($rows, false, 'CONFLICT_002');
        }
        // @igor-ignore - the write runner runs the closure after the commit and keeps nothing.
        $this->writer->afterCommit(fn () => $this->auditRecord(new SplitAuditRecord('purge_ledger', $ref, $ledger->id->value, $ledger->revision->value, null, $actor, $context->channel)));

        return new RunReport($rows, true);
    }

    /**
     * A management write on the ledger row (`ManageLedger`).
     *
     * @param callable(LedgerUnit): Ledger $change
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    private function manageLedger(LedgerRef $ref, ?SplitContext $context, string $operation, callable $change): LedgerView
    {
        $view = null;
        $this->write($ref, $context, null, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor) use ($change, $operation, &$view): UnitWork {
            $this->access->authorize(SplitAction::ManageLedger, $unit->ledger->ref, new SplitSubject(actorMember: $unit->actorMember($actor)), $context, $actor);
            $changed = $change($unit);
            $unit->changeLedger($changed);
            // The unit bumps the revision on commit.
            $view = new LedgerView($changed->id->value, $changed->ref->value, $changed->currency->value, $changed->minorUnits->value, $changed->status, $unit->nextRevision());

            return new UnitWork(new OperationResult($changed->id->value, $unit->nextRevision()), [], $operation, $changed->id->value);
        }, false);

        return $view ?? throw new LedgerNotFoundException();
    }

    /**
     * A member management write (`ManageMembers`).
     *
     * @param callable(LedgerUnit, SplitContext, ActorRef, DateTimeImmutable): array{0: Member, 1: list<MemberAddedEvent|MemberLeftEvent>} $change
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    private function manageMember(LedgerRef $ref, ?SplitContext $context, callable $change): MemberBalance
    {
        $view = null;
        $this->write($ref, $context, null, function (LedgerUnit $unit, SplitContext $context, ActorRef $actor, DateTimeImmutable $now) use ($change, &$view): UnitWork {
            $this->access->authorize(SplitAction::ManageMembers, $unit->ledger->ref, new SplitSubject(actorMember: $unit->actorMember($actor)), $context, $actor);
            [$member, $events] = $change($unit, $context, $actor, $now);
            $view              = MemberBalance::of($member);

            return new UnitWork(new OperationResult($member->id->value, $unit->nextRevision()), $events, 'manage_member', $member->id->value);
        }, false);

        return $view ?? throw new LedgerNotFoundException();
    }

    /**
     * One write unit on a ledger: lock → idempotency → locked members → `$work` → Σ check, revision bump →
     * idempotency record → commit; then events and audit (never for a replay or a no-op).
     *
     * @param callable(LedgerUnit, SplitContext, ActorRef, DateTimeImmutable): UnitWork $work
     * @param bool $view whether the ledger must be visible to the actor (`SPLIT_VIEW`, else `ACCESS_001`)
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    private function write(LedgerRef $ref, ?SplitContext $context, ?Idempotency $idem, callable $work, bool $view = true): OperationResult
    {
        $context = $this->access->context($context);
        $actor   = $this->access->actor($context);
        $seen    = $view ? $this->access->visibleLedger($ref, $context, $actor) : $this->access->existingLedger($ref);
        $now     = null;

        // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
        $done = $this->writer->write(function () use ($seen, $context, $actor, $idem, $work, &$now): UnitWork {
            $ledger = $this->store->lockLedger($seen->id);
            if (!$ledger instanceof Ledger || $ledger->status === LedgerStatus::Purging) {
                throw new LedgerNotFoundException();
            }
            // Read after the lock: facts of one ledger get timestamps in commit order (void window, history).
            $now = $this->now();
            if ($idem instanceof Idempotency) {
                $record = $this->store->findIdempotency($ledger->id, $actor, $idem->operation, $idem->key);
                if ($record instanceof IdempotencyRecord) {
                    if (!hash_equals($record->requestHash, $idem->hash)) {
                        throw new IdempotencyKeyReusedException();
                    }

                    return UnitWork::replay(new OperationResult($record->resultId, $record->resultRevision), $idem->operation->value);
                }
            }
            $unit   = new LedgerUnit($ledger, $this->store->lockMembers($ledger->id));
            $result = $work($unit, $context, $actor, $now);
            if (!$result->written || !$unit->isDirty()) {
                return $result->committed($ledger->revision->value, [], false);
            }
            $final = $unit->finish($this->store, $now);
            if ($idem instanceof Idempotency) {
                $this->store->insertIdempotency(new IdempotencyRecord($ledger->id, $actor, $idem->operation, $idem->key, $idem->hash, $result->result->id, $result->result->revision, $now));
            }

            return $result->committed($final->revision->value, $unit->movedMembers(), true);
        });

        if ($done->result->replayed) {
            $this->logger?->info('Split operation replayed from its idempotency record.', ['operation' => $done->operation]);
        }
        if (!$done->written) {
            return $done->result;
        }
        $events = $done->events;
        if ($done->moved !== [] && $now instanceof DateTimeImmutable) {
            $events[] = new LedgerBalancesChangedEvent($ref, $done->ledgerRevision, $actor, $context->channel, $now, $done->moved);
        }
        // @igor-ignore - the write runner runs the closure after the commit (the host's, when nested) and keeps nothing.
        $this->writer->afterCommit(function () use ($events, $done, $ref, $actor, $context): void {
            $this->emit($events);
            $this->auditRecord(new SplitAuditRecord($done->operation, $ref, $done->subjectId, $done->ledgerRevision, $done->amountMinor, $actor, $context->channel));
        });

        return $done->result;
    }

    /**
     * Loads, locks and checks the expense of a correction or a void, and authorises the action on its current
     * revision.
     *
     * @throws SplitKitException
     *
     * @return array{0: Expense, 1: ExpenseRevision}
     */
    private function expenseForChange(LedgerUnit $unit, ExpenseId $expenseId, int $expectedRevision, ?string $reason, ActorRef $actor, SplitContext $context, SplitKitSettings $settings, bool $void = false): array
    {
        $expense = $this->store->lockExpense($unit->ledger->id, $expenseId) ?? throw new FactNotFoundException('expense');
        if ($expense->status === ExpenseStatus::Voided) {
            throw new AlreadyVoidedException();
        }
        if ($expense->currentRevision->value !== $expectedRevision) {
            throw new StaleRevisionException($expense->currentRevision->value);
        }
        self::assertOpen($unit->ledger);
        $current = $this->store->lockRevision($expenseId, $expense->currentRevision) ?? throw new FactNotFoundException('expense');
        $later   = $this->store->hasRecordedSettlementAfter($unit->ledger->id, $expense->ledgerRevision);
        $action  = $later ? SplitAction::CorrectSettledExpense : ($void ? SplitAction::VoidExpense : SplitAction::CorrectExpense);
        $this->access->authorize($action, $unit->ledger->ref, new SplitSubject(
            actorMember: $unit->actorMember($actor),
            factId: $expenseId->value,
            payer: self::refOf($unit, $current->payer),
            participants: array_map(static fn (ShareLine $line): MemberRef => self::refOf($unit, $line->member), $current->shares),
            createdBy: $expense->createdBy,
            hasLaterSettlement: $later,
        ), $context, $actor);
        if ($later && $reason === null && $settings->requireReasonAfterSettlement) {
            throw new InvalidValueException('reason');
        }

        return [$expense, $current];
    }

    /**
     * The payer and the share lines of an expense input, checked against the locked members: `Active`, or part of
     * the current revision for a correction.
     *
     * @param list<SplitShare> $shares
     *
     * @throws UnknownMemberException
     *
     * @return array{0: Member, 1: list<ShareLine>}
     */
    private function members(LedgerUnit $unit, ExpenseInput $input, array $shares, ?ExpenseRevision $current): array
    {
        $allowed = static fn (?Member $member): bool => $member instanceof Member && ($member->isActive() || ($current instanceof ExpenseRevision && $current->involves($member->id)));
        $payer   = $unit->member($input->payer);
        if (!$allowed($payer) || !$payer instanceof Member) {
            throw new UnknownMemberException('payer');
        }
        $lines = [];
        foreach ($shares as $share) {
            $member = $unit->member($share->member);
            if (!$allowed($member) || !$member instanceof Member) {
                throw new UnknownMemberException('participant');
            }
            $lines[] = new ShareLine($member->id, $share->weight, $share->amountMinor);
        }

        return [$payer, $lines];
    }

    /**
     * The split of an input, checked against the settings (before any write unit).
     *
     * @throws SplitKitException
     *
     * @return list<SplitShare>
     */
    private function split(ExpenseInput $input, SplitKitSettings $settings): array
    {
        $this->assertAmount($input->totalMinor, $settings);
        $parts = [];
        foreach ($input->participants as $participant) {
            $parts[] = new SplitPart($participant->member, $participant->value);
        }

        return Splitter::split($input->totalMinor, $input->mode, $parts, $settings->maxParticipants);
    }

    /**
     * The idempotency data of a call (`SPLIT_017` when the key is required and missing).
     *
     * @param array<string, mixed> $canonical
     *
     * @throws IdempotencyKeyRequiredException
     */
    private function idempotency(OperationName $operation, ?IdempotencyKey $key, array $canonical, SplitKitSettings $settings): ?Idempotency
    {
        if (!$key instanceof IdempotencyKey) {
            if ($settings->requiresKey($operation)) {
                throw new IdempotencyKeyRequiredException();
            }

            return null;
        }

        return new Idempotency($operation, $key, $canonical);
    }

    /**
     * @throws AmountOutOfRangeException
     */
    private function assertAmount(int $amount, SplitKitSettings $settings): void
    {
        if ($amount < 1 || $amount > $settings->maxAmountMinor) {
            throw new AmountOutOfRangeException($settings->maxAmountMinor);
        }
    }

    /**
     * The exponent must match the currency catalogue when a provider knows the currency.
     *
     * @throws InvalidValueException
     */
    private function assertExponent(CurrencyCode $currency, MinorUnits $minorUnits): void
    {
        $known = $this->exponents?->minorUnits($currency);
        if ($known instanceof MinorUnits && $known->value !== $minorUnits->value) {
            throw new InvalidValueException('minor_units');
        }
    }

    /**
     * @throws LedgerLockedException
     */
    private static function assertOpen(Ledger $ledger): void
    {
        if ($ledger->status !== LedgerStatus::Open) {
            throw new LedgerLockedException();
        }
    }

    /**
     * The current ref of a member id of the unit.
     */
    private static function refOf(LedgerUnit $unit, MemberId $id): MemberRef
    {
        return ($unit->memberById($id) ?? throw new UnknownMemberException('member'))->ref;
    }

    /**
     * The settings of this operation.
     */
    private function settings(): SplitKitSettings
    {
        return $this->config->settings();
    }

    /**
     * Now, UTC, whole seconds (the stored precision).
     */
    private function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $this->clock->now()->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Dispatches events after the commit.
     *
     * @param list<object> $events
     */
    private function emit(array $events): void
    {
        foreach ($events as $event) {
            $this->events?->dispatch($event);
        }
    }

    /**
     * Records the audit entry after the commit; a failing sink is logged, never undoes the write.
     */
    private function auditRecord(SplitAuditRecord $record): void
    {
        try {
            $this->audit->record($record);
        } catch (Throwable $failure) {
            $this->logger?->error('Split audit sink failed after a committed write.', ['operation' => $record->operation, 'exception' => $failure::class]);
        }
    }
}
