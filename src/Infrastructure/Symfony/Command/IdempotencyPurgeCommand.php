<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Command;

use Nowo\SplitKitBundle\Application\LedgerMaintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function sprintf;

/**
 * `nowo:split-kit:idempotency:purge`: deletes idempotency records older than `idempotency.ttl` (nothing when the TTL
 * is null, the default: records live as long as their ledger). Exit 0, 5.
 */
#[AsCommand(name: 'nowo:split-kit:idempotency:purge', description: 'Delete idempotency records older than the configured TTL')]
final class IdempotencyPurgeCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly LedgerMaintenance $maintenance, private readonly CommandSupport $support)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $deleted = $this->maintenance->purgeIdempotency();
        } catch (Throwable $e) {
            return $this->support->fail(CommandSupport::errorStyle($input, $output), $e);
        }
        $output->writeln(sprintf('%d idempotency record(s) deleted.', $deleted));

        return Command::SUCCESS;
    }
}
