<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Access;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * What an access decision is about (contract section 11.2), built by the application layer from locked rows.
 *
 * - `actorMember`: the `Active` member whose ref equals the actor, when any;
 * - `factId`: the expense or settlement id, when the action is about one;
 * - `payer`, `participants`: the current revision of the expense (correct / void) or the new one (create);
 * - `createdBy`: the creator of the expense, or the recorder of the settlement;
 * - `from`, `to`: the parties of a settlement;
 * - `hasLaterSettlement`: a still-recorded settlement exists after the expense was created (Q-SPL-4);
 * - `withinVoidWindow`: the settlement was recorded within `settlement.void_window`.
 */
final readonly class SplitSubject
{
    /**
     * @param list<MemberRef> $participants
     */
    public function __construct(
        public ?MemberRef $actorMember = null,
        public ?string $factId = null,
        public ?MemberRef $payer = null,
        public array $participants = [],
        public ?ActorRef $createdBy = null,
        public ?MemberRef $from = null,
        public ?MemberRef $to = null,
        public bool $hasLaterSettlement = false,
        public bool $withinVoidWindow = false,
    ) {
    }
}
