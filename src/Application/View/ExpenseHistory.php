<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * An expense with every revision, oldest first (contract section 12.2).
 */
final readonly class ExpenseHistory
{
    /**
     * @param list<RevisionView> $revisions
     */
    public function __construct(public ExpenseView $expense, public array $revisions)
    {
    }
}
