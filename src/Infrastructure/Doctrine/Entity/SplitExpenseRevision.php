<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_expense_revision`: one immutable revision of an expense.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_expense_revision')]
class SplitExpenseRevision
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'revision', type: 'integer')]
        public readonly int $revision,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: SplitExpense::class)]
        #[ORM\JoinColumn(name: 'expense_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitExpense $expense,
        #[ORM\ManyToOne(targetEntity: SplitMember::class)]
        #[ORM\JoinColumn(name: 'payer_member_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitMember $payer,
        #[ORM\Column(name: 'total_minor', type: 'bigint')]
        public readonly int|string $totalMinor,
        #[ORM\Column(name: 'mode', type: 'string', length: 16)]
        public readonly string $mode,
        #[ORM\Column(name: 'label', type: 'string', length: 200, nullable: true)]
        public readonly ?string $label,
        #[ORM\Column(name: 'occurred_on', type: 'date_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $occurredOn,
        #[ORM\Column(name: 'external_ref', type: 'string', length: 190, nullable: true)]
        public readonly ?string $externalRef,
        #[ORM\Column(name: 'author', type: 'string', length: 128)]
        public readonly string $author,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'reason', type: 'string', length: 200, nullable: true)]
        public readonly ?string $reason,
    ) {
    }
}
