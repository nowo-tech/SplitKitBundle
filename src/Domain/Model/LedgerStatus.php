<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Status of a ledger.
 */
enum LedgerStatus: string
{
    /** Expenses and settlements may be written. */
    case Open = 'open';
    /** Read only for expenses and settlements (a finished plan); members, erasure and repair still work. */
    case Locked = 'locked';
    /** Being purged: reads answer "not found", the purge resumes. */
    case Purging = 'purging';
}
