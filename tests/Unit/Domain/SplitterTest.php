<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Domain;

use Nowo\SplitKitBundle\Domain\Exception\AmountOutOfRangeException;
use Nowo\SplitKitBundle\Domain\Exception\InvalidSplitException;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;
use Nowo\SplitKitBundle\Domain\Split\SplitPart;
use Nowo\SplitKitBundle\Domain\Split\SplitShare;
use Nowo\SplitKitBundle\Domain\Split\Splitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function assert;

final class SplitterTest extends TestCase
{
    /**
     * @return iterable<string, array{0: int, 1: SplitMode, 2: array<string, int|null>, 3: array<string, int>}>
     */
    public static function tables(): iterable
    {
        yield 'P-04: 100,01 EUR equal among three' => [10001, SplitMode::Equal, ['c' => null, 'a' => null, 'b' => null], ['a' => 3334, 'b' => 3334, 'c' => 3333]];
        yield 'contract 7.7: equal 1000 / 7' => [1000, SplitMode::Equal, ['a' => null, 'b' => null, 'c' => null, 'd' => null, 'e' => null, 'f' => null, 'g' => null], ['a' => 143, 'b' => 143, 'c' => 143, 'd' => 143, 'e' => 143, 'f' => 143, 'g' => 142]];
        yield 'contract 7.7: percent 1000 by 3333/3333/3334 bp' => [1000, SplitMode::Percentage, ['a' => 3333, 'b' => 3333, 'c' => 3334], ['a' => 333, 'b' => 333, 'c' => 334]];
        yield 'contract 7.7: shares 100 by 2:1' => [100, SplitMode::Shares, ['a' => 2, 'b' => 1], ['a' => 67, 'b' => 33]];
        yield 'equal 100 / 3' => [100, SplitMode::Equal, ['carol' => null, 'alice' => null, 'bob' => null], ['alice' => 34, 'bob' => 33, 'carol' => 33]];
        yield 'equal 2 / 3' => [2, SplitMode::Equal, ['b' => null, 'a' => null, 'c' => null], ['a' => 1, 'b' => 1, 'c' => 0]];
        yield 'equal 1 / 1' => [1, SplitMode::Equal, ['solo' => null], ['solo' => 1]];
        yield 'byte order, not locale' => [2, SplitMode::Equal, ['b' => null, 'B' => null, 'a' => null], ['B' => 1, 'a' => 1, 'b' => 0]];
        yield 'exact' => [1000, SplitMode::Exact, ['a' => 250, 'b' => 750, 'c' => 0], ['a' => 250, 'b' => 750, 'c' => 0]];
        yield 'percent 33.33/33.33/33.34' => [100, SplitMode::Percentage, ['a' => 3333, 'b' => 3333, 'c' => 3334], ['a' => 33, 'b' => 33, 'c' => 34]];
        yield 'percent remainder tie by ref' => [1, SplitMode::Percentage, ['b' => 5000, 'a' => 5000], ['a' => 1, 'b' => 0]];
        yield 'percent zero for one' => [999, SplitMode::Percentage, ['a' => 10000, 'b' => 0], ['a' => 999, 'b' => 0]];
        yield 'shares 1:2' => [100, SplitMode::Shares, ['a' => 1, 'b' => 2], ['a' => 33, 'b' => 67]];
        yield 'shares 1:1:1 of 10' => [10, SplitMode::Shares, ['c' => 1, 'b' => 1, 'a' => 1], ['a' => 4, 'b' => 3, 'c' => 3]];
        yield 'shares with a zero' => [7, SplitMode::Shares, ['a' => 0, 'b' => 3], ['a' => 0, 'b' => 7]];
        yield 'largest amount' => [Splitter::HARD_MAX_AMOUNT, SplitMode::Shares, ['a' => 10000, 'b' => 9999], ['a' => 500_025_001_250, 'b' => 499_974_998_749]];
    }

    /**
     * @param array<string, int|null> $parts
     * @param array<string, int> $expected
     */
    #[Test]
    #[DataProvider('tables')]
    public function itSplitsByTheTable(int $total, SplitMode $mode, array $parts, array $expected): void
    {
        $shares = Splitter::split($total, $mode, self::parts($parts));

        self::assertSame($expected, self::amounts($shares));
        self::assertSame($total, array_sum($expected));
    }

    /**
     * @return iterable<string, array{0: int, 1: SplitMode, 2: array<string, int|null>, 3: string}>
     */
    public static function refusals(): iterable
    {
        yield 'no participants' => [10, SplitMode::Equal, [], InvalidSplitException::NO_PARTICIPANTS];
        yield 'value on equal' => [10, SplitMode::Equal, ['a' => 1], InvalidSplitException::VALUE_NOT_ALLOWED];
        yield 'missing exact' => [10, SplitMode::Exact, ['a' => null], InvalidSplitException::VALUE_MISSING];
        yield 'negative' => [10, SplitMode::Shares, ['a' => -1], InvalidSplitException::NEGATIVE_VALUE];
        yield 'exact above total' => [10, SplitMode::Exact, ['a' => 11], InvalidSplitException::EXACT_SUM_MISMATCH];
        yield 'exact short' => [10, SplitMode::Exact, ['a' => 4, 'b' => 5], InvalidSplitException::EXACT_SUM_MISMATCH];
        yield 'percent not 100' => [10, SplitMode::Percentage, ['a' => 5000, 'b' => 4999], InvalidSplitException::PERCENT_SUM];
        yield 'percent above 100' => [10, SplitMode::Percentage, ['a' => 10001], InvalidSplitException::VALUE_OUT_OF_RANGE];
        yield 'shares too many' => [10, SplitMode::Shares, ['a' => 10001], InvalidSplitException::VALUE_OUT_OF_RANGE];
        yield 'zero weight' => [10, SplitMode::Shares, ['a' => 0, 'b' => 0], InvalidSplitException::ZERO_TOTAL_WEIGHT];
    }

    /**
     * @param array<string, int|null> $parts
     */
    #[Test]
    #[DataProvider('refusals')]
    public function itRefuses(int $total, SplitMode $mode, array $parts, string $rule): void
    {
        try {
            Splitter::split($total, $mode, self::parts($parts));
            self::fail('Split accepted.');
        } catch (InvalidSplitException $e) {
            self::assertSame($rule, $e->rule);
            self::assertSame('split_kit.error.invalid_split.' . $rule, $e->getMessage());
            self::assertSame('SPLIT_003', $e->errorCode());
            self::assertSame(422, $e->httpStatus());
            self::assertSame(2, $e->exitCode());
        }
    }

    /**
     * `sumMinor` is the sum of every part, not the offending one; saturated at PHP_INT_MAX.
     *
     * @param array<string, int> $parts
     */
    #[Test]
    #[DataProvider('exactMismatches')]
    public function anExactMismatchReportsTheSumOfAllParts(int $total, array $parts, int $sum): void
    {
        try {
            Splitter::split($total, SplitMode::Exact, self::parts($parts));
            self::fail('Split accepted.');
        } catch (InvalidSplitException $e) {
            self::assertSame(InvalidSplitException::EXACT_SUM_MISMATCH, $e->rule);
            self::assertSame($sum, $e->parameters()['sumMinor']);
            self::assertSame($total, $e->parameters()['totalMinor']);
        }
    }

    /**
     * @return iterable<string, array{0: int, 1: array<string, int>, 2: int}>
     */
    public static function exactMismatches(): iterable
    {
        yield 'one part above the total' => [10, ['a' => 4, 'b' => 11], 15];
        yield 'short' => [10, ['a' => 4, 'b' => 5], 9];
        yield 'saturated' => [10, ['a' => PHP_INT_MAX, 'b' => 5], PHP_INT_MAX];
    }

    #[Test]
    public function itRefusesDuplicatesAndTooManyParticipants(): void
    {
        try {
            Splitter::split(10, SplitMode::Equal, [new SplitPart(new MemberRef('a')), new SplitPart(new MemberRef('a'))]);
            self::fail('Duplicate accepted.');
        } catch (InvalidSplitException $e) {
            self::assertSame(InvalidSplitException::DUPLICATE_PARTICIPANT, $e->rule);
        }
        try {
            Splitter::split(10, SplitMode::Equal, self::parts(['a' => null, 'b' => null, 'c' => null]), 2);
            self::fail('Too many accepted.');
        } catch (InvalidSplitException $e) {
            self::assertSame(InvalidSplitException::TOO_MANY_PARTICIPANTS, $e->rule);
            self::assertSame(2, $e->parameters()['max']);
        }
    }

    #[Test]
    public function itRefusesAmountsOutsideTheHardRange(): void
    {
        foreach ([0, -5, Splitter::HARD_MAX_AMOUNT + 1] as $total) {
            try {
                Splitter::split($total, SplitMode::Equal, self::parts(['a' => null]));
                self::fail('Amount accepted.');
            } catch (AmountOutOfRangeException $e) {
                self::assertSame('SPLIT_004', $e->errorCode());
            }
        }
    }

    /**
     * P-04 on 10 000 random ledgers (each split as shares and equally): Σ shares = total; every weighted share is the
     * floor or the ceiling of its exact proportion; equal parts differ by at most 1; the input order never matters.
     */
    #[Test]
    public function itKeepsThePropertiesOnRandomInputs(): void
    {
        mt_srand(20261213);
        for ($round = 0; $round < 10_000; ++$round) {
            $count   = mt_rand(1, 12);
            $total   = mt_rand(1, $round % 2 === 0 ? 1000 : 999_999_999);
            $weights = [];
            for ($i = 0; $i < $count; ++$i) {
                $weights['m' . mt_rand(0, 999) . '-' . $i] = mt_rand(0, 50);
            }
            if (array_sum($weights) === 0) {
                $weights[array_key_first($weights)] = 1;
            }
            $shares = Splitter::split($total, SplitMode::Shares, self::parts($weights));
            $sum    = array_sum($weights);
            self::assertSame($total, array_sum(self::amounts($shares)));
            foreach ($shares as $share) {
                $floor = intdiv($total * $share->weight, $sum);
                self::assertContains($share->amountMinor, [$floor, $floor + 1]);
            }
            $shuffled = $weights;
            uksort($shuffled, static fn (): int => mt_rand(-1, 1));
            self::assertSame(self::amounts($shares), self::amounts(Splitter::split($total, SplitMode::Shares, self::parts($shuffled))));
            $equal = Splitter::split($total, SplitMode::Equal, self::parts(array_fill_keys(array_keys($weights), null)));
            self::assertSame($total, array_sum(self::amounts($equal)));
            $amounts = self::amounts($equal);
            assert($amounts !== []);
            self::assertLessThanOrEqual(1, max($amounts) - min($amounts));
        }
    }

    /**
     * @param array<string, int|null> $values
     *
     * @return list<SplitPart>
     */
    private static function parts(array $values): array
    {
        $parts = [];
        foreach ($values as $member => $value) {
            $parts[] = new SplitPart(new MemberRef((string) $member), $value);
        }

        return $parts;
    }

    /**
     * @param list<SplitShare> $shares
     *
     * @return array<string, int>
     */
    private static function amounts(array $shares): array
    {
        $out = [];
        foreach ($shares as $share) {
            $out[$share->member->value] = $share->amountMinor;
        }

        return $out;
    }
}
use const PHP_INT_MAX;
