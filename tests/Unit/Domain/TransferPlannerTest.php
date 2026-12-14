<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Domain;

use Nowo\SplitKitBundle\Domain\Balance\MemberNet;
use Nowo\SplitKitBundle\Domain\Balance\Transfer;
use Nowo\SplitKitBundle\Domain\Balance\TransferPlan;
use Nowo\SplitKitBundle\Domain\Balance\TransferPlanner;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function count;
use function dirname;
use function sprintf;

use const JSON_THROW_ON_ERROR;

final class TransferPlannerTest extends TestCase
{
    #[Test]
    public function goldenVectors(): void
    {
        self::assertSame([], self::rows(TransferPlanner::plan([])));
        self::assertSame([], self::rows(TransferPlanner::plan(self::nets(['a' => 0, 'b' => 0]))));
        self::assertSame([['b', 'a', 100]], self::rows(TransferPlanner::plan(self::nets(['a' => 100, 'b' => -100]))));
        self::assertSame(
            [['b', 'a', 333], ['c', 'a', 333]],
            self::rows(TransferPlanner::plan(self::nets(['a' => 666, 'b' => -333, 'c' => -333]))),
        );
        // Two independent pairs: 2 transfers, never 3.
        self::assertSame(
            [['a', 'c', 50], ['b', 'd', 70]],
            self::rows(TransferPlanner::plan(self::nets(['a' => -50, 'b' => -70, 'c' => 50, 'd' => 70]))),
        );
        $plan = TransferPlanner::plan(self::nets(['a' => -50, 'b' => 50]));
        self::assertSame(TransferPlanner::EXACT, $plan->algorithm);
        self::assertTrue($plan->minimal);
    }

    /**
     * The published golden vectors (tests/Fixtures/transfer-golden-vectors.json, also cited in docs/ALGORITHMS.md):
     * another implementation (a JS client) must give the same bytes. Planned with `exactMaxMembers` 16.
     */
    #[Test]
    public function thePublishedGoldenVectorsAreStable(): void
    {
        $json = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/transfer-golden-vectors.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);
        self::assertGreaterThanOrEqual(40, count($cases));
        foreach ($cases as $case) {
            self::assertIsArray($case);
            self::assertIsArray($case['nets']);
            $nets = [];
            foreach ($case['nets'] as $row) {
                self::assertIsArray($row);
                self::assertIsString($row[0]);
                self::assertIsInt($row[1]);
                $nets[] = new MemberNet(new MemberRef($row[0]), $row[1]);
            }
            $plan = TransferPlanner::plan($nets, 16);
            self::assertSame($case['algorithm'], $plan->algorithm);
            self::assertSame($case['minimal'], $plan->minimal);
            self::assertSame($case['transfers'], self::rows($plan));
            self::assertSettles($nets, $plan);
        }
    }

    #[Test]
    public function theGreedyPlanAboveTheThresholdStillSettlesEverything(): void
    {
        $nets = self::nets(['a' => -50, 'b' => -70, 'c' => 50, 'd' => 30, 'e' => 40]);
        $plan = TransferPlanner::plan($nets, 3);

        self::assertSame(TransferPlanner::GREEDY, $plan->algorithm);
        self::assertFalse($plan->minimal);
        self::assertSettles($nets, $plan);
        self::assertSame([['a', 'c', 50], ['b', 'd', 30], ['b', 'e', 40]], self::rows($plan));
        self::assertSame(TransferPlanner::GREEDY, TransferPlanner::plan($nets, -3)->algorithm);
        self::assertSame(TransferPlanner::EXACT, TransferPlanner::plan($nets, 99)->algorithm);
    }

    #[Test]
    public function theExactPlanMatchesABruteForceMinimumUpToEightMembers(): void
    {
        mt_srand(424242);
        for ($round = 0; $round < 300; ++$round) {
            $count  = mt_rand(2, 8);
            $values = [];
            for ($i = 0; $i < $count - 1; ++$i) {
                $values[] = mt_rand(-6, 6) * (mt_rand(0, 3) === 0 ? 1 : 10);
            }
            $values[] = -array_sum($values);
            $balances = [];
            foreach ($values as $i => $value) {
                $balances['m' . mt_rand(10, 99) . $i] = $value;
            }
            $nets    = self::nets($balances);
            $plan    = TransferPlanner::plan($nets);
            $nonZero = array_values(array_filter($values, static fn (int $v): bool => $v !== 0));
            self::assertSettles($nets, $plan);
            self::assertCount(count($nonZero) - self::maxZeroSumGroups($nonZero), $plan->transfers);
            self::assertEquals($plan, TransferPlanner::plan(array_reverse($nets)), 'Deterministic regardless of input order.');
            self::assertSettles($nets, TransferPlanner::plan($nets, 0));
        }
    }

    #[Test]
    public function sixteenMembersStayFast(): void
    {
        $balances = [];
        for ($i = 0; $i < 15; ++$i) {
            $balances[sprintf('m%02d', $i)] = ($i % 2 === 0 ? 1 : -1) * (100 + $i);
        }
        $balances['m15'] = -array_sum($balances);
        $nets            = self::nets($balances);
        $started         = hrtime(true);
        $plan            = TransferPlanner::plan($nets, 16);

        self::assertSame(TransferPlanner::EXACT, $plan->algorithm);
        self::assertSettles($nets, $plan);
        self::assertLessThan(5_000_000_000, hrtime(true) - $started);
    }

    /**
     * @param list<MemberNet> $nets
     */
    private static function assertSettles(array $nets, TransferPlan $plan): void
    {
        $left = [];
        foreach ($nets as $net) {
            $left[$net->member->value] = $net->netMinor;
        }
        foreach ($plan->transfers as $transfer) {
            self::assertGreaterThan(0, $transfer->amountMinor);
            $left[$transfer->from->value] += $transfer->amountMinor;
            $left[$transfer->to->value] -= $transfer->amountMinor;
        }
        self::assertSame([], array_filter($left, static fn (int $v): bool => $v !== 0));
    }

    /**
     * The largest number of disjoint zero-sum groups covering every value (brute force).
     *
     * @param list<int> $values
     */
    private static function maxZeroSumGroups(array $values): int
    {
        if ($values === []) {
            return 0;
        }
        $n    = count($values);
        $best = 1;
        // Choose a zero-sum proper subset containing the first value, recurse on the rest.
        for ($mask = 1; $mask < (1 << $n) - 1; ++$mask) {
            if (($mask & 1) === 0) {
                continue;
            }
            $sum  = 0;
            $rest = [];
            for ($i = 0; $i < $n; ++$i) {
                if (($mask >> $i & 1) === 1) {
                    $sum += $values[$i];
                } else {
                    $rest[] = $values[$i];
                }
            }
            if ($sum === 0) {
                $best = max($best, 1 + self::maxZeroSumGroups($rest));
            }
        }

        return $best;
    }

    /**
     * @param array<string, int> $balances
     *
     * @return list<MemberNet>
     */
    private static function nets(array $balances): array
    {
        $out = [];
        foreach ($balances as $member => $net) {
            $out[] = new MemberNet(new MemberRef((string) $member), $net);
        }

        return $out;
    }

    /**
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private static function rows(TransferPlan $plan): array
    {
        return array_map(static fn (Transfer $t): array => [$t->from->value, $t->to->value, $t->amountMinor], $plan->transfers);
    }
}
