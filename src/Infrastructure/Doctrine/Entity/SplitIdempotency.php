<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>split_idempotency`: the stored answer of an idempotent write (Q-SPL-7: kept for the
 * life of the ledger unless a TTL is configured).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'split_idempotency')]
#[ORM\Index(name: 'split_idempotency_age', columns: ['created_at'])]
class SplitIdempotency
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'actor_ref', type: 'string', length: 128)]
        public readonly string $actorRef,
        #[ORM\Id]
        #[ORM\Column(name: 'operation', type: 'string', length: 32)]
        public readonly string $operation,
        #[ORM\Id]
        #[ORM\Column(name: 'idem_key', type: 'string', length: 255)]
        public readonly string $idemKey,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: SplitLedger::class)]
        #[ORM\JoinColumn(name: 'ledger_id', referencedColumnName: 'id', nullable: false)]
        public readonly SplitLedger $ledger,
        #[ORM\Column(name: 'request_hash', type: 'string', length: 64, options: ['fixed' => true])]
        public readonly string $requestHash,
        #[ORM\Column(name: 'result_id', type: 'string', length: 64)]
        public readonly string $resultId,
        #[ORM\Column(name: 'result_revision', type: 'bigint')]
        public readonly int|string $resultRevision,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
    ) {
    }
}
