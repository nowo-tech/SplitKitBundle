<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Ledger;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\OperationName;

/**
 * The stored answer of an idempotent write (contract section 9.3): replayed when the same (ledger, actor, operation,
 * key) arrives with the same request hash.
 */
final readonly class IdempotencyRecord
{
    /**
     * @param string $requestHash SHA-256 (hex) of the canonical input
     * @param string $resultId id of the expense or settlement
     */
    public function __construct(
        public LedgerId $ledgerId,
        public ActorRef $actor,
        public OperationName $operation,
        public IdempotencyKey $key,
        public string $requestHash,
        public string $resultId,
        public int $resultRevision,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
