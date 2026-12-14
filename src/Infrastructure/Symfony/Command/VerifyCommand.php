<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Command;

use Nowo\SplitKitBundle\Application\LedgerMaintenance;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function count;
use function sprintf;

/**
 * `nowo:split-kit:verify [ledgerRef]`: recomputes the balances from the facts under the ledger lock; `--repair
 * --actor=` writes them (audited). Exit 0 (no drift, or repaired), 8 (drift found), 1, 2, 5.
 */
#[AsCommand(name: 'nowo:split-kit:verify', description: 'Recompute ledger balances from the facts and report or repair drift')]
final class VerifyCommand extends Command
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
    protected function configure(): void
    {
        $this
            ->addArgument('ledgerRef', InputArgument::OPTIONAL, 'One ledger (default: every ledger)')
            ->addOption('repair', null, InputOption::VALUE_NONE, 'Write the recomputed balances')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor of the repair (required with --repair)');
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = CommandSupport::errorStyle($input, $output);
        $repair = (bool) $input->getOption('repair');
        try {
            $ref     = CommandSupport::argument($input, 'ledgerRef');
            $reports = $this->maintenance->verify($ref === '' ? null : new LedgerRef($ref), $repair, $this->support->context($input, $repair));
        } catch (Throwable $e) {
            return $this->support->fail($io, $e);
        }
        $drift = false;
        foreach ($reports as $report) {
            if (!$report->hasDrift()) {
                continue;
            }
            $drift = $drift || !$report->repaired;
            foreach ($report->drift as $member => $values) {
                $output->writeln(sprintf('%s %s: stored %d, expected %d%s', $report->ledgerRef, $member, $values['stored'], $values['expected'], $report->repaired ? ' (repaired)' : ''));
            }
        }
        $output->writeln(sprintf('%d ledger(s) verified.', count($reports)));

        return $drift ? CommandSupport::EXIT_DRIFT : Command::SUCCESS;
    }
}
