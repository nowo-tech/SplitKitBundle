<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * The answer of a write: the id written (expense, settlement), its revision (expense revision, or ledger revision for
 * a settlement), and whether it is the stored answer of an earlier identical request (idempotent replay).
 */
final readonly class OperationResult
{
    /**
     * Builds the result.
     */
    public function __construct(public string $id, public int $revision, public bool $replayed = false)
    {
    }
}
