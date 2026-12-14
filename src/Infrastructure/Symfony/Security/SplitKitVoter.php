<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Security;

use LogicException;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

use function assert;

/**
 * `SPLIT_VIEW`, `SPLIT_EXPENSE_CREATE`, … on a {@see SplitPermissionSubject}: the same decision as the guard (checker,
 * then `nowo_split_kit.access_check`) for the user of the token being voted on, on the HTTP channel. With Symfony's
 * default `affirmative` strategy a host voter that grants the same attributes wins over this one: map permissions with
 * the checker or the event to keep deny-by-default.
 *
 * @extends Voter<string, SplitPermissionSubject>
 */
final class SplitKitVoter extends Voter
{
    /**
     * Builds the voter.
     */
    public function __construct(private readonly SplitAccessGateInterface $gate)
    {
    }

    /**
     * {@inheritDoc}
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return SplitAction::fromAttribute($attribute) instanceof SplitAction && $subject instanceof SplitPermissionSubject;
    }

    /**
     * {@inheritDoc}
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $action = SplitAction::fromAttribute($attribute) ?? throw new LogicException('Unsupported attribute.');
        assert($subject instanceof SplitPermissionSubject);
        try {
            $actor = new ActorRef($token->getUserIdentifier());
        } catch (InvalidValueException) {
            return false;
        }
        if ($actor->value === ActorRef::SYSTEM) {
            return false;
        }
        if ($this->gate instanceof SplitKitGuard) {
            return $this->gate->isGrantedForUser($action, $subject->ledger, $subject->subject, Channel::Http, $actor, $token->getUser());
        }

        return $this->gate->isGranted($action, $subject->ledger, $subject->subject, Channel::Http, $actor);
    }
}
