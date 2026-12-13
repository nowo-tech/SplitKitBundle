<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_ledger` (contract section 10): written through DBAL only; XML twin in
 * `Resources/config/doctrine`. Mapped so the host's schema tools and migrations see the table.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_ledger')]
#[ORM\UniqueConstraint(name: 'split_ledger_ref', columns: ['ledger_ref'])]
class SplitLedger
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36, options: ['fixed' => true])]
        public readonly string $id,
        #[ORM\Column(name: 'ledger_ref', type: 'string', length: 128)]
        public readonly string $ledgerRef,
        #[ORM\Column(name: 'currency', type: 'string', length: 3, options: ['fixed' => true])]
        public readonly string $currency,
        #[ORM\Column(name: 'minor_units', type: 'smallint')]
        public readonly int $minorUnits,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'revision', type: 'bigint')]
        public readonly int|string $revision,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $updatedAt,
    ) {
    }
}
