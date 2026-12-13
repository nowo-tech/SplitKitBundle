<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Command;

use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Application\View\MemberBalance;
use Nowo\SplitKitBundle\Domain\Balance\Transfer;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function sprintf;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * `nowo:split-kit:ledger:show <ledgerRef>`: balances and suggested transfers, as a table or JSON. Exit 0, 2.
 */
#[AsCommand(name: 'nowo:split-kit:ledger:show', description: 'Show the balances and suggested transfers of a ledger')]
final class LedgerShowCommand extends Command
{
    /**
     * Builds the command.
     */
    public function __construct(private readonly SplitQueries $queries, private readonly CommandSupport $support)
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
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json', 'table')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Actor (default: system)');
    }

    /**
     * {@inheritDoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = CommandSupport::errorStyle($input, $output);
        try {
            $format = $input->getOption('format');
            if ($format !== 'table' && $format !== 'json') {
                throw new InvalidValueException('format');
            }
            $view = $this->queries->balances(new LedgerRef(CommandSupport::argument($input, 'ledgerRef')), $this->support->context($input, false));
        } catch (Throwable $e) {
            return $this->support->fail($io, $e);
        }
        $balances  = array_map(static fn (MemberBalance $b): array => ['memberRef' => $b->memberRef, 'status' => $b->status->value, 'netMinor' => $b->netMinor], $view->balances);
        $transfers = array_map(static fn (Transfer $t): array => ['fromRef' => $t->from->value, 'toRef' => $t->to->value, 'amountMinor' => $t->amountMinor], $view->suggested->transfers);
        if ($format === 'json') {
            $output->writeln(json_encode([
                'ledgerRef'      => $view->ledgerRef,
                'ledgerRevision' => $view->ledgerRevision,
                'currency'       => $view->currency,
                'minorUnits'     => $view->minorUnits,
                'balances'       => $balances,
                'suggested'      => ['algorithm' => $view->suggested->algorithm, 'minimal' => $view->suggested->minimal, 'transfers' => $transfers],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }
        $output->writeln(sprintf('Ledger revision %d, %s (exponent %d)', $view->ledgerRevision, $view->currency, $view->minorUnits));
        $this->table($output, ['Member', 'Status', 'Net (minor units)'], array_map(static fn (array $b): array => [$b['memberRef'], $b['status'], (string) $b['netMinor']], $balances));
        $output->writeln(sprintf('Suggested transfers (%s, minimal: %s)', $view->suggested->algorithm, $view->suggested->minimal ? 'yes' : 'no'));
        $this->table($output, ['From', 'To', 'Amount (minor units)'], array_map(static fn (array $t): array => [$t['fromRef'], $t['toRef'], (string) $t['amountMinor']], $transfers));

        return Command::SUCCESS;
    }

    /**
     * Renders a table.
     *
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    private function table(OutputInterface $output, array $headers, array $rows): void
    {
        (new Table($output))->setHeaders($headers)->setRows($rows)->render();
    }
}
