<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ExpenseStatus;

/**
 * An expense: head data and its current revision (`history()` lists them all).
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
    ) {
    }
}
