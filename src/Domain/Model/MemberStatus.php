<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Status of a ledger member.
 */
enum MemberStatus: string
{
    /** May pay, participate and settle. */
    case Active = 'active';
    /** Left the ledger: keeps its balance, may still settle, never a new payer or participant. */
    case Left = 'left';
    /** Erased (GDPR): pseudonymous ref, no label; keeps its balance and may still be settled with. */
    case Erased = 'erased';
}
