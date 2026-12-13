<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Status of an expense.
 */
enum ExpenseStatus: string
{
    /** Counts in the balances (its current revision). */
    case Active = 'active';
    /** Voided: kept for the history, no longer in the balances. */
    case Voided = 'voided';
}
