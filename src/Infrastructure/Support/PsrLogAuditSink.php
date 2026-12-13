<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Support;

use Nowo\SplitKitBundle\Domain\Audit\SplitAuditRecord;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * The default audit sink (contract section 12.3): one log record on the `split_kit` channel at `notice`, with the
 * record's flat context (ids and amounts, no labels, notes or reasons).
 */
final readonly class PsrLogAuditSink implements SplitAuditSinkInterface
{
    /**
     * @param string $level a PSR-3 level
     */
    public function __construct(private ?LoggerInterface $logger, private string $level = LogLevel::NOTICE)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(SplitAuditRecord $record): void
    {
        $this->logger?->log($this->level, 'Split {operation} on {ledger} by {actor}: {outcome}.', $record->toArray());
    }
}
