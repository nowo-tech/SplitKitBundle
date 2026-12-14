<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use LogicException;
use Nowo\SplitKitBundle\Domain\Audit\SplitAuditRecord;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use RuntimeException;

use function count;

/**
 * Keeps the audit records; `$fail` makes it throw (audit failures must not undo a committed write).
 */
final class RecordingAuditSink implements SplitAuditSinkInterface
{
    /** @var list<SplitAuditRecord> */
    public array $records = [];

    public bool $fail = false;

    /** A second sink every record is also written to (e.g. the AuditKit bridge). */
    public ?SplitAuditSinkInterface $forward = null;

    public function record(SplitAuditRecord $record): void
    {
        if ($this->fail) {
            throw new RuntimeException('audit down');
        }
        $this->records[] = $record;
        $this->forward?->record($record);
    }

    /**
     * The last record.
     */
    public function last(): SplitAuditRecord
    {
        return $this->records[count($this->records) - 1] ?? throw new LogicException('No audit record.');
    }

    /**
     * The operations recorded, in order.
     *
     * @return list<string>
     */
    public function operations(): array
    {
        return array_map(static fn (SplitAuditRecord $r): string => $r->operation, $this->records);
    }
}
