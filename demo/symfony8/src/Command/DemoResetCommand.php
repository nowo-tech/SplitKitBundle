<?php

declare(strict_types=1);

namespace App\Command;

use App\Demo\DemoLedger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `app:demo:reset`: creates the demo ledger when it is missing (idempotent); with `--purge` it wipes the ledger first,
 * so the e2e and the screenshots start from the same state.
 */
#[AsCommand(name: 'app:demo:reset', description: 'Create the demo ledger weekend-trip (idempotent); --purge wipes it first')]
final class DemoResetCommand extends Command
{
    public function __construct(private readonly DemoLedger $demo)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('purge', null, InputOption::VALUE_NONE, 'Delete the ledger with its expenses and settlements, then create it again');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $purge = (bool) $input->getOption('purge');
        $this->demo->reset($purge);
        (new SymfonyStyle($input, $output))->success($purge ? 'Ledger weekend-trip purged and created again.' : 'Ledger weekend-trip is ready.');

        return Command::SUCCESS;
    }
}
