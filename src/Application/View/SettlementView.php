<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\SettlementStatus;

/**
 * A settlement as seen by the host; `ledgerRevision` is the ledger revision it was recorded at.
 */
final readonly class SettlementView
{
    /**
     * Builds the view.
     */
    public function __construct(
        public string $id,
        public string $fromRef,
        public string $toRef,
        public int $amountMinor,
        public ?string $note,
        public SettlementStatus $status,
        public string $recordedBy,
        public DateTimeImmutable $recordedAt,
        public ?DateTimeImmutable $voidedAt = null,
        public ?string $voidedBy = null,
        public ?string $voidReason = null,
        public int $ledgerRevision = 0,
    ) {
    }
}
