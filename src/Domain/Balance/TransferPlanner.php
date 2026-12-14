<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Balance;

use function count;

/**
 * Suggested transfers (contract section 8.2, Q-SPL-2), pure and deterministic.
 *
 * - `sk-min-1` (k ≤ `exactMaxMembers`, max 16): the minimum number of transfers is `k − g`, `g` the largest number of
 *   disjoint zero-sum groups; a subset DP finds the groups (ties: lowest index), the greedy settles each group.
 * - `sk-greedy-1` above: exact pairs first, then the largest debtor pays the largest creditor; at most `k − 1`.
 *
 * Every tie is broken by member ref byte order; the input order never matters.
 */
final class TransferPlanner
{
    /** Exact algorithm name. */
    public const EXACT = 'sk-min-1';

    /** Greedy algorithm name. */
    public const GREEDY = 'sk-greedy-1';

    /** Hard ceiling of the exact algorithm (2^16 subsets). */
    public const MAX_EXACT_MEMBERS = 16;

    /**
     * The plan for the given balances (zero balances are ignored).
     *
     * @param list<MemberNet> $nets
     */
    public static function plan(array $nets, int $exactMaxMembers = 12): TransferPlan
    {
        $nonZero = array_values(array_filter($nets, static fn (MemberNet $net): bool => $net->netMinor !== 0));
        usort($nonZero, static fn (MemberNet $a, MemberNet $b): int => strcmp($a->member->value, $b->member->value));
        $count = count($nonZero);
        if ($count <= min(max(0, $exactMaxMembers), self::MAX_EXACT_MEMBERS)) {
            $transfers = [];
            foreach (self::groups($nonZero) as $group) {
                array_push($transfers, ...self::settleLargest($group));
            }

            return new TransferPlan(self::EXACT, true, self::sortedTransfers($transfers));
        }

        return new TransferPlan(self::GREEDY, false, self::sortedTransfers(self::greedy($nonZero)));
    }

    /**
     * The zero-sum groups of the exact algorithm, each a list of members in ref order.
     *
     * @param list<MemberNet> $members sorted by ref, non-zero
     *
     * @return list<list<MemberNet>>
     */
    private static function groups(array $members): array
    {
        $count = count($members);
        $full  = (1 << $count) - 1;
        $sum   = [0];
        $best  = [0];
        $pick  = [0];
        $bit   = [];
        for ($i = 0; $i < $count; ++$i) {
            $bit[1 << $i] = $i;
        }
        for ($mask = 1; $mask <= $full; ++$mask) {
            $low        = $mask & -$mask;
            $sum[$mask] = $sum[$mask ^ $low] + $members[$bit[$low]]->netMinor;
            $bestValue  = -1;
            $bestIndex  = 0;
            for ($i = 0; $i < $count; ++$i) {
                if (($mask >> $i & 1) === 1 && $best[$mask ^ (1 << $i)] > $bestValue) {
                    $bestValue = $best[$mask ^ (1 << $i)];
                    $bestIndex = $i;
                }
            }
            $best[$mask] = $bestValue + ($sum[$mask] === 0 ? 1 : 0);
            $pick[$mask] = $bestIndex;
        }
        // Walk from the full set down to the empty set; the visited masks reversed are growing prefixes, cut at each
        // zero-sum prefix.
        $order = [];
        for ($mask = $full; $mask !== 0; $mask ^= 1 << ($pick[$mask] ?? 0)) {
            $order[] = $mask;
        }
        $groups   = [];
        $previous = 0;
        foreach (array_reverse($order) as $mask) {
            if (($sum[$mask] ?? 1) === 0) {
                $group = [];
                for ($i = 0; $i < $count; ++$i) {
                    if (($mask >> $i & 1) === 1 && ($previous >> $i & 1) === 0) {
                        $group[] = $members[$i];
                    }
                }
                $groups[] = $group;
                $previous = $mask;
            }
        }

        return $groups;
    }

    /**
     * The greedy algorithm: exact pairs, then the largest debtor pays the largest creditor.
     *
     * @param list<MemberNet> $members sorted by ref, non-zero
     *
     * @return list<Transfer>
     */
    private static function greedy(array $members): array
    {
        $debtors   = array_values(array_filter($members, static fn (MemberNet $m): bool => $m->netMinor < 0));
        $creditors = array_values(array_filter($members, static fn (MemberNet $m): bool => $m->netMinor > 0));
        usort($debtors, static fn (MemberNet $a, MemberNet $b): int => ($a->netMinor <=> $b->netMinor) ?: strcmp($a->member->value, $b->member->value));
        $used      = [];
        $transfers = [];
        $left      = [];
        foreach ($debtors as $debtor) {
            foreach ($creditors as $index => $creditor) {
                if (!isset($used[$index]) && $creditor->netMinor === -$debtor->netMinor) {
                    $used[$index] = true;
                    $transfers[]  = new Transfer($debtor->member, $creditor->member, $creditor->netMinor);
                    continue 2;
                }
            }
            $left[] = $debtor;
        }
        foreach ($creditors as $index => $creditor) {
            if (!isset($used[$index])) {
                $left[] = $creditor;
            }
        }

        return [...$transfers, ...self::settleLargest($left)];
    }

    /**
     * Repeatedly: the largest debt (ties: lowest ref) pays the largest credit (ties: lowest ref) `min(debt, credit)`.
     *
     * @param list<MemberNet> $members a zero-sum set
     *
     * @return list<Transfer>
     */
    private static function settleLargest(array $members): array
    {
        $balances = [];
        $refs     = [];
        foreach ($members as $member) {
            $balances[$member->member->value] = $member->netMinor;
            $refs[$member->member->value]     = $member->member;
        }
        $transfers = [];
        while (true) {
            $debtor   = null;
            $creditor = null;
            foreach ($balances as $ref => $net) {
                $ref = (string) $ref;
                if ($net < 0 && ($debtor === null || $net < $balances[$debtor] || ($net === $balances[$debtor] && strcmp($ref, $debtor) < 0))) {
                    $debtor = $ref;
                }
                if ($net > 0 && ($creditor === null || $net > $balances[$creditor] || ($net === $balances[$creditor] && strcmp($ref, $creditor) < 0))) {
                    $creditor = $ref;
                }
            }
            if ($debtor === null || $creditor === null) {
                return $transfers;
            }
            $amount      = min(-$balances[$debtor], $balances[$creditor]);
            $transfers[] = new Transfer($refs[$debtor], $refs[$creditor], $amount);
            $balances[$debtor] += $amount;
            $balances[$creditor] -= $amount;
        }
    }

    /**
     * Sorted by (`from` ref, `to` ref).
     *
     * @param list<Transfer> $transfers
     *
     * @return list<Transfer>
     */
    private static function sortedTransfers(array $transfers): array
    {
        usort($transfers, static fn (Transfer $a, Transfer $b): int => strcmp($a->from->value, $b->from->value) ?: strcmp($a->to->value, $b->to->value));

        return $transfers;
    }
}
