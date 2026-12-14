<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Command;

use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Exception\SplitKitException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function is_string;
use function sprintf;

/**
 * Shared console plumbing: the `--actor` option (required by writing commands), the error output (static translated
 * messages and codes, never refs, labels or SQL) and the exit codes of contract section 12.4.
 */
final readonly class CommandSupport
{
    /** Translation domain of the messages (same as the bundle's). */
    public const TRANSLATION_DOMAIN = 'NowoSplitKitBundle';

    /** Unexpected failure. */
    public const EXIT_FAILURE = 1;

    /** Invalid input. */
    public const EXIT_INPUT = 2;

    /** A lock conflict after the replays (`CONFLICT_001` / `CONFLICT_002`). */
    public const EXIT_CONFLICT = 5;

    /** A resumable run stopped before the end. */
    public const EXIT_PARTIAL = 6;

    /** `verify` found drift (not repaired). */
    public const EXIT_DRIFT = 8;

    /**
     * Builds the helper.
     */
    public function __construct(private ?TranslatorInterface $translator = null)
    {
    }

    /**
     * The console context: `--actor`, or `system` when the command does not write.
     *
     * @throws InvalidValueException when a writing command has no `--actor` or it is invalid
     */
    public function context(InputInterface $input, bool $writes): SplitContext
    {
        $actor = $input->getOption('actor');
        if (!is_string($actor) || $actor === '') {
            if ($writes) {
                throw new InvalidValueException('actor');
            }

            return SplitContext::console();
        }

        return SplitContext::console(new ActorRef($actor));
    }

    /**
     * A required string argument.
     */
    public static function argument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return is_string($value) ? $value : '';
    }

    /**
     * The error style (stderr when available).
     */
    public static function errorStyle(InputInterface $input, OutputInterface $output): SymfonyStyle
    {
        return new SymfonyStyle($input, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output);
    }

    /**
     * Prints the failure and returns its exit code.
     */
    public function fail(SymfonyStyle $io, Throwable $e): int
    {
        if ($e instanceof SplitKitException) {
            $io->error(sprintf('[%s] %s', $e->errorCode(), $this->trans($e->getMessage(), $e->parameters())));

            return $e->exitCode();
        }
        if ($e instanceof TransientStorageFailure) {
            $partial = $e instanceof ConcurrencyConflict && $e->committed;
            $io->error(sprintf('[%s] %s', $partial ? 'CONFLICT_002' : 'CONFLICT_001', $this->trans($partial ? 'split_kit.error.conflict_partial' : 'split_kit.error.conflict_retry')));

            return self::EXIT_CONFLICT;
        }
        $io->error('Unexpected failure: ' . $e::class);

        return self::EXIT_FAILURE;
    }

    /**
     * A translated message (domain `NowoSplitKitBundle`), the key itself without a translator.
     *
     * @param array<string, int|string> $parameters
     */
    public function trans(string $key, array $parameters = []): string
    {
        if (!$this->translator instanceof TranslatorInterface) {
            return $key;
        }
        $placeholders = [];
        foreach ($parameters as $name => $value) {
            $placeholders['%' . $name . '%'] = $value;
        }

        return $this->translator->trans($key, $placeholders, self::TRANSLATION_DOMAIN);
    }
}
