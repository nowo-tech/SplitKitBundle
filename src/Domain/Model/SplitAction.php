<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Permission-bearing actions (contract section 11.1); the value is the voter attribute.
 */
enum SplitAction: string
{
    case View                  = 'SPLIT_VIEW';
    case CreateExpense         = 'SPLIT_EXPENSE_CREATE';
    case CorrectExpense        = 'SPLIT_EXPENSE_CORRECT';
    case CorrectSettledExpense = 'SPLIT_EXPENSE_CORRECT_SETTLED';
    case VoidExpense           = 'SPLIT_EXPENSE_VOID';
    case RecordSettlement      = 'SPLIT_SETTLEMENT_RECORD';
    case VoidSettlement        = 'SPLIT_SETTLEMENT_VOID';
    case ManageMembers         = 'SPLIT_MEMBERS_MANAGE';
    case ManageLedger          = 'SPLIT_LEDGER_MANAGE';

    /**
     * The action of a voter attribute, or null.
     */
    public static function fromAttribute(string $attribute): ?self
    {
        return self::tryFrom($attribute);
    }
}
