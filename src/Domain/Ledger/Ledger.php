<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\Revision;

/**
 * A ledger: one currency, one status, a revision bumped by every write (contract section 5.2).
 */
final readonly class Ledger
{
    /**
     * Builds the snapshot.
     */
    public function __construct(
        public LedgerId $id,
        public LedgerRef $ref,
        public CurrencyCode $currency,
        public MinorUnits $minorUnits,
        public LedgerStatus $status,
        public Revision $revision,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * A copy with another status, revision, currency or update time.
     */
    public function with(?LedgerStatus $status = null, ?Revision $revision = null, ?CurrencyCode $currency = null, ?MinorUnits $minorUnits = null, ?DateTimeImmutable $updatedAt = null): self
    {
        return new self(
            $this->id,
            $this->ref,
            $currency ?? $this->currency,
            $minorUnits ?? $this->minorUnits,
            $status ?? $this->status,
            $revision ?? $this->revision,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
        );
    }
}
