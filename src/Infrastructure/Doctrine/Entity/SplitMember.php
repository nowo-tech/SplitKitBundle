<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_member`: one row per member of a ledger with its materialised balance.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_member')]
#[ORM\UniqueConstraint(name: 'split_member_ref', columns: ['ledger_id', 'member_ref'])]
#[ORM\Index(name: 'split_member_by_ref', columns: ['member_ref'])]
class SplitMember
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
        #[ORM\Column(name: 'member_ref', type: 'string', length: 128)]
        public readonly string $memberRef,
        #[ORM\Column(name: 'label', type: 'string', length: 120, nullable: true)]
        public readonly ?string $label,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'net_minor', type: 'bigint')]
        public readonly int|string $netMinor,
        #[ORM\Column(name: 'joined_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $joinedAt,
        #[ORM\Column(name: 'left_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $leftAt,
        #[ORM\Column(name: 'erased_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $erasedAt,
    ) {
    }
}
