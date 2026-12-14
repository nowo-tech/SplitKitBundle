<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Testing\Support;

use DateTimeImmutable;
use LogicException;
use Nowo\SplitKitBundle\Domain\Ledger\BalanceFacts;
use Nowo\SplitKitBundle\Domain\Ledger\Expense;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\IdempotencyRecord;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\ExpenseStatus;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Model\Revision;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SettlementStatus;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;

use function array_slice;
use function count;

use const SORT_STRING;

/**
 * An in-memory ledger store for unit tests of hosts and of the bundle: the same observable behaviour as the DBAL
 * store (orders, keysets, uniqueness of ledger refs and of member refs per ledger), no locks. Use
 * {@see InMemoryWriteRunner} so a failed unit leaves no partial write.
 */
final class InMemoryLedgerStore implements LedgerStoreInterface
{
    /** @var array<string, Ledger> */
    private array $ledgers = [];

    /** @var array<string, Member> */
    private array $members = [];

    /** @var array<string, Expense> */
    private array $expenses = [];

    /** @var array<string, array<int, ExpenseRevision>> */
    private array $revisions = [];

    /** @var array<string, Settlement> */
    private array $settlements = [];

    /** @var array<string, IdempotencyRecord> */
    private array $idempotency = [];

    /**
     * The whole state (for {@see InMemoryWriteRunner}).
     *
     * @return array{0: array<string, Ledger>, 1: array<string, Member>, 2: array<string, Expense>, 3: array<string, array<int, ExpenseRevision>>, 4: array<string, Settlement>, 5: array<string, IdempotencyRecord>}
     */
    public function snapshot(): array
    {
        return [$this->ledgers, $this->members, $this->expenses, $this->revisions, $this->settlements, $this->idempotency];
    }

    /**
     * Restores a state taken with {@see snapshot()}.
     *
     * @param array{0: array<string, Ledger>, 1: array<string, Member>, 2: array<string, Expense>, 3: array<string, array<int, ExpenseRevision>>, 4: array<string, Settlement>, 5: array<string, IdempotencyRecord>} $state
     */
    public function restore(array $state): void
    {
        [$this->ledgers, $this->members, $this->expenses, $this->revisions, $this->settlements, $this->idempotency] = $state;
    }

    /**
     * Overwrites a member's stored balance (tests of drift detection).
     */
    public function corruptNet(MemberId $member, int $netMinor): void
    {
        $this->members[$member->value] = $this->members[$member->value]->withNet($netMinor);
    }

    /**
     * Number of idempotency records (tests).
     */
    public function idempotencyCount(): int
    {
        return count($this->idempotency);
    }

    /**
     * {@inheritDoc}
     */
    public function findLedger(LedgerRef $ref): ?Ledger
    {
        foreach ($this->ledgers as $ledger) {
            if ($ledger->ref->value === $ref->value) {
                return $ledger;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function findLedgerById(LedgerId $id): ?Ledger
    {
        return $this->ledgers[$id->value] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function ledgerIds(?LedgerId $after, int $limit): array
    {
        $ids = array_map('strval', array_keys($this->ledgers));
        sort($ids, SORT_STRING);
        $ids = array_values(array_filter($ids, static fn (string $id): bool => !$after instanceof LedgerId || strcmp($id, $after->value) > 0));

        return array_map(static fn (string $id): LedgerId => new LedgerId($id), array_slice($ids, 0, max(1, $limit)));
    }

    /**
     * {@inheritDoc}
     */
    public function members(LedgerId $ledger): array
    {
        $members = array_values(array_filter($this->members, static fn (Member $m): bool => $m->ledgerId->equals($ledger)));
        usort($members, static fn (Member $a, Member $b): int => strcmp($a->ref->value, $b->ref->value));

        return $members;
    }

    /**
     * {@inheritDoc}
     */
    public function findExpense(LedgerId $ledger, ExpenseId $expense): ?Expense
    {
        $found = $this->expenses[$expense->value] ?? null;

        return $found !== null && $found->ledgerId->equals($ledger) ? $found : null;
    }

    /**
     * {@inheritDoc}
     */
    public function revision(ExpenseId $expense, Revision $revision): ?ExpenseRevision
    {
        return $this->revisions[$expense->value][$revision->value] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function lockRevision(ExpenseId $expense, Revision $revision): ?ExpenseRevision
    {
        return $this->revision($expense, $revision);
    }

    /**
     * {@inheritDoc}
     */
    public function revisions(ExpenseId $expense): array
    {
        $revisions = $this->revisions[$expense->value] ?? [];
        ksort($revisions);

        return array_values($revisions);
    }

    /**
     * {@inheritDoc}
     */
    public function expenses(LedgerId $ledger, ?ExpenseId $after, int $limit): array
    {
        /** @var list<Expense> $rows */
        $rows = $this->page(array_values(array_filter($this->expenses, static fn (Expense $e): bool => $e->ledgerId->equals($ledger))), static fn (Expense $e): array => [$e->createdAt, $e->id->value], $after?->value, $limit);

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function findSettlement(LedgerId $ledger, SettlementId $settlement): ?Settlement
    {
        $found = $this->settlements[$settlement->value] ?? null;

        return $found !== null && $found->ledgerId->equals($ledger) ? $found : null;
    }

    /**
     * {@inheritDoc}
     */
    public function settlements(LedgerId $ledger, ?SettlementId $after, int $limit): array
    {
        /** @var list<Settlement> $rows */
        $rows = $this->page(array_values(array_filter($this->settlements, static fn (Settlement $s): bool => $s->ledgerId->equals($ledger))), static fn (Settlement $s): array => [$s->recordedAt, $s->id->value], $after?->value, $limit);

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function balanceFacts(LedgerId $ledger): BalanceFacts
    {
        $revisions = [];
        foreach ($this->expenses as $expense) {
            if ($expense->ledgerId->equals($ledger) && $expense->status === ExpenseStatus::Active) {
                $revisions[] = $this->revisions[$expense->id->value][$expense->currentRevision->value];
            }
        }
        $settlements = array_values(array_filter($this->settlements, static fn (Settlement $s): bool => $s->ledgerId->equals($ledger) && $s->status === SettlementStatus::Recorded));

        return new BalanceFacts($revisions, $settlements);
    }

    /**
     * {@inheritDoc}
     */
    public function hasFacts(LedgerId $ledger): bool
    {
        foreach ([...array_values($this->expenses), ...array_values($this->settlements)] as $fact) {
            if ($fact->ledgerId->equals($ledger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function ledgerIdsOfMember(MemberRef $member): array
    {
        $ids = [];
        foreach ($this->members as $row) {
            if ($row->ref->value === $member->value) {
                $ids[] = $row->ledgerId->value;
            }
        }
        sort($ids, SORT_STRING);

        return array_map(static fn (string $id): LedgerId => new LedgerId($id), $ids);
    }

    /**
     * {@inheritDoc}
     */
    public function lockLedger(LedgerId $ledger): ?Ledger
    {
        return $this->findLedgerById($ledger);
    }

    /**
     * {@inheritDoc}
     */
    public function lockMembers(LedgerId $ledger): array
    {
        $members = array_values(array_filter($this->members, static fn (Member $m): bool => $m->ledgerId->equals($ledger)));
        usort($members, static fn (Member $a, Member $b): int => strcmp($a->id->value, $b->id->value));

        return $members;
    }

    /**
     * {@inheritDoc}
     */
    public function lockExpense(LedgerId $ledger, ExpenseId $expense): ?Expense
    {
        return $this->findExpense($ledger, $expense);
    }

    /**
     * {@inheritDoc}
     */
    public function lockSettlement(LedgerId $ledger, SettlementId $settlement): ?Settlement
    {
        return $this->findSettlement($ledger, $settlement);
    }

    /**
     * {@inheritDoc}
     */
    public function findIdempotency(LedgerId $ledger, ActorRef $actor, OperationName $operation, IdempotencyKey $key): ?IdempotencyRecord
    {
        return $this->idempotency[self::idempotencyKey($ledger, $actor, $operation, $key)] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function latestRecordedSettlementRevision(LedgerId $ledger): ?int
    {
        $latest = null;
        foreach ($this->settlements as $settlement) {
            if ($settlement->ledgerId->equals($ledger) && $settlement->status === SettlementStatus::Recorded) {
                $latest = max($latest ?? $settlement->ledgerRevision, $settlement->ledgerRevision);
            }
        }

        return $latest;
    }

    /**
     * {@inheritDoc}
     */
    public function hasRecordedSettlementAfter(LedgerId $ledger, int $ledgerRevision): bool
    {
        foreach ($this->settlements as $settlement) {
            if ($settlement->ledgerId->equals($ledger) && $settlement->status === SettlementStatus::Recorded && $settlement->ledgerRevision > $ledgerRevision) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function insertLedger(Ledger $ledger): bool
    {
        if ($this->findLedger($ledger->ref) instanceof Ledger) {
            return false;
        }
        $this->ledgers[$ledger->id->value] = $ledger;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function updateLedger(Ledger $ledger): void
    {
        $this->ledgers[$ledger->id->value] = $ledger;
    }

    /**
     * {@inheritDoc}
     *
     * @throws LogicException on a duplicate member ref in the ledger (the unique key of the DBAL store)
     */
    public function insertMember(Member $member): void
    {
        foreach ($this->members as $row) {
            if ($row->ledgerId->equals($member->ledgerId) && $row->ref->value === $member->ref->value) {
                throw new LogicException('Duplicate member ref in the ledger.');
            }
        }
        $this->members[$member->id->value] = $member;
    }

    /**
     * {@inheritDoc}
     */
    public function updateMember(Member $member): void
    {
        $this->members[$member->id->value] = $member;
    }

    /**
     * {@inheritDoc}
     */
    public function insertExpense(Expense $expense, ExpenseRevision $revision): void
    {
        $this->expenses[$expense->id->value] = $expense;
        $this->insertRevision($revision);
    }

    /**
     * {@inheritDoc}
     */
    public function insertRevision(ExpenseRevision $revision): void
    {
        $this->revisions[$revision->expenseId->value][$revision->revision->value] = $revision;
    }

    /**
     * {@inheritDoc}
     */
    public function updateExpense(Expense $expense): void
    {
        $this->expenses[$expense->id->value] = $expense;
    }

    /**
     * {@inheritDoc}
     */
    public function redactExpense(ExpenseId $expense): void
    {
        foreach ($this->revisions[$expense->value] ?? [] as $number => $revision) {
            $this->revisions[$expense->value][$number] = $revision->withoutTexts();
        }
        if (isset($this->expenses[$expense->value])) {
            $this->expenses[$expense->value] = $this->expenses[$expense->value]->withoutReason();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function insertSettlement(Settlement $settlement): void
    {
        $this->settlements[$settlement->id->value] = $settlement;
    }

    /**
     * {@inheritDoc}
     */
    public function updateSettlement(Settlement $settlement): void
    {
        $this->settlements[$settlement->id->value] = $settlement;
    }

    /**
     * {@inheritDoc}
     */
    public function insertIdempotency(IdempotencyRecord $record): void
    {
        $this->idempotency[self::idempotencyKey($record->ledgerId, $record->actor, $record->operation, $record->key)] = $record;
    }

    /**
     * {@inheritDoc}
     */
    public function replaceActor(LedgerId $ledger, ActorRef $actor, ActorRef $pseudonym): void
    {
        foreach ($this->expenses as $id => $expense) {
            if (!$expense->ledgerId->equals($ledger)) {
                continue;
            }
            $this->expenses[$id] = $expense->withActorReplaced($actor, $pseudonym);
            foreach ($this->revisions[$id] ?? [] as $number => $revision) {
                $this->revisions[$id][$number] = $revision->withActorReplaced($actor, $pseudonym);
            }
        }
        foreach ($this->settlements as $id => $settlement) {
            if ($settlement->ledgerId->equals($ledger)) {
                $this->settlements[$id] = $settlement->withActorReplaced($actor, $pseudonym);
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function deleteIdempotencyOfActor(LedgerId $ledger, ActorRef $actor): void
    {
        foreach ($this->idempotency as $key => $record) {
            if ($record->ledgerId->equals($ledger) && $record->actor->equals($actor)) {
                unset($this->idempotency[$key]);
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function purgeChunk(LedgerId $ledger, int $limit): int
    {
        $limit   = max(1, $limit);
        $deleted = 0;
        foreach ($this->idempotency as $key => $record) {
            if ($deleted < $limit && $record->ledgerId->equals($ledger)) {
                unset($this->idempotency[$key]);
                ++$deleted;
            }
        }
        if ($deleted > 0) {
            return $deleted;
        }
        foreach ($this->expenses as $id => $expense) {
            if ($deleted < $limit * 3 && $expense->ledgerId->equals($ledger)) {
                $deleted += 1 + count($this->revisions[$id] ?? []);
                unset($this->expenses[$id], $this->revisions[$id]);
            }
        }
        if ($deleted > 0) {
            return $deleted;
        }
        foreach ($this->settlements as $id => $settlement) {
            if ($deleted < $limit && $settlement->ledgerId->equals($ledger)) {
                unset($this->settlements[$id]);
                ++$deleted;
            }
        }
        if ($deleted > 0) {
            return $deleted;
        }
        foreach ($this->members as $id => $member) {
            if ($deleted < $limit && $member->ledgerId->equals($ledger)) {
                unset($this->members[$id]);
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteLedger(LedgerId $ledger): void
    {
        unset($this->ledgers[$ledger->value]);
    }

    /**
     * {@inheritDoc}
     */
    public function purgeIdempotencyBefore(DateTimeImmutable $before, int $limit): int
    {
        $deleted = 0;
        foreach ($this->idempotency as $key => $record) {
            if ($deleted < max(1, $limit) && $record->createdAt < $before) {
                unset($this->idempotency[$key]);
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * Newest first by (time, id), after the row `$after` (empty when that row is not in the list).
     *
     * @template T of object
     *
     * @param list<T> $rows
     * @param callable(T): array{0: DateTimeImmutable, 1: string} $key
     *
     * @return list<T>
     */
    private function page(array $rows, callable $key, ?string $after, int $limit): array
    {
        usort($rows, static function (object $a, object $b) use ($key): int {
            [$atA, $idA] = $key($a);
            [$atB, $idB] = $key($b);

            return ($atB <=> $atA) ?: strcmp($idB, $idA);
        });
        if ($after !== null) {
            $index = null;
            foreach ($rows as $position => $row) {
                if ($key($row)[1] === $after) {
                    $index = $position;
                }
            }
            if ($index === null) {
                return [];
            }
            $rows = array_slice($rows, $index + 1);
        }

        return array_slice($rows, 0, max(1, $limit));
    }

    /**
     * The map key of an idempotency record.
     */
    private static function idempotencyKey(LedgerId $ledger, ActorRef $actor, OperationName $operation, IdempotencyKey $key): string
    {
        return $ledger->value . "\0" . $actor->value . "\0" . $operation->value . "\0" . $key->value;
    }
}
