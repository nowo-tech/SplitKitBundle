<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Internal;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Exception\LedgerInvariantBrokenException;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;

use function count;

/**
 * The working set of one write-unit attempt: the locked ledger and its locked members, the balance deltas and member
 * changes of the operation. {@see finish()} writes the changed members, checks that the balances add up to zero
 * (`SPLIT_013`) and bumps the ledger revision. A new instance per attempt (never a service).
 *
 * @internal
 */
final class LedgerUnit
{
    /** @var array<string, Member> by id */
    private array $members = [];

    /** @var array<string, true> ids of changed members */
    private array $changed = [];

    /** @var array<string, true> ids of members whose balance changed */
    private array $moved = [];

    private bool $dirty = false;

    /**
     * @param list<Member> $members the locked members
     */
    public function __construct(public Ledger $ledger, array $members)
    {
        foreach ($members as $member) {
            // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
            $this->members[$member->id->value] = $member;
        }
    }

    /**
     * The revision the ledger gets when this unit commits.
     */
    public function nextRevision(): int
    {
        return $this->ledger->revision->value + 1;
    }

    /**
     * The member with this ref, or null.
     */
    public function member(MemberRef $ref): ?Member
    {
        foreach ($this->members as $member) {
            if ($member->ref->equals($ref)) {
                return $member;
            }
        }

        return null;
    }

    /**
     * The member with this id.
     */
    public function memberById(MemberId $id): ?Member
    {
        return $this->members[$id->value] ?? null;
    }

    /**
     * The `Active` member whose ref equals the actor, or null.
     */
    public function actorMember(ActorRef $actor): ?MemberRef
    {
        foreach ($this->members as $member) {
            if ($member->isActive() && $member->ref->value === $actor->value) {
                return $member->ref;
            }
        }

        return null;
    }

    /**
     * The number of members.
     */
    public function memberCount(): int
    {
        return count($this->members);
    }

    /**
     * Adds a new member (inserted by the caller).
     */
    public function added(Member $member): void
    {
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->members[$member->id->value] = $member;
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->dirty = true;
    }

    /**
     * Replaces a member (written by {@see finish()}).
     */
    public function replace(Member $member): void
    {
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->members[$member->id->value] = $member;
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->changed[$member->id->value] = true;
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->dirty = true;
    }

    /**
     * Applies balance deltas by member id.
     *
     * @param array<string, int> $deltas
     */
    public function apply(array $deltas): void
    {
        foreach ($deltas as $id => $delta) {
            $id = (string) $id;
            if ($delta === 0) {
                continue;
            }
            $member = $this->members[$id] ?? throw new LedgerInvariantBrokenException();
            $this->replace($member->withNet($member->netMinor + $delta));
            // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
            $this->moved[$id] = true;
        }
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->dirty = true;
    }

    /**
     * Replaces the ledger row (status, currency); written by {@see finish()}.
     */
    public function changeLedger(Ledger $ledger): void
    {
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->ledger = $ledger;
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->dirty = true;
    }

    /**
     * Whether the unit wrote or will write anything.
     */
    public function isDirty(): bool
    {
        return $this->dirty;
    }

    /**
     * Marks the ledger as written (a fact changed without a member change).
     */
    public function touch(): void
    {
        // @igor-ignore - per-call unit of work created inside one write unit, never a shared service.
        $this->dirty = true;
    }

    /**
     * The refs of the members whose balance changed, in ref byte order.
     *
     * @return list<MemberRef>
     */
    public function movedMembers(): array
    {
        $refs = [];
        foreach (array_keys($this->moved) as $id) {
            $refs[] = $this->members[(string) $id]->ref;
        }
        usort($refs, static fn (MemberRef $a, MemberRef $b): int => strcmp($a->value, $b->value));

        return $refs;
    }

    /**
     * Writes the changed members, checks Σ net = 0, bumps and writes the ledger revision. Called only when the unit
     * {@see isDirty()}.
     *
     * @throws LedgerInvariantBrokenException
     */
    public function finish(LedgerStoreInterface $store, DateTimeImmutable $now): Ledger
    {
        $nets = [];
        foreach ($this->members as $id => $member) {
            $nets[(string) $id] = $member->netMinor;
        }
        if (array_sum($nets) !== 0) {
            throw new LedgerInvariantBrokenException();
        }
        foreach (array_keys($this->changed) as $id) {
            $store->updateMember($this->members[(string) $id]);
        }
        $ledger = $this->ledger->with(revision: $this->ledger->revision->next(), updatedAt: $now);
        $store->updateLedger($ledger);

        return $ledger;
    }
}
