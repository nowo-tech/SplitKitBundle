# Algorithms

Everything here is pure, deterministic and integer-only (`Domain\Split\Splitter`, `Domain\Balance\BalanceSheet`,
`Domain\Balance\TransferPlanner`). The same input gives the same bytes, whatever the input order, so another
implementation (a JavaScript client, a report) can reproduce the results exactly.

## Table of contents

- [Money](#money)
- [Splitting an expense](#splitting-an-expense)
  - [Equal](#equal)
  - [Exact](#exact)
  - [Percentage (basis points)](#percentage-basis-points)
  - [Shares](#shares)
  - [Largest-remainder rule](#largest-remainder-rule)
  - [Worked examples](#worked-examples)
- [Balances](#balances)
- [Suggested transfers](#suggested-transfers)
  - [sk-min-1 (exact minimum)](#sk-min-1-exact-minimum)
  - [sk-greedy-1](#sk-greedy-1)
  - [Golden vectors](#golden-vectors)
- [Pending amount of a pair](#pending-amount-of-a-pair)

## Money

- One currency per ledger; `minorUnits` (the exponent, 0..3) is fixed while the ledger has facts.
- Every amount is a PHP `int` of minor units, stored as `BIGINT`; values read back from the database go through a
  strict digit check (no silent overflow). Bounds: `limits.max_amount_minor` (default 99 999 999 999), hard ceiling
  999 999 999 999 (< 2^40).
- `MinorAmountParser` accepts `\d{1,15}` with an optional decimal part of at most `minorUnits` digits, the separator of
  the host's locale (`DecimalStyle::Comma` / `Dot`), no thousands separator, sign or exponent. It never rounds input:
  `100,015` with 2 decimals is refused.

## Splitting an expense

Input: total `T ≥ 1`, a mode and the participants. Common steps:

1. Refuse an empty list (`no_participants`), a duplicate member (`duplicate_participant`, exact ref comparison), more
   than `limits.max_participants`, and members that are not active (`SPLIT_002`).
2. Sort the participants by member ref **byte order** (`strcmp`): the input order never matters.
3. Compute the parts. The result lists every participant with its weight and amount; Σ amounts = `T`, always.

### Equal

`base = intdiv(T, n)`, `r = T mod n`: the first `r` participants (ref order) get `base + 1`, the rest `base`. No
`value` is allowed.

### Exact

Each `value` is an int ≥ 0, at least one > 0, and Σ values = `T` exactly (`exact_sum_mismatch` with `sumMinor` and
`totalMinor` otherwise). No rounding.

### Percentage (basis points)

Each `value` is in basis points (1 bp = 0.01 %), 0..10 000, and Σ = 10 000 exactly (`percent_sum_not_10000`). Then the
largest-remainder rule with `D = 10 000`.

### Shares

Each `value` is a share count 0..10 000; `D = Σ values > 0` (`zero_total_weight`). Then the largest-remainder rule.

### Largest-remainder rule

For each participant `i`: `q_i = intdiv(T × w_i, D)`, `rem_i = (T × w_i) mod D`; `L = T − Σ q_i`. Sort by
(`rem_i` descending, ref ascending) and give `+1` to the first `L`. Every part is within one unit of its exact value,
a zero weight gets 0, and equal is the same as shares of 1. With `T < 2^40` and `w ≤ 10 000 < 2^14`, `T × w < 2^54`:
no overflow in PHP `int`.

### Worked examples

| Case | Input | Parts (ref order) |
| --- | --- | --- |
| **P-04** | `T = 10001` (100,01 EUR), equal, a < b < c | 3334, 3334, 3333 |
| Equal, 7 | `T = 1000`, 7 members | six × 143, last 142 |
| Exact invalid | `T = 5000`, values 2000 + 2000 | `SPLIT_003 exact_sum_mismatch` |
| Percentage | `T = 1000`, a 3333 bp, b 3333 bp, c 3334 bp | 333, 333, 334 |
| Percentage tie | `T = 1`, a 5000 bp, b 5000 bp | 1, 0 (tie: lower ref) |
| Shares | `T = 100`, a 2, b 1 | 67, 33 |
| Payer not participating | d pays `T = 9000` for a, b, c equal | 3000 each; d's share 0 |

`tests/Unit/Domain/SplitterTest.php` holds these tables and property checks on 10 000 random ledgers (Σ = T, every
part the floor or the ceiling of its exact value, invariance under input permutation, equal parts within one unit).

## Balances

For each member, over **active** expenses (current revision) and **recorded** settlements:

```
net(m) = Σ totals paid by m − Σ shares of m + Σ settlements sent by m − Σ settlements received by m
```

Positive: the group owes `m`; negative: `m` owes. Σ net = 0 always. `net_minor` is kept per member and updated by
deltas in the same write unit as the fact (create: apply; correct: reverse the old revision, apply the new; void:
reverse; settlement: `from += a`, `to −= a`); Σ = 0 is checked over the locked member rows before the commit
(`SPLIT_013`). `nowo:split-kit:verify` recomputes the nets from the facts and repairs drift (audited).

P-04, a paid: a +6667, b −3334, c −3333.

## Suggested transfers

Input: the members with a non-zero net, sorted by ref byte order; `k` = their number. Output: `TransferPlan` with
`algorithm`, `minimal` and the transfers sorted by (`from` ref, `to` ref).

### sk-min-1 (exact minimum)

Used when `k ≤ transfers.exact_max_members` (default 12, max 16). The minimum number of transfers is `k − g`, where `g`
is the largest number of disjoint zero-sum groups covering all members.

1. Index the members `0 … k−1` in ref order; `sum[mask]` = Σ net of the members in `mask`.
2. `dp[0] = 0`; for each `mask` ascending: `dp[mask] = max over i ∈ mask of dp[mask \ {i}]`, plus 1 when
   `sum[mask] = 0`; `pick[mask]` = the lowest `i` reaching the max.
3. Remove `pick[mask]` from the full mask repeatedly; the reversed sequence orders the members so that its zero-sum
   prefixes cut it into `g` groups.
4. Settle each group with the greedy step below (a group of `s` members needs at most `s − 1` transfers).

Cost `2^k × k` (k = 12: 49 152 steps; k = 16: about 1 M, well under 100 ms). `minimal = true`.

### sk-greedy-1

Used above the threshold:

1. Exact pairs first: debtors by (|net| descending, ref ascending), each paired with the unused creditor of the same
   amount and the lowest ref.
2. Then repeatedly the largest debtor (ties: lowest ref) pays the largest creditor (ties: lowest ref)
   `min(debt, credit)`.

At most `k − 1` transfers; `minimal = false`.

Example: a +3000, b −1000, c −2000, d +500, e −500 ⇒ groups {a, b, c} and {d, e} ⇒ b → a 1000, c → a 2000,
e → d 500 (3 transfers = 5 − 2).

### Golden vectors

[`tests/Fixtures/transfer-golden-vectors.json`](../tests/Fixtures/transfer-golden-vectors.json) holds 48 cases
(hand-made ties and edge cases, random ledgers of 4 to 16 members solved exactly, 20 and 40 members solved greedily),
each with the nets, the algorithm, the `minimal` flag and the exact transfers, planned with `exactMaxMembers = 16`.
`TransferPlannerTest` checks them on every run, plus optimality against a brute force for every ledger of up to 8
members. A selection:

| Nets | Algorithm | Transfers (from → to amount) |
| --- | --- | --- |
| a +6667, b −3334, c −3333 | `sk-min-1` | b → a 3334, c → a 3333 |
| a +666, b −333, c −333 | `sk-min-1` | b → a 333, c → a 333 |
| a −50, b −70, c +50, d +70 | `sk-min-1` | a → c 50, b → d 70 |
| b +10, B −10, a +5, A −5 | `sk-min-1` | A → a 5, B → b 10 (byte order: uppercase first) |
| a −600, b +100, c +200, d +300 | `sk-min-1` | a → b 100, a → c 200, a → d 300 |
| a −5, b −5, c −5, d +5, e +5, f +5 | `sk-min-1` | a → d 5, b → e 5, c → f 5 |
| a +999 999 999 999, b −999 999 999 998, c −1 | `sk-min-1` | b → a 999 999 999 998, c → a 1 |

## Pending amount of a pair

```
pending(from, to) = min(max(0, −net(from)), max(0, net(to)))
```

A settlement may record `1 … pending` (Q-SPL-3), otherwise `SPLIT_007` with `pendingMinor`. It never turns a debtor
into a creditor or the reverse, so no sequence of accepted settlements can over-settle the ledger, whatever the order
or concurrency ([CONCURRENCY.md](CONCURRENCY.md)). It does not depend on the suggested transfers: a member may pay
any creditor.
