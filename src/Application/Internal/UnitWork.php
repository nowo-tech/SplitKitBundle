<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Internal;

use Nowo\SplitKitBundle\Application\View\OperationResult;
use Nowo\SplitKitBundle\Domain\Event\SplitLedgerEvent;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * What a write-unit attempt produced: the answer, the events and audit data to emit after the commit, the ledger
 * revision reached and the members whose balance moved. A replay carries the stored answer only.
 *
 * @internal
 */
final readonly class UnitWork
{
    /**
     * @param list<SplitLedgerEvent> $events
     * @param string $operation audit operation name
     * @param list<MemberRef> $moved
     */
    public function __construct(
        public OperationResult $result,
        public array $events,
        public string $operation,
        public ?string $subjectId = null,
        public ?int $amountMinor = null,
        public int $ledgerRevision = 0,
        public array $moved = [],
        public bool $written = true,
    ) {
    }

    /**
     * The stored answer of an earlier identical request.
     */
    public static function replay(OperationResult $result, string $operation): self
    {
        return new self(new OperationResult($result->id, $result->revision, true), [], $operation, written: false);
    }

    /**
     * A copy with the committed ledger revision and the moved members.
     *
     * @param list<MemberRef> $moved
     */
    public function committed(int $ledgerRevision, array $moved, bool $written): self
    {
        return new self($this->result, $this->events, $this->operation, $this->subjectId, $this->amountMinor, $ledgerRevision, $moved, $written);
    }
}
