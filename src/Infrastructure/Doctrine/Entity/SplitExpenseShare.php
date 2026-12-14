<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_expense_share`: one participant's part of a revision.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_expense_share')]
class SplitExpenseShare
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'expense_id', type: 'string', length: 36, options: ['fixed' => true])]
        public readonly string $expenseId,
        #[ORM\Id]
        #[ORM\Column(name: 'revision', type: 'integer')]
        public readonly int $revision,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: SplitMember::class)]
        #[ORM\JoinColumn(name: 'member_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitMember $member,
        #[ORM\Column(name: 'weight', type: 'integer')]
        public readonly int $weight,
        #[ORM\Column(name: 'amount_minor', type: 'bigint')]
        public readonly int|string $amountMinor,
    ) {
    }
}
