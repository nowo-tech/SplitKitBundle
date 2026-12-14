<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Balance;

use Nowo\SplitKitBundle\Domain\Ledger\BalanceFacts;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;

/**
 * Balance maths (contract section 8.1), pure: `net(m) = paid − own shares + settlements sent − settlements received`.
 * Positive: the group owes the member; negative: the member owes. The nets of a ledger always add up to zero.
 */
final class BalanceSheet
{
    /**
     * The balance deltas of an expense revision (`sign` 1 = apply, -1 = reverse), by member id.
     *
     * @return array<string, int>
     */
    public static function revisionDeltas(ExpenseRevision $revision, int $sign = 1): array
    {
        $deltas                          = [];
        $deltas[$revision->payer->value] = $sign * $revision->totalMinor;
        foreach ($revision->shares as $share) {
            $deltas[$share->member->value] = ($deltas[$share->member->value] ?? 0) - $sign * $share->amountMinor;
        }

        return $deltas;
    }

    /**
     * The balance deltas of a settlement (`sign` 1 = apply, -1 = reverse): the payer's debt shrinks, the receiver's
     * credit shrinks.
     *
     * @return array<string, int>
     */
    public static function settlementDeltas(Settlement $settlement, int $sign = 1): array
    {
        return [
            $settlement->from->value => $sign * $settlement->amountMinor,
            $settlement->to->value   => -$sign * $settlement->amountMinor,
        ];
    }

    /**
     * Adds deltas to a map of nets.
     *
     * @param array<string, int> $nets
     * @param array<string, int> $deltas
     *
     * @return array<string, int>
     */
    public static function add(array $nets, array $deltas): array
    {
        foreach ($deltas as $member => $delta) {
            $nets[$member] = ($nets[$member] ?? 0) + $delta;
        }

        return $nets;
    }

    /**
     * The nets recomputed from the facts (`verify`), by member id; members without facts are absent (0).
     *
     * @return array<string, int>
     */
    public static function nets(BalanceFacts $facts): array
    {
        $nets = [];
        foreach ($facts->revisions as $revision) {
            $nets = self::add($nets, self::revisionDeltas($revision));
        }
        foreach ($facts->settlements as $settlement) {
            $nets = self::add($nets, self::settlementDeltas($settlement));
        }

        return $nets;
    }

    /**
     * What `from` may still pay `to` (Q-SPL-3): `min(debt of from, credit of to)`; never past zero on either side.
     */
    public static function pending(int $fromNet, int $toNet): int
    {
        return min(max(0, -$fromNet), max(0, $toNet));
    }
}
