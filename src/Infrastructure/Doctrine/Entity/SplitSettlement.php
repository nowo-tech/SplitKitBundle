<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_settlement`: a payment made outside the app.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_settlement')]
#[ORM\Index(name: 'split_settlement_list', columns: ['ledger_id', 'recorded_at', 'id'])]
class SplitSettlement
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36, options: ['fixed' => true])]
        public readonly string $id,
        #[ORM\ManyToOne(targetEntity: SplitLedger::class)]
        #[ORM\JoinColumn(name: 'ledger_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitLedger $ledger,
        #[ORM\ManyToOne(targetEntity: SplitMember::class)]
        #[ORM\JoinColumn(name: 'from_member_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitMember $from,
        #[ORM\ManyToOne(targetEntity: SplitMember::class)]
        #[ORM\JoinColumn(name: 'to_member_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitMember $to,
        #[ORM\Column(name: 'amount_minor', type: 'bigint')]
        public readonly int|string $amountMinor,
        #[ORM\Column(name: 'note', type: 'string', length: 200, nullable: true)]
        public readonly ?string $note,
        #[ORM\Column(name: 'recorded_by', type: 'string', length: 128)]
        public readonly string $recordedBy,
        #[ORM\Column(name: 'recorded_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $recordedAt,
        #[ORM\Column(name: 'ledger_revision', type: 'bigint')]
        public readonly int|string $ledgerRevision,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'voided_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $voidedAt,
        #[ORM\Column(name: 'voided_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $voidedBy,
        #[ORM\Column(name: 'void_reason', type: 'string', length: 200, nullable: true)]
        public readonly ?string $voidReason,
    ) {
    }
}
