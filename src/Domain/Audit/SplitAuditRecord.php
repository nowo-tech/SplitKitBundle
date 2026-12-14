<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Audit;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;

/**
 * One audited write (contract section 12.3): operation, ledger, ids, revision, amount, actor, channel, outcome. Never
 * labels, notes or reasons.
 */
final readonly class SplitAuditRecord
{
    /**
     * @param string $operation e.g. `create_expense`, `record_settlement`, `erase_member`, `purge_ledger`, `repair`
     * @param string|null $subjectId the expense, settlement or member id
     */
    public function __construct(
        public string $operation,
        public LedgerRef $ledger,
        public ?string $subjectId,
        public int $ledgerRevision,
        public ?int $amountMinor,
        public ActorRef $actor,
        public Channel $channel,
        public string $outcome = 'ok',
        public bool $replayed = false,
    ) {
    }

    /**
     * The flat context (scalars only).
     *
     * @return array{operation: string, ledger: string, subject: string|null, revision: int, amount: int|null, actor: string, channel: string, outcome: string, replayed: bool}
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'ledger'    => $this->ledger->value,
            'subject'   => $this->subjectId,
            'revision'  => $this->ledgerRevision,
            'amount'    => $this->amountMinor,
            'actor'     => $this->actor->value,
            'channel'   => $this->channel->value,
            'outcome'   => $this->outcome,
            'replayed'  => $this->replayed,
        ];
    }
}
