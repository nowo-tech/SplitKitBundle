<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Idempotent write operations (contract section 9.3).
 */
enum OperationName: string
{
    case CreateExpense    = 'create_expense';
    case CorrectExpense   = 'correct_expense';
    case VoidExpense      = 'void_expense';
    case RecordSettlement = 'record_settlement';
    case VoidSettlement   = 'void_settlement';
}
