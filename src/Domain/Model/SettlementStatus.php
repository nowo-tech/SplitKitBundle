<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Status of a settlement.
 */
enum SettlementStatus: string
{
    /** Counts in the balances. */
    case Recorded = 'recorded';
    /** Voided: kept for the history, no longer in the balances. */
    case Voided = 'voided';
}
