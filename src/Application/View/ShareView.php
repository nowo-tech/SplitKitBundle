<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * One participant's part of an expense revision.
 */
final readonly class ShareView
{
    /**
     * Builds the view.
     */
    public function __construct(public string $memberRef, public int $weight, public int $amountMinor)
    {
    }
}
