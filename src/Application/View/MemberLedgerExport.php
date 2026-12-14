<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * What one ledger holds about a member (GDPR Art. 15 / 20): its balance, the expense revisions it paid or shares in,
 * and its settlements.
 */
final readonly class MemberLedgerExport
{
    /**
     * @param list<RevisionView> $revisions
     * @param list<SettlementView> $settlements
     */
    public function __construct(public LedgerView $ledger, public MemberBalance $member, public array $revisions, public array $settlements)
    {
    }
}
