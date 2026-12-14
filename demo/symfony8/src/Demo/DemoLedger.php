<?php

declare(strict_types=1);

namespace App\Demo;

use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Input\ParticipantInput;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;

/**
 * The demo data: the ledger `weekend-trip` (EUR, 2 decimals) with alice, bob and carol, and one expense of 100,01 EUR
 * paid by alice and split equally. Every step is idempotent (ensureLedger / ensureMember, and the expense carries a
 * fixed idempotency key), so calling it on every cold start or from the console never duplicates anything.
 */
final class DemoLedger
{
    public const REF = 'weekend-trip';

    /** Member refs = user identifiers of the demo firewall. */
    public const MEMBERS = ['alice' => 'Alice', 'bob' => 'Bob', 'carol' => 'Carol'];

    private const SEED_KEY = 'demo-seed-expense-1';

    /**
     * Stateless (FrankenPHP worker mode keeps this service alive): every request checks the database, nothing is
     * memoised in the process.
     */
    public function __construct(private readonly SplitOperations $operations, private readonly SplitQueries $queries)
    {
    }

    public static function ref(): LedgerRef
    {
        return new LedgerRef(self::REF);
    }

    /**
     * Creates the demo ledger when it does not exist (checked on every request; one indexed read when it does).
     */
    public function ensure(): void
    {
        try {
            $this->queries->ledger(self::ref(), SplitContext::console());
        } catch (LedgerNotFoundException) {
            $this->create();
        }
    }

    /**
     * Wipes the ledger (with its members, expenses and settlements) and creates it again.
     */
    public function reset(bool $purge): void
    {
        if ($purge) {
            try {
                $this->operations->purgeLedger(self::ref(), SplitContext::console());
            } catch (LedgerNotFoundException) {
                // nothing to purge on a fresh database
            }
        }
        $this->create();
    }

    private function create(): void
    {
        $host = SplitContext::host(new ActorRef('alice'));
        $this->operations->ensureLedger(self::ref(), new CurrencyCode('EUR'), new MinorUnits(2), $host);
        foreach (self::MEMBERS as $ref => $label) {
            $this->operations->ensureMember(self::ref(), new MemberRef($ref), $label, $host);
        }
        // 100,01 EUR among three: the largest-remainder rounding gives 33,34 / 33,34 / 33,33 (members in ref order).
        $this->operations->createExpense(
            self::ref(),
            new ExpenseInput(
                payer: new MemberRef('alice'),
                totalMinor: 10_001,
                mode: SplitMode::Equal,
                participants: array_map(static fn (string $ref): ParticipantInput => new ParticipantInput(new MemberRef($ref)), array_keys(self::MEMBERS)),
                label: 'Cabin',
            ),
            new IdempotencyKey(self::SEED_KEY),
            $host,
        );
    }
}
