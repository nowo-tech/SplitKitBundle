<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Security;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;

/**
 * The subject of the `SPLIT_*` voter attributes: the ledger and what the decision is about.
 */
final readonly class SplitPermissionSubject
{
    /**
     * Builds the subject.
     */
    public function __construct(public LedgerRef $ledger, public SplitSubject $subject = new SplitSubject())
    {
    }
}
