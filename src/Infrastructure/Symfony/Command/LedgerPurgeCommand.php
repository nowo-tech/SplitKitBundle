<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Command;

use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function sprintf;

/**
 * `nowo:split-kit:ledger:purge <ledgerRef> --yes --actor=`: deletes a ledger and all its facts in chunks (resumable).
 * Exit 0, 2, 6 partial, 5.
 */
#[AsCommand(name: 'nowo:split-kit:ledger:purge', description: 'Delete a ledger and all its facts (chunked, resumable)')]
final class LedgerPurgeCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly SplitOperations $operations, private readonly CommandSupport $support)
    {
        parent::__construct();
    }

    /**
     * {@inheritDoc}
     */
    protected function configure(): void
    {
        $this
            ->addArgument('ledgerRef', InputArgument::REQUIRED, 'The host ref of the ledger')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Confirm')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Who purges (required)');
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::errorStyle($input, $output);
        try {
            if (!$input->getOption('yes')) {
                throw new InvalidValueException('yes');
            }
            $report = $this->operations->purgeLedger(new LedgerRef(CommandSupport::argument($input, 'ledgerRef')), $this->support->context($input, true));
        } catch (Throwable $e) {
            return $this->support->fail($io, $e);
        }
        $output->writeln(sprintf('%d row(s) deleted.', $report->done));
        if (!$report->complete) {
            $io->warning(sprintf('[%s] Stopped before the end; run the command again to resume.', $report->failureCode ?? 'CONFLICT_002'));

            return CommandSupport::EXIT_PARTIAL;
        }

        return Command::SUCCESS;
    }
}
