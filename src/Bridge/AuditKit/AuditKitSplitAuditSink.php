<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Bridge\AuditKit;

use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\SplitKitBundle\Domain\Audit\SplitAuditRecord;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;

/**
 * Records split writes in AuditKit's action log (`audit.auditkit`, contract section 12.3): action
 * `split_kit.<operation>`, the ledger ref as AuditKit scope, the record's flat context (ids and amounts, no texts).
 * Called after the commit, outside any bundle write unit; AuditKit's recorder persists and flushes its own row.
 */
final readonly class AuditKitSplitAuditSink implements SplitAuditSinkInterface
{
    /**
     * Builds the sink.
     */
    public function __construct(private ActionLogRecorderInterface $recorder)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(SplitAuditRecord $record): void
    {
        $this->recorder->recordAndFlush('split_kit.' . $record->operation, null, null, $record->toArray(), 'split:' . $record->ledger->value);
    }
}
