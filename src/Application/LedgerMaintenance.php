<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\SplitKitBundle\Application\Internal\Access;
use Nowo\SplitKitBundle\Application\View\VerifyReport;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Audit\SplitAuditRecord;
use Nowo\SplitKitBundle\Domain\Balance\BalanceSheet;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\SplitKitException;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use const SORT_STRING;

/**
 * Operator maintenance: `verify` (recompute the balances from the facts under the ledger lock, report and optionally
 * repair drift, audited) and the idempotency purge when a TTL is configured. Action `ManageLedger`. Stateless.
 */
final readonly class LedgerMaintenance
{
    /** Ledgers per verify page and rows per purge chunk. */
    public const CHUNK = 500;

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
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
        $this->access = new Access($store, $gate, $actors);
    }

    /**
     * Verifies one ledger, or every ledger when `$ref` is null; `$repair` writes the recomputed balances.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     *
     * @return list<VerifyReport>
     */
    public function verify(?LedgerRef $ref, bool $repair = false, ?SplitContext $context = null): array
    {
        $context = $this->access->context($context);
        if ($ref instanceof LedgerRef) {
            return [$this->verifyLedger($this->access->existingLedger($ref), $repair, $context)];
        }
        $reports = [];
        $after   = null;
        do {
            $ids = $this->store->ledgerIds($after, self::CHUNK);
            foreach ($ids as $id) {
                $ledger = $this->store->findLedgerById($id);
                if ($ledger instanceof Ledger && $ledger->status !== LedgerStatus::Purging) {
                    $reports[] = $this->verifyLedger($ledger, $repair, $context);
                }
                $after = $id;
            }
        } while ($ids !== []);

        return $reports;
    }

    /**
     * Deletes the idempotency records older than `idempotency.ttl` (none when the TTL is null: records live as long
     * as their ledger, Q-SPL-7).
     *
     * @throws TransientStorageFailure
     *
     * @return int records deleted
     */
    public function purgeIdempotency(): int
    {
        $ttl = $this->config->settings()->idempotencyTtlSeconds;
        if ($ttl === null) {
            return 0;
        }
        $before = (new DateTimeImmutable('@' . ($this->clock->now()->getTimestamp() - $ttl)))->setTimezone(new DateTimeZone('UTC'));
        $total  = 0;
        do {
            // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
            $deleted = $this->writer->write(fn (): int => $this->store->purgeIdempotencyBefore($before, self::CHUNK));
            $total += $deleted;
        } while ($deleted > 0);

        return $total;
    }

    /**
     * Verifies (and repairs) one ledger under its lock.
     *
     * @throws SplitKitException
     * @throws TransientStorageFailure
     */
    private function verifyLedger(Ledger $seen, bool $repair, SplitContext $context): VerifyReport
    {
        $actor = $this->access->actor($context);
        $this->access->authorize(SplitAction::ManageLedger, $seen->ref, new SplitSubject(actorMember: Access::actorMember($this->store->members($seen->id), $actor)), $context, $actor);
        /** @var array{0: VerifyReport, 1: int} $outcome */
        // @igor-ignore - the write runner calls the closure inside one write unit and keeps nothing.
        $outcome = $this->writer->write(function () use ($seen, $repair): array {
            $ledger = $this->lock($seen->id);
            $now    = (new DateTimeImmutable('@' . $this->clock->now()->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
            $nets   = BalanceSheet::nets($this->store->balanceFacts($ledger->id));
            $drift  = [];
            $fixed  = [];
            foreach ($this->store->lockMembers($ledger->id) as $member) {
                $expected = $nets[$member->id->value] ?? 0;
                if ($expected !== $member->netMinor) {
                    $drift[$member->ref->value] = ['stored' => $member->netMinor, 'expected' => $expected];
                    $fixed[]                    = $member->withNet($expected);
                }
            }
            ksort($drift, SORT_STRING);
            if (!$repair || $fixed === []) {
                return [new VerifyReport($ledger->ref->value, $drift, false), $ledger->revision->value];
            }
            foreach ($fixed as $member) {
                $this->store->updateMember($member);
            }
            $next = $ledger->revision->next();
            $this->store->updateLedger($ledger->with(revision: $next, updatedAt: $now));

            return [new VerifyReport($ledger->ref->value, $drift, true), $next->value];
        });
        if ($outcome[0]->repaired) {
            $record = new SplitAuditRecord('repair', $seen->ref, $seen->id->value, $outcome[1], null, $actor, $context->channel);
            // @igor-ignore - the write runner runs the closure after the commit and keeps nothing.
            $this->writer->afterCommit(function () use ($record): void {
                try {
                    $this->audit->record($record);
                } catch (Throwable $failure) {
                    // The repair is committed: a failing sink is logged, never reported as a failed repair (QSA-7).
                    $this->logger?->error('Split audit sink failed after a committed write.', ['operation' => $record->operation, 'exception' => $failure::class]);
                }
            });
        }

        return $outcome[0];
    }

    /**
     * Locks a ledger that is not being purged.
     *
     * @throws LedgerNotFoundException
     */
    private function lock(LedgerId $id): Ledger
    {
        $ledger = $this->store->lockLedger($id);
        if (!$ledger instanceof Ledger || $ledger->status === LedgerStatus::Purging) {
            throw new LedgerNotFoundException();
        }

        return $ledger;
    }
}
