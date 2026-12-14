<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Input;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * A payment made outside the app: `from` paid `to` the amount.
 */
final readonly class SettlementInput
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public MemberRef $from, public MemberRef $to, public int $amountMinor, public ?string $note = null)
    {
        ExactText::freeText($note, Settlement::TEXT_MAX, 'note');
    }

    /**
     * The canonical form hashed for idempotency.
     *
     * @return array<string, mixed>
     */
    public function canonical(): array
    {
        return ['from' => $this->from->value, 'to' => $this->to->value, 'amount' => $this->amountMinor, 'note' => $this->note];
    }
}
