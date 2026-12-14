<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Split;

use Nowo\SplitKitBundle\Domain\Exception\AmountOutOfRangeException;
use Nowo\SplitKitBundle\Domain\Exception\InvalidSplitException;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;

use function count;

use const PHP_INT_MAX;

/**
 * Splits a total in minor units among participants (contract section 7). Pure and deterministic: participants are
 * sorted by member ref byte order, so the input order never matters; parts always add up to the total; leftover
 * units go by largest remainder, ties by member ref byte order (Q-SPL-5). Integer arithmetic only: with
 * `total ≤ 999 999 999 999` and weights ≤ 10 000 every product stays below 2^54.
 */
final class Splitter
{
    /** Hard ceiling of an amount (contract section 6). */
    public const HARD_MAX_AMOUNT = 999_999_999_999;

    /** Basis points of 100 %. */
    public const FULL_BASIS_POINTS = 10_000;

    /** Highest share count of one participant. */
    public const MAX_SHARE_COUNT = 10_000;

    /** Hard ceiling of the participant count. */
    public const HARD_MAX_PARTICIPANTS = 1_000;

    /**
     * The shares, sorted by member ref byte order.
     *
     * @param list<SplitPart> $parts
     *
     * @throws InvalidSplitException
     * @throws AmountOutOfRangeException
     *
     * @return list<SplitShare>
     */
    public static function split(int $totalMinor, SplitMode $mode, array $parts, int $maxParticipants = 200): array
    {
        if ($totalMinor < 1 || $totalMinor > self::HARD_MAX_AMOUNT) {
            throw new AmountOutOfRangeException(self::HARD_MAX_AMOUNT);
        }
        $parts = self::sorted($parts, min($maxParticipants, self::HARD_MAX_PARTICIPANTS));

        return match ($mode) {
            SplitMode::Equal      => self::equal($totalMinor, $parts),
            SplitMode::Exact      => self::exact($totalMinor, $parts),
            SplitMode::Percentage => self::weighted($totalMinor, $parts, true),
            SplitMode::Shares     => self::weighted($totalMinor, $parts, false),
        };
    }

    /**
     * Checks count and duplicates, sorts by member ref byte order.
     *
     * @param list<SplitPart> $parts
     *
     * @throws InvalidSplitException
     *
     * @return list<SplitPart>
     */
    private static function sorted(array $parts, int $max): array
    {
        if ($parts === []) {
            throw new InvalidSplitException(InvalidSplitException::NO_PARTICIPANTS);
        }
        if (count($parts) > $max) {
            throw new InvalidSplitException(InvalidSplitException::TOO_MANY_PARTICIPANTS, ['max' => $max]);
        }
        $seen = [];
        foreach ($parts as $part) {
            if (isset($seen[$part->member->value])) {
                throw new InvalidSplitException(InvalidSplitException::DUPLICATE_PARTICIPANT);
            }
            $seen[$part->member->value] = true;
        }
        usort($parts, static fn (SplitPart $a, SplitPart $b): int => strcmp($a->member->value, $b->member->value));

        return $parts;
    }

    /**
     * Equal parts: the first `total mod n` participants get one unit more.
     *
     * @param list<SplitPart> $parts
     *
     * @throws InvalidSplitException
     *
     * @return list<SplitShare>
     */
    private static function equal(int $total, array $parts): array
    {
        $count = count($parts);
        $base  = intdiv($total, $count);
        $rest  = $total % $count;
        $out   = [];
        foreach ($parts as $index => $part) {
            if ($part->value !== null) {
                throw new InvalidSplitException(InvalidSplitException::VALUE_NOT_ALLOWED);
            }
            $out[] = new SplitShare($part->member, 1, $base + ($index < $rest ? 1 : 0));
        }

        return $out;
    }

    /**
     * Exact amounts that add up to the total (`EXACT_SUM_MISMATCH` with the sum of all parts otherwise).
     *
     * @param list<SplitPart> $parts
     *
     * @throws InvalidSplitException
     *
     * @return list<SplitShare>
     */
    private static function exact(int $total, array $parts): array
    {
        $sum = 0;
        $out = [];
        foreach ($parts as $part) {
            $value = self::value($part);
            // Saturating sum: `sumMinor` is the sum of every part (capped at PHP_INT_MAX), never one part.
            $sum   = $value > PHP_INT_MAX - $sum ? PHP_INT_MAX : $sum + $value;
            $out[] = new SplitShare($part->member, $value, $value);
        }
        if ($sum !== $total) {
            throw new InvalidSplitException(InvalidSplitException::EXACT_SUM_MISMATCH, ['sumMinor' => $sum, 'totalMinor' => $total]);
        }

        return $out;
    }

    /**
     * Percentage (basis points summing to 10 000) or share counts, by the largest-remainder rule.
     *
     * @param list<SplitPart> $parts
     *
     * @throws InvalidSplitException
     *
     * @return list<SplitShare>
     */
    private static function weighted(int $total, array $parts, bool $percentage): array
    {
        $weights = [];
        $sum     = 0;
        foreach ($parts as $part) {
            $value = self::value($part);
            if ($value > ($percentage ? self::FULL_BASIS_POINTS : self::MAX_SHARE_COUNT)) {
                throw new InvalidSplitException(InvalidSplitException::VALUE_OUT_OF_RANGE);
            }
            $weights[] = $value;
            $sum += $value;
        }
        if ($percentage && $sum !== self::FULL_BASIS_POINTS) {
            throw new InvalidSplitException(InvalidSplitException::PERCENT_SUM, ['sum' => $sum]);
        }
        if ($sum === 0) {
            throw new InvalidSplitException(InvalidSplitException::ZERO_TOTAL_WEIGHT);
        }
        $amounts    = [];
        $remainders = [];
        $given      = 0;
        foreach ($weights as $index => $weight) {
            $product            = $total * $weight;
            $amounts[$index]    = intdiv($product, $sum);
            $remainders[$index] = $product % $sum;
            $given += $amounts[$index];
        }
        // Largest remainder first; equal remainders by member ref byte order (the index order, parts are sorted).
        $order = array_keys($weights);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        $left = $total - $given;
        foreach ($order as $index) {
            if ($left === 0) {
                break;
            }
            ++$amounts[$index];
            --$left;
        }
        $out = [];
        foreach ($parts as $index => $part) {
            $out[] = new SplitShare($part->member, $weights[$index], $amounts[$index]);
        }

        return $out;
    }

    /**
     * The value of a weighted or exact part.
     *
     * @throws InvalidSplitException
     */
    private static function value(SplitPart $part): int
    {
        if ($part->value === null) {
            throw new InvalidSplitException(InvalidSplitException::VALUE_MISSING);
        }
        if ($part->value < 0) {
            throw new InvalidSplitException(InvalidSplitException::NEGATIVE_VALUE);
        }

        return $part->value;
    }
}
