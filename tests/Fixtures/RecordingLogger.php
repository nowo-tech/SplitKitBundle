<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use LogicException;
use Psr\Log\AbstractLogger;
use Stringable;

use function count;

/**
 * Keeps the log lines (level, message, context).
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $lines = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * The last line.
     *
     * @return array{level: mixed, message: string, context: array<mixed>}
     */
    public function last(): array
    {
        return $this->lines[count($this->lines) - 1] ?? throw new LogicException('No log line.');
    }
}
