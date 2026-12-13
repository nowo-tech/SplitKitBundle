<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;

/**
 * A ledger as seen by the host.
 */
final readonly class LedgerView
{
    /**
     * Builds the view.
     */
    public function __construct(
        public string $id,
        public string $ref,
        public string $currency,
        public int $minorUnits,
        public LedgerStatus $status,
        public int $revision,
    ) {
    }

    /**
     * The view of a ledger.
     */
    public static function of(Ledger $ledger): self
    {
        return new self($ledger->id->value, $ledger->ref->value, $ledger->currency->value, $ledger->minorUnits->value, $ledger->status, $ledger->revision->value);
    }
}
