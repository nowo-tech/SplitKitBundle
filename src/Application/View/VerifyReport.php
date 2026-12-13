<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * The result of `verify` for one ledger: the members whose stored balance differs from the facts (ref ⇒ stored,
 * expected), and whether the drift was repaired.
 */
final readonly class VerifyReport
{
    /**
     * @param array<string, array{stored: int, expected: int}> $drift
     */
    public function __construct(public string $ledgerRef, public array $drift, public bool $repaired)
    {
    }

    /**
     * Whether a drift was found.
     */
    public function hasDrift(): bool
    {
        return $this->drift !== [];
    }
}
