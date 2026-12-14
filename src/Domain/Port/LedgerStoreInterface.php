<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Ledger\BalanceFacts;
use Nowo\SplitKitBundle\Domain\Ledger\Expense;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\IdempotencyRecord;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Model\Revision;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;

/**
 * The ledger storage (contract sections 9–10). Default: DBAL on the bundle tables; `Testing\InMemoryLedgerStore` for
 * host unit tests. `lockLedger()` takes the ledger row lock inside a write unit; every other read that feeds a check
 * inside a unit comes after that lock, on rows only written under it, and must see the latest committed rows: a plain
 * read in a unit with its own transaction (READ COMMITTED), a locking read in a unit nested in a host transaction
 * (F1, QSA-1).
 */
interface LedgerStoreInterface
{
    /**
     * The ledger with this ref (any status), without lock.
     */
    public function findLedger(LedgerRef $ref): ?Ledger;

    /**
     * The ledger with this id (any status), without lock.
     */
    public function findLedgerById(LedgerId $id): ?Ledger;

    /**
     * Ledger ids after `$after` in id order (keyset), at most `$limit`.
     *
     * @return list<LedgerId>
     */
    public function ledgerIds(?LedgerId $after, int $limit): array;

    /**
     * The members of a ledger in ref byte order, without lock.
     *
     * @return list<Member>
     */
    public function members(LedgerId $ledger): array;

    /**
     * The expense head, without lock.
     */
    public function findExpense(LedgerId $ledger, ExpenseId $expense): ?Expense;

    /**
     * The settlement, without lock.
     */
    public function findSettlement(LedgerId $ledger, SettlementId $settlement): ?Settlement;

    /**
     * The highest ledger revision a still-recorded settlement of the ledger was recorded at, or null; without lock
     * (reads: "has a later settlement" of every expense of a page in one query).
     */
    public function latestRecordedSettlementRevision(LedgerId $ledger): ?int;

    /**
     * One revision of an expense.
     */
    public function revision(ExpenseId $expense, Revision $revision): ?ExpenseRevision;

    /**
     * One revision of an expense, read after the ledger lock inside a write unit (latest committed row).
     */
    public function lockRevision(ExpenseId $expense, Revision $revision): ?ExpenseRevision;

    /**
     * Every revision of an expense, oldest first.
     *
     * @return list<ExpenseRevision>
     */
    public function revisions(ExpenseId $expense): array;

    /**
     * Expense heads, newest first (keyset on `created_at`, `id`), after the expense `$after`.
     *
     * @return list<Expense>
     */
    public function expenses(LedgerId $ledger, ?ExpenseId $after, int $limit): array;

    /**
     * Settlements, newest first (keyset on `recorded_at`, `id`), after the settlement `$after`.
     *
     * @return list<Settlement>
     */
    public function settlements(LedgerId $ledger, ?SettlementId $after, int $limit): array;

    /**
     * The facts that make the balances (current revisions of active expenses, recorded settlements).
     */
    public function balanceFacts(LedgerId $ledger): BalanceFacts;

    /**
     * Whether the ledger has any expense or settlement (any status).
     */
    public function hasFacts(LedgerId $ledger): bool;

    /**
     * The ledgers where the ref is a member, in ledger id order.
     *
     * @return list<LedgerId>
     */
    public function ledgerIdsOfMember(MemberRef $member): array;

    /**
     * Locks the ledger row (first statement of every write unit).
     */
    public function lockLedger(LedgerId $ledger): ?Ledger;

    /**
     * Locks and returns every member row of the ledger, in id order.
     *
     * @return list<Member>
     */
    public function lockMembers(LedgerId $ledger): array;

    /**
     * Locks and returns the expense head.
     */
    public function lockExpense(LedgerId $ledger, ExpenseId $expense): ?Expense;

    /**
     * Locks and returns the settlement.
     */
    public function lockSettlement(LedgerId $ledger, SettlementId $settlement): ?Settlement;

    /**
     * The idempotency record of (ledger, actor, operation, key): read after the ledger lock.
     */
    public function findIdempotency(LedgerId $ledger, ActorRef $actor, OperationName $operation, IdempotencyKey $key): ?IdempotencyRecord;

    /**
     * Whether a still-recorded settlement of the ledger was recorded at a ledger revision above `$ledgerRevision`
     * (Q-SPL-4: "a settlement recorded after the expense", by ledger revision, never by wall clock); read after the ledger lock.
     */
    public function hasRecordedSettlementAfter(LedgerId $ledger, int $ledgerRevision): bool;

    /**
     * Inserts a ledger unless its ref exists (no error, so no PostgreSQL abort).
     *
     * @return bool whether it was inserted
     */
    public function insertLedger(Ledger $ledger): bool;

    /**
     * Updates status, currency, revision and update time.
     */
    public function updateLedger(Ledger $ledger): void;

    /**
     * Inserts a member.
     */
    public function insertMember(Member $member): void;

    /**
     * Updates ref, label, status, balance and times of a member.
     */
    public function updateMember(Member $member): void;

    /**
     * Inserts an expense head and its first revision with the shares.
     */
    public function insertExpense(Expense $expense, ExpenseRevision $revision): void;

    /**
     * Inserts a revision with its shares.
     */
    public function insertRevision(ExpenseRevision $revision): void;

    /**
     * Updates the head (current revision, status, void data).
     */
    public function updateExpense(Expense $expense): void;

    /**
     * Blanks the label and reason of every revision and the void reason of an expense.
     */
    public function redactExpense(ExpenseId $expense): void;

    /**
     * Inserts a settlement.
     */
    public function insertSettlement(Settlement $settlement): void;

    /**
     * Updates a settlement (status, void data, note).
     */
    public function updateSettlement(Settlement $settlement): void;

    /**
     * Inserts an idempotency record.
     */
    public function insertIdempotency(IdempotencyRecord $record): void;

    /**
     * Replaces every actor column equal to `$actor` in the ledger's facts by `$pseudonym` (erasure).
     */
    public function replaceActor(LedgerId $ledger, ActorRef $actor, ActorRef $pseudonym): void;

    /**
     * Deletes the idempotency records of an actor in a ledger.
     */
    public function deleteIdempotencyOfActor(LedgerId $ledger, ActorRef $actor): void;

    /**
     * Deletes up to `$limit` rows of the ledger's facts (idempotency records, then expenses with their revisions and
     * shares, then settlements, then members); the ledger row stays.
     *
     * @return int rows deleted (0 when nothing is left)
     */
    public function purgeChunk(LedgerId $ledger, int $limit): int;

    /**
     * Deletes the ledger row (after the last chunk).
     */
    public function deleteLedger(LedgerId $ledger): void;

    /**
     * Deletes up to `$limit` idempotency records created before `$before`.
     *
     * @return int rows deleted
     */
    public function purgeIdempotencyBefore(DateTimeImmutable $before, int $limit): int;
}
