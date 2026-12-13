<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Input;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Model\ExactText;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;

/**
 * An expense to create or the new content of a correction (contract section 5.3). Texts are checked here; amounts and
 * the split are checked by the operation against the settings.
 */
final readonly class ExpenseInput
{
    /**
     * @param list<ParticipantInput> $participants
     * @param string|null $occurredOn `Y-m-d`
     * @param string|null $externalRef opaque host reference (receipt id), exact text ≤ 190 bytes
     *
     * @throws InvalidValueException
     */
    public function __construct(
        public MemberRef $payer,
        public int $totalMinor,
        public SplitMode $mode,
        public array $participants,
        public ?string $label = null,
        public ?string $occurredOn = null,
        public ?string $externalRef = null,
    ) {
        ExactText::freeText($label, ExpenseRevision::LABEL_MAX, 'label');
        if ($externalRef !== null) {
            ExactText::assert($externalRef, ExpenseRevision::EXTERNAL_REF_MAX, 'external_ref');
        }
        if ($occurredOn !== null && !ExpenseRevision::isDate($occurredOn)) {
            throw new InvalidValueException('occurred_on');
        }
    }

    /**
     * The canonical form hashed for idempotency (participants in member ref byte order).
     *
     * @return array<string, mixed>
     */
    public function canonical(): array
    {
        $participants = [];
        foreach ($this->participants as $participant) {
            $participants[] = [$participant->member->value, $participant->value];
        }
        usort($participants, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return [
            'payer'        => $this->payer->value,
            'total'        => $this->totalMinor,
            'mode'         => $this->mode->value,
            'participants' => $participants,
            'label'        => $this->label,
            'occurredOn'   => $this->occurredOn,
            'externalRef'  => $this->externalRef,
        ];
    }
}
