<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Ledger\BalanceFacts;
use Nowo\SplitKitBundle\Domain\Ledger\Expense;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\IdempotencyRecord;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Ledger\ShareLine;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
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
use Nowo\SplitKitBundle\Domain\Model\SplitMode;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;

use const SORT_STRING;

/**
 * The ledger storage on the bundle tables through DBAL (contract sections 9–10). Locks: `SELECT … FOR UPDATE` on
 * MySQL / MariaDB / PostgreSQL (primary-key lookups: record locks, no gap locks); on SQLite the ledger lock is an
 * `UPDATE … SET revision = revision` that takes the database write lock, and the later reads need no row lock.
 * The reads after the ledger lock are plain in a unit with its own transaction and locking (`FOR UPDATE`) in a unit
 * nested in a host transaction, whose older REPEATABLE READ snapshot a plain read could see (F1, QSA-1). Never
 * touches an entity manager. Stateless apart from the table names.
 */
final readonly class DbalLedgerStore implements LedgerStoreInterface
{
    public const LEDGER      = 'split_ledger';
    public const MEMBER      = 'split_member';
    public const EXPENSE     = 'split_expense';
    public const REVISION    = 'split_expense_revision';
    public const SHARE       = 'split_expense_share';
    public const SETTLEMENT  = 'split_settlement';
    public const IDEMPOTENCY = 'split_idempotency';

    /** Stored date-time format (UTC, whole seconds). */
    private const DATE_TIME = 'Y-m-d H:i:s';

    private string $ledger;

    private string $member;

    private string $expense;

    private string $revision;

    private string $share;

    private string $settlement;

    private string $idempotency;

    /**
     * Builds the store.
     */
    public function __construct(private Connection $connection, TableNames $tables = new TableNames())
    {
        $this->ledger      = $tables->of(self::LEDGER);
        $this->member      = $tables->of(self::MEMBER);
        $this->expense     = $tables->of(self::EXPENSE);
        $this->revision    = $tables->of(self::REVISION);
        $this->share       = $tables->of(self::SHARE);
        $this->settlement  = $tables->of(self::SETTLEMENT);
        $this->idempotency = $tables->of(self::IDEMPOTENCY);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function findLedger(LedgerRef $ref): ?Ledger
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->ledger . ' WHERE ledger_ref = ?', [$ref->value]);

        return $row === false ? null : $this->ledgerOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function findLedgerById(LedgerId $id): ?Ledger
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->ledger . ' WHERE id = ?', [$id->value]);

        return $row === false ? null : $this->ledgerOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function ledgerIds(?LedgerId $after, int $limit): array
    {
        $sql = 'SELECT id FROM ' . $this->ledger . ($after instanceof LedgerId ? ' WHERE id > ?' : '') . ' ORDER BY id' . $this->limit($limit);

        return array_map(static fn (mixed $id): LedgerId => new LedgerId(Row::string($id)), $this->connection->fetchFirstColumn($sql, $after instanceof LedgerId ? [$after->value] : []));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function members(LedgerId $ledger): array
    {
        $members = array_map($this->memberOf(...), $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->member . ' WHERE ledger_id = ?', [$ledger->value]));
        usort($members, static fn (Member $a, Member $b): int => strcmp($a->ref->value, $b->ref->value));

        return $members;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function findExpense(LedgerId $ledger, ExpenseId $expense): ?Expense
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->expense . ' WHERE id = ? AND ledger_id = ?', [$expense->value, $ledger->value]);

        return $row === false ? null : $this->expenseOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function findSettlement(LedgerId $ledger, SettlementId $settlement): ?Settlement
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->settlement . ' WHERE id = ? AND ledger_id = ?', [$settlement->value, $ledger->value]);

        return $row === false ? null : $this->settlementOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function latestRecordedSettlementRevision(LedgerId $ledger): ?int
    {
        $revision = $this->connection->fetchOne('SELECT MAX(ledger_revision) FROM ' . $this->settlement . " WHERE ledger_id = ? AND status = 'recorded'", [$ledger->value]);

        return is_numeric($revision) ? (int) $revision : null;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function revision(ExpenseId $expense, Revision $revision): ?ExpenseRevision
    {
        $rows = $this->revisionsOf(
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->revision . ' WHERE expense_id = ? AND revision = ?', [$expense->value, $revision->value]),
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->share . ' WHERE expense_id = ? AND revision = ?', [$expense->value, $revision->value]),
        );

        return $rows[0] ?? null;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function lockRevision(ExpenseId $expense, Revision $revision): ?ExpenseRevision
    {
        $rows = $this->revisionsOf(
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->revision . ' WHERE expense_id = ? AND revision = ?' . $this->underLedgerLock(), [$expense->value, $revision->value]),
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->share . ' WHERE expense_id = ? AND revision = ?' . $this->underLedgerLock(), [$expense->value, $revision->value]),
        );

        return $rows[0] ?? null;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function revisions(ExpenseId $expense): array
    {
        return $this->revisionsOf(
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->revision . ' WHERE expense_id = ? ORDER BY revision', [$expense->value]),
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->share . ' WHERE expense_id = ?', [$expense->value]),
        );
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function expenses(LedgerId $ledger, ?ExpenseId $after, int $limit): array
    {
        [$where, $params] = $this->keyset($this->expense, 'created_at', $ledger, $after?->value);
        if ($where === null) {
            return [];
        }

        return array_map($this->expenseOf(...), $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->expense . ' WHERE ' . $where . ' ORDER BY created_at DESC, id DESC' . $this->limit($limit), $params));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function settlements(LedgerId $ledger, ?SettlementId $after, int $limit): array
    {
        [$where, $params] = $this->keyset($this->settlement, 'recorded_at', $ledger, $after?->value);
        if ($where === null) {
            return [];
        }

        return array_map($this->settlementOf(...), $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->settlement . ' WHERE ' . $where . ' ORDER BY recorded_at DESC, id DESC' . $this->limit($limit), $params));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function balanceFacts(LedgerId $ledger): BalanceFacts
    {
        $join = ' JOIN ' . $this->expense . " e ON e.id = r.expense_id AND e.current_revision = r.revision WHERE e.ledger_id = ? AND e.status = 'active'";

        $lock = $this->underLedgerLock();

        return new BalanceFacts(
            $this->revisionsOf(
                $this->connection->fetchAllAssociative('SELECT r.* FROM ' . $this->revision . ' r' . $join . $lock, [$ledger->value]),
                $this->connection->fetchAllAssociative('SELECT r.* FROM ' . $this->share . ' r' . $join . $lock, [$ledger->value]),
            ),
            array_map($this->settlementOf(...), $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->settlement . " WHERE ledger_id = ? AND status = 'recorded'" . $lock, [$ledger->value])),
        );
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function hasFacts(LedgerId $ledger): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM ' . $this->expense . ' WHERE ledger_id = ?' . $this->limit(1) . $this->underLedgerLock(), [$ledger->value]) !== false
            || $this->connection->fetchOne('SELECT 1 FROM ' . $this->settlement . ' WHERE ledger_id = ?' . $this->limit(1) . $this->underLedgerLock(), [$ledger->value]) !== false;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function ledgerIdsOfMember(MemberRef $member): array
    {
        $ids = $this->connection->fetchFirstColumn('SELECT ledger_id FROM ' . $this->member . ' WHERE member_ref = ? ORDER BY ledger_id', [$member->value]);

        return array_map(static fn (mixed $id): LedgerId => new LedgerId(Row::string($id)), $ids);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function lockLedger(LedgerId $ledger): ?Ledger
    {
        if ($this->isSqlite()) {
            // Takes the database write lock first, so no other writer interleaves (SQLite has no row locks).
            $this->connection->executeStatement('UPDATE ' . $this->ledger . ' SET revision = revision WHERE id = ?', [$ledger->value]);
        }
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->ledger . ' WHERE id = ?' . $this->forUpdate(), [$ledger->value]);

        return $row === false ? null : $this->ledgerOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function lockMembers(LedgerId $ledger): array
    {
        return array_map($this->memberOf(...), $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->member . ' WHERE ledger_id = ? ORDER BY id' . $this->underLedgerLock(), [$ledger->value]));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function lockExpense(LedgerId $ledger, ExpenseId $expense): ?Expense
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->expense . ' WHERE id = ? AND ledger_id = ?' . $this->underLedgerLock(), [$expense->value, $ledger->value]);

        return $row === false ? null : $this->expenseOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function lockSettlement(LedgerId $ledger, SettlementId $settlement): ?Settlement
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->settlement . ' WHERE id = ? AND ledger_id = ?' . $this->underLedgerLock(), [$settlement->value, $ledger->value]);

        return $row === false ? null : $this->settlementOf($row);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function findIdempotency(LedgerId $ledger, ActorRef $actor, OperationName $operation, IdempotencyKey $key): ?IdempotencyRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . $this->idempotency . ' WHERE ledger_id = ? AND actor_ref = ? AND operation = ? AND idem_key = ?' . $this->underLedgerLock(),
            [$ledger->value, $actor->value, $operation->value, $key->value],
        );
        if ($row === false) {
            return null;
        }

        return new IdempotencyRecord(
            $ledger,
            $actor,
            $operation,
            $key,
            Row::string($row['request_hash']),
            Row::string($row['result_id']),
            Row::int($row['result_revision']),
            Row::date($row['created_at']),
        );
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function hasRecordedSettlementAfter(LedgerId $ledger, int $ledgerRevision): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM ' . $this->settlement . " WHERE ledger_id = ? AND status = 'recorded' AND ledger_revision > ?" . $this->limit(1) . $this->underLedgerLock(),
            [$ledger->value, $ledgerRevision],
            [ParameterType::STRING, ParameterType::INTEGER],
        ) !== false;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function insertLedger(Ledger $ledger): bool
    {
        return DbalSql::insertIgnore($this->connection, $this->ledger, [
            'id'          => $ledger->id->value,
            'ledger_ref'  => $ledger->ref->value,
            'currency'    => $ledger->currency->value,
            'minor_units' => $ledger->minorUnits->value,
            'status'      => $ledger->status->value,
            'revision'    => $ledger->revision->value,
            'created_at'  => self::format($ledger->createdAt),
            'updated_at'  => self::format($ledger->updatedAt),
        ], ['ledger_ref']) === 1;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function updateLedger(Ledger $ledger): void
    {
        $this->connection->update($this->ledger, [
            'currency'    => $ledger->currency->value,
            'minor_units' => $ledger->minorUnits->value,
            'status'      => $ledger->status->value,
            'revision'    => $ledger->revision->value,
            'updated_at'  => self::format($ledger->updatedAt),
        ], ['id' => $ledger->id->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function insertMember(Member $member): void
    {
        $this->connection->insert($this->member, ['id' => $member->id->value, 'ledger_id' => $member->ledgerId->value] + $this->memberRow($member));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function updateMember(Member $member): void
    {
        $this->connection->update($this->member, $this->memberRow($member), ['id' => $member->id->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function insertExpense(Expense $expense, ExpenseRevision $revision): void
    {
        $this->connection->insert($this->expense, ['id' => $expense->id->value, 'ledger_id' => $expense->ledgerId->value, 'created_by' => $expense->createdBy->value, 'created_at' => self::format($expense->createdAt), 'ledger_revision' => $expense->ledgerRevision] + $this->expenseRow($expense));
        $this->insertRevision($revision);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function insertRevision(ExpenseRevision $revision): void
    {
        $this->connection->insert($this->revision, [
            'expense_id'      => $revision->expenseId->value,
            'revision'        => $revision->revision->value,
            'payer_member_id' => $revision->payer->value,
            'total_minor'     => $revision->totalMinor,
            'mode'            => $revision->mode->value,
            'label'           => $revision->label,
            'occurred_on'     => $revision->occurredOn,
            'external_ref'    => $revision->externalRef,
            'author'          => $revision->author->value,
            'created_at'      => self::format($revision->createdAt),
            'reason'          => $revision->reason,
        ]);
        foreach ($revision->shares as $share) {
            $this->connection->insert($this->share, [
                'expense_id'   => $revision->expenseId->value,
                'revision'     => $revision->revision->value,
                'member_id'    => $share->member->value,
                'weight'       => $share->weight,
                'amount_minor' => $share->amountMinor,
            ]);
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function updateExpense(Expense $expense): void
    {
        $this->connection->update($this->expense, $this->expenseRow($expense), ['id' => $expense->id->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function redactExpense(ExpenseId $expense): void
    {
        $this->connection->executeStatement('UPDATE ' . $this->revision . ' SET label = NULL, reason = NULL WHERE expense_id = ?', [$expense->value]);
        $this->connection->executeStatement('UPDATE ' . $this->expense . ' SET void_reason = NULL WHERE id = ?', [$expense->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function insertSettlement(Settlement $settlement): void
    {
        $this->connection->insert($this->settlement, [
            'id'              => $settlement->id->value,
            'ledger_id'       => $settlement->ledgerId->value,
            'from_member_id'  => $settlement->from->value,
            'to_member_id'    => $settlement->to->value,
            'amount_minor'    => $settlement->amountMinor,
            'recorded_by'     => $settlement->recordedBy->value,
            'recorded_at'     => self::format($settlement->recordedAt),
            'ledger_revision' => $settlement->ledgerRevision,
        ] + $this->settlementRow($settlement));
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function updateSettlement(Settlement $settlement): void
    {
        $this->connection->update($this->settlement, $this->settlementRow($settlement), ['id' => $settlement->id->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function insertIdempotency(IdempotencyRecord $record): void
    {
        $this->connection->insert($this->idempotency, [
            'ledger_id'       => $record->ledgerId->value,
            'actor_ref'       => $record->actor->value,
            'operation'       => $record->operation->value,
            'idem_key'        => $record->key->value,
            'request_hash'    => $record->requestHash,
            'result_id'       => $record->resultId,
            'result_revision' => $record->resultRevision,
            'created_at'      => self::format($record->createdAt),
        ]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function replaceActor(LedgerId $ledger, ActorRef $actor, ActorRef $pseudonym): void
    {
        $params = [$pseudonym->value, $ledger->value, $actor->value];
        foreach ([[$this->expense, 'created_by'], [$this->expense, 'voided_by'], [$this->settlement, 'recorded_by'], [$this->settlement, 'voided_by']] as [$table, $column]) {
            $this->connection->executeStatement('UPDATE ' . $table . ' SET ' . $column . ' = ? WHERE ledger_id = ? AND ' . $column . ' = ?', $params);
        }
        $this->connection->executeStatement(
            'UPDATE ' . $this->revision . ' SET author = ? WHERE author = ? AND expense_id IN (SELECT id FROM ' . $this->expense . ' WHERE ledger_id = ?)',
            [$pseudonym->value, $actor->value, $ledger->value],
        );
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function deleteIdempotencyOfActor(LedgerId $ledger, ActorRef $actor): void
    {
        $this->connection->executeStatement('DELETE FROM ' . $this->idempotency . ' WHERE ledger_id = ? AND actor_ref = ?', [$ledger->value, $actor->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function purgeChunk(LedgerId $ledger, int $limit): int
    {
        $keys = $this->connection->fetchAllAssociative('SELECT actor_ref, operation, idem_key FROM ' . $this->idempotency . ' WHERE ledger_id = ? ORDER BY actor_ref, operation, idem_key' . $this->limit($limit), [$ledger->value]);
        if ($keys !== []) {
            $deleted = 0;
            foreach ($keys as $key) {
                $deleted += (int) $this->connection->executeStatement(
                    'DELETE FROM ' . $this->idempotency . ' WHERE ledger_id = ? AND actor_ref = ? AND operation = ? AND idem_key = ?',
                    [$ledger->value, Row::string($key['actor_ref']), Row::string($key['operation']), Row::string($key['idem_key'])],
                );
            }

            return $deleted;
        }
        $expenses = $this->connection->fetchFirstColumn('SELECT id FROM ' . $this->expense . ' WHERE ledger_id = ? ORDER BY id' . $this->limit($limit), [$ledger->value]);
        if ($expenses !== []) {
            $deleted = 0;
            foreach ([$this->share => 'expense_id', $this->revision => 'expense_id', $this->expense => 'id'] as $table => $column) {
                $deleted += (int) $this->connection->executeStatement('DELETE FROM ' . $table . ' WHERE ' . $column . ' IN (?)', [$expenses], [ArrayParameterType::STRING]);
            }

            return $deleted;
        }
        foreach ([$this->settlement, $this->member] as $table) {
            $ids = $this->connection->fetchFirstColumn('SELECT id FROM ' . $table . ' WHERE ledger_id = ? ORDER BY id' . $this->limit($limit), [$ledger->value]);
            if ($ids !== []) {
                return (int) $this->connection->executeStatement('DELETE FROM ' . $table . ' WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
            }
        }

        return 0;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function deleteLedger(LedgerId $ledger): void
    {
        $this->connection->delete($this->ledger, ['id' => $ledger->value]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DbalException
     */
    public function purgeIdempotencyBefore(DateTimeImmutable $before, int $limit): int
    {
        $keys    = $this->connection->fetchAllAssociative('SELECT ledger_id, actor_ref, operation, idem_key FROM ' . $this->idempotency . ' WHERE created_at < ? ORDER BY created_at' . $this->limit($limit), [self::format($before)]);
        $deleted = 0;
        foreach ($keys as $key) {
            $deleted += (int) $this->connection->executeStatement(
                'DELETE FROM ' . $this->idempotency . ' WHERE ledger_id = ? AND actor_ref = ? AND operation = ? AND idem_key = ?',
                [Row::string($key['ledger_id']), Row::string($key['actor_ref']), Row::string($key['operation']), Row::string($key['idem_key'])],
            );
        }

        return $deleted;
    }

    /**
     * The keyset condition after the row `$after` (newest first), or null when that row is not in the ledger.
     *
     * @throws DbalException
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function keyset(string $table, string $column, LedgerId $ledger, ?string $after): array
    {
        if ($after === null) {
            return ['ledger_id = ?', [$ledger->value]];
        }
        $at = $this->connection->fetchOne('SELECT ' . $column . ' FROM ' . $table . ' WHERE id = ? AND ledger_id = ?', [$after, $ledger->value]);
        if ($at === false) {
            return [null, []];
        }
        $at = Row::string($at);

        return ['ledger_id = ? AND (' . $column . ' < ? OR (' . $column . ' = ? AND id < ?))', [$ledger->value, $at, $at, $after]];
    }

    /**
     * ` FOR UPDATE`, except on SQLite (the ledger lock already holds the database write lock).
     */
    private function forUpdate(): string
    {
        return $this->isSqlite() ? '' : ' FOR UPDATE';
    }

    /**
     * The lock clause of a read taken after the ledger row lock, of rows only ever written under that lock (members,
     * facts, idempotency records). In a unit with its own transaction (nesting level 1: READ COMMITTED on MySQL /
     * MariaDB, set by the write runner; PostgreSQL's level) a plain read already sees the latest committed rows and
     * locks nothing, so it never makes writers of other ledgers wait (InnoDB locks every row an index scan touches,
     * even at READ COMMITTED). Nested in a host transaction, whose older REPEATABLE READ snapshot a plain read could
     * see, it is `FOR UPDATE` (QSA-1).
     */
    private function underLedgerLock(): string
    {
        return $this->connection->getTransactionNestingLevel() > 1 ? $this->forUpdate() : '';
    }

    /**
     * ` LIMIT n` (an integer, never a bound parameter).
     */
    private function limit(int $limit): string
    {
        return ' LIMIT ' . max(1, $limit);
    }

    /**
     * Whether the connection is SQLite.
     *
     * @throws DbalException
     */
    private function isSqlite(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }

    /**
     * Columns of a member update.
     *
     * @return array<string, int|string|null>
     */
    private function memberRow(Member $member): array
    {
        return [
            'member_ref' => $member->ref->value,
            'label'      => $member->label,
            'status'     => $member->status->value,
            'net_minor'  => $member->netMinor,
            'joined_at'  => self::format($member->joinedAt),
            'left_at'    => $member->leftAt instanceof DateTimeImmutable ? self::format($member->leftAt) : null,
            'erased_at'  => $member->erasedAt instanceof DateTimeImmutable ? self::format($member->erasedAt) : null,
        ];
    }

    /**
     * Columns of an expense update.
     *
     * @return array<string, int|string|null>
     */
    private function expenseRow(Expense $expense): array
    {
        return [
            'current_revision' => $expense->currentRevision->value,
            'status'           => $expense->status->value,
            'created_by'       => $expense->createdBy->value,
            'voided_at'        => $expense->voidedAt instanceof DateTimeImmutable ? self::format($expense->voidedAt) : null,
            'voided_by'        => $expense->voidedBy?->value,
            'void_reason'      => $expense->voidReason,
        ];
    }

    /**
     * Columns of a settlement update.
     *
     * @return array<string, string|null>
     */
    private function settlementRow(Settlement $settlement): array
    {
        return [
            'note'        => $settlement->note,
            'status'      => $settlement->status->value,
            'recorded_by' => $settlement->recordedBy->value,
            'voided_at'   => $settlement->voidedAt instanceof DateTimeImmutable ? self::format($settlement->voidedAt) : null,
            'voided_by'   => $settlement->voidedBy?->value,
            'void_reason' => $settlement->voidReason,
        ];
    }

    /**
     * A ledger from its row.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function ledgerOf(array $row): Ledger
    {
        return new Ledger(
            new LedgerId(Row::string($row['id'])),
            new LedgerRef(Row::string($row['ledger_ref'])),
            new CurrencyCode(Row::string($row['currency'])),
            new MinorUnits(Row::int($row['minor_units'])),
            LedgerStatus::from(Row::string($row['status'])),
            new Revision(Row::int($row['revision'])),
            Row::date($row['created_at']),
            Row::date($row['updated_at']),
        );
    }

    /**
     * A member from its row.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function memberOf(array $row): Member
    {
        return new Member(
            new MemberId(Row::string($row['id'])),
            new LedgerId(Row::string($row['ledger_id'])),
            new MemberRef(Row::string($row['member_ref'])),
            Row::nullableString($row['label']),
            MemberStatus::from(Row::string($row['status'])),
            Row::int($row['net_minor']),
            Row::date($row['joined_at']),
            Row::nullableDate($row['left_at']),
            Row::nullableDate($row['erased_at']),
        );
    }

    /**
     * An expense head from its row.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function expenseOf(array $row): Expense
    {
        $voidedBy = Row::nullableString($row['voided_by']);

        return new Expense(
            new ExpenseId(Row::string($row['id'])),
            new LedgerId(Row::string($row['ledger_id'])),
            new Revision(Row::int($row['current_revision'])),
            ExpenseStatus::from(Row::string($row['status'])),
            new ActorRef(Row::string($row['created_by'])),
            Row::date($row['created_at']),
            Row::int($row['ledger_revision']),
            Row::nullableDate($row['voided_at']),
            $voidedBy === null ? null : new ActorRef($voidedBy),
            Row::nullableString($row['void_reason']),
        );
    }

    /**
     * A settlement from its row.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function settlementOf(array $row): Settlement
    {
        $voidedBy = Row::nullableString($row['voided_by']);

        return new Settlement(
            new SettlementId(Row::string($row['id'])),
            new LedgerId(Row::string($row['ledger_id'])),
            new MemberId(Row::string($row['from_member_id'])),
            new MemberId(Row::string($row['to_member_id'])),
            Row::int($row['amount_minor']),
            Row::nullableString($row['note']),
            new ActorRef(Row::string($row['recorded_by'])),
            Row::date($row['recorded_at']),
            Row::int($row['ledger_revision']),
            SettlementStatus::from(Row::string($row['status'])),
            Row::nullableDate($row['voided_at']),
            $voidedBy === null ? null : new ActorRef($voidedBy),
            Row::nullableString($row['void_reason']),
        );
    }

    /**
     * Revisions from their rows and the share rows (grouped by expense and revision; shares in member id order).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $shareRows
     *
     * @throws InvalidValueException
     *
     * @return list<ExpenseRevision>
     */
    private function revisionsOf(array $rows, array $shareRows): array
    {
        $shares = [];
        foreach ($shareRows as $share) {
            $shares[Row::string($share['expense_id']) . '#' . Row::int($share['revision'])][Row::string($share['member_id'])] = new ShareLine(
                new MemberId(Row::string($share['member_id'])),
                Row::int($share['weight']),
                Row::int($share['amount_minor']),
            );
        }
        $out = [];
        foreach ($rows as $row) {
            $lines = $shares[Row::string($row['expense_id']) . '#' . Row::int($row['revision'])] ?? [];
            ksort($lines, SORT_STRING);
            $out[] = new ExpenseRevision(
                new ExpenseId(Row::string($row['expense_id'])),
                new Revision(Row::int($row['revision'])),
                new MemberId(Row::string($row['payer_member_id'])),
                Row::int($row['total_minor']),
                SplitMode::from(Row::string($row['mode'])),
                array_values($lines),
                Row::nullableString($row['label']),
                Row::nullableDay($row['occurred_on']),
                Row::nullableString($row['external_ref']),
                new ActorRef(Row::string($row['author'])),
                Row::date($row['created_at']),
                Row::nullableString($row['reason']),
            );
        }

        return $out;
    }

    /**
     * The stored text of a date-time (UTC, whole seconds).
     */
    private static function format(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_TIME);
    }
}
