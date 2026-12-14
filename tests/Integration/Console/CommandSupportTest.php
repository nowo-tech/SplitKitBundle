<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Console;

use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class CommandSupportTest extends TestCase
{
    #[Test]
    public function failuresMapToExitCodesWithoutATranslator(): void
    {
        $support = new CommandSupport();
        $output  = new BufferedOutput();
        $io      = CommandSupport::errorStyle(new ArrayInput([]), $output);

        self::assertSame(2, $support->fail($io, new LedgerNotFoundException()));
        self::assertSame(5, $support->fail($io, new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('x'))));
        self::assertSame(5, $support->fail($io, new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('x'), true)));
        self::assertSame(5, $support->fail($io, new TransientStorageFailure()));
        self::assertSame(1, $support->fail($io, new RuntimeException('secret detail')));
        $text = $output->fetch();
        self::assertStringContainsString('[SPLIT_001] split_kit.error.ledger_not_found', $text);
        self::assertStringContainsString('[CONFLICT_001]', $text);
        self::assertStringContainsString('[CONFLICT_002]', $text);
        self::assertStringContainsString('Unexpected failure: RuntimeException', $text);
        self::assertStringNotContainsString('secret detail', $text);
    }
}
