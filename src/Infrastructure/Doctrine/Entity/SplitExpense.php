<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_expense`: the head of an expense (current revision, status, void data).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_expense')]
#[ORM\Index(name: 'split_expense_list', columns: ['ledger_id', 'created_at', 'id'])]
class SplitExpense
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
        #[ORM\Column(name: 'current_revision', type: 'integer')]
        public readonly int $currentRevision,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'created_by', type: 'string', length: 128)]
        public readonly string $createdBy,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'ledger_revision', type: 'bigint')]
        public readonly int|string $ledgerRevision,
        #[ORM\Column(name: 'voided_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $voidedAt,
        #[ORM\Column(name: 'voided_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $voidedBy,
        #[ORM\Column(name: 'void_reason', type: 'string', length: 200, nullable: true)]
        public readonly ?string $voidReason,
    ) {
    }
}
