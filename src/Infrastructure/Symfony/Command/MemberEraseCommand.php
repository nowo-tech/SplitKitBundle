<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Command;

use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function is_string;
use function sprintf;

/**
 * `nowo:split-kit:member:erase <memberRef> --yes --actor=`: GDPR erasure in every ledger (contract section 13).
 * Exit 0, 2, 6 partial (run it again to resume), 5.
 */
#[AsCommand(name: 'nowo:split-kit:member:erase', description: 'Erase a member in every ledger (pseudonymise; amounts kept)')]
final class MemberEraseCommand extends Command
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
            ->addArgument('memberRef', InputArgument::REQUIRED, 'The host ref of the member')
            ->addOption('actor-ref', null, InputOption::VALUE_REQUIRED, 'The member\'s actor identifier when it differs from the member ref')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Confirm')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Who erases (required)');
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
            $alias  = $input->getOption('actor-ref');
            $report = $this->operations->eraseMember(
                new MemberRef(CommandSupport::argument($input, 'memberRef')),
                is_string($alias) && $alias !== '' ? new ActorRef($alias) : null,
                $this->support->context($input, true),
            );
        } catch (Throwable $e) {
            return $this->support->fail($io, $e);
        }
        $output->writeln(sprintf('Member erased in %d ledger(s).', $report->done));
        if (!$report->complete) {
            $io->warning(sprintf('[%s] Stopped before the end; run the command again to resume.', $report->failureCode ?? 'CONFLICT_002'));

            return CommandSupport::EXIT_PARTIAL;
        }

        return Command::SUCCESS;
    }
}
