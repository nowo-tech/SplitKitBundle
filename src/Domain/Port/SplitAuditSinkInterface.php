<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Audit\SplitAuditRecord;

/**
 * Receives one record per audited write, after the commit (default: PSR-3 `split_kit` channel; AuditKit bridge).
 */
interface SplitAuditSinkInterface
{
    /**
     * Records the write.
     */
    public function record(SplitAuditRecord $record): void;
}
