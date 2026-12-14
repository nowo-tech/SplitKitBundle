<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ExpenseStatus;

/**
 * An expense: head data and its current revision (`history()` lists them all).
 *
 * - `ledgerRevision`: the ledger revision the expense was created at;
 * - `hasLaterSettlement`: a still-recorded settlement was recorded after it (Q-SPL-4: a correction or a void is
 *   `CorrectSettledExpense`, managers only by default);
 * - `reasonRequired`: a correction or a void needs a reason (`hasLaterSettlement` and
 *   `audit.require_reason_after_settlement`).
 *
 * The flags are read without lock: a settlement recorded meanwhile is caught again inside the write unit.
 */
final readonly class ExpenseView
{
    /**
     * Builds the view.
     */
    public function __construct(
        public string $id,
        public ExpenseStatus $status,
        public string $createdBy,
        public DateTimeImmutable $createdAt,
        public RevisionView $current,
        public ?DateTimeImmutable $voidedAt = null,
        public ?string $voidedBy = null,
        public ?string $voidReason = null,
        public int $ledgerRevision = 0,
        public bool $hasLaterSettlement = false,
        public bool $reasonRequired = false,
    ) {
    }
}
