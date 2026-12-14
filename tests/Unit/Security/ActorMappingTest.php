<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Security;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\ConfigurableSplitKitAccessChecker;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitKitGuard;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitKitVoter;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitPermissionSubject;
use Nowo\SplitKitBundle\Tests\Fixtures\FixedActorResolver;
use Nowo\SplitKitBundle\Tests\Fixtures\MappedActorResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * A host whose security user identifiers are e-mail addresses and whose actor refs are its own ids: the HTTP channel
 * binds a user to the actor resolver's `actorFor($user)` (guard, voter, default checker), never to anyone else.
 */
final class ActorMappingTest extends TestCase
{
    private const ALICE = '0193b0a1-0000-7000-8000-00000000a11c';
    private const BOB   = '0193b0a1-0000-7000-8000-000000000b0b';

    #[Test]
    public function theGuardBindsTheUserToTheMappedActorOnly(): void
    {
        $tokens   = new TokenStorage();
        $resolver = self::resolver($tokens);
        $guard    = new SplitKitGuard(new ConfigurableSplitKitAccessChecker([], null, $resolver), new EventDispatcher(), false, $tokens, $resolver);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('alice@example.test', null, ['ROLE_USER']), 'main'));

        self::assertTrue($guard->isGranted(SplitAction::View, self::ledger(), self::aliceMember(), Channel::Http, new ActorRef(self::ALICE)));
        // Another actor than the user's: never bound, whatever the subject says.
        self::assertFalse($guard->isGranted(SplitAction::View, self::ledger(), new SplitSubject(actorMember: new MemberRef(self::BOB)), Channel::Http, new ActorRef(self::BOB)));
        // The identifier itself is not an actor any more.
        self::assertFalse($guard->isGranted(SplitAction::View, self::ledger(), new SplitSubject(actorMember: new MemberRef('alice@example.test')), Channel::Http, new ActorRef('alice@example.test')));

        self::assertSame(self::ALICE, $guard->actorFor(new InMemoryUser('alice@example.test', null))?->value);
        self::assertNull($guard->actorFor(null));
        self::assertNull($guard->actorFor(new InMemoryUser('nobody@example.test', null)));
        self::assertNull($guard->actorFor(new InMemoryUser('root@example.test', null)), 'The reserved system actor is never a user.');
    }

    #[Test]
    public function withoutAMappingTheIdentifierIsTheActor(): void
    {
        $tokens = new TokenStorage();
        $guard  = new SplitKitGuard(new ConfigurableSplitKitAccessChecker(), new EventDispatcher(), false, $tokens, new SecurityActorResolver($tokens));
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('alice@example.test', null, ['ROLE_USER']), 'main'));

        self::assertFalse($guard->isGranted(SplitAction::View, self::ledger(), self::aliceMember(), Channel::Http, new ActorRef(self::ALICE)));
        self::assertSame('alice@example.test', $guard->actorFor(new InMemoryUser('alice@example.test', null))?->value);
        self::assertNull($guard->actorFor(new stdClass()));
        self::assertNull((new SecurityActorResolver())->actorFor(new stdClass()));

        // A resolver without the mapping interface (or none): the identifier, as in 0.1.0.
        $legacy = new SplitKitGuard(new ConfigurableSplitKitAccessChecker(), new EventDispatcher(), false, null, new FixedActorResolver('anyone'));
        self::assertSame('alice@example.test', $legacy->actorFor(new InMemoryUser('alice@example.test', null))?->value);
        self::assertNull($legacy->actorFor(new InMemoryUser('system', null)));
        self::assertNull((new SplitKitGuard(new ConfigurableSplitKitAccessChecker(), new EventDispatcher()))->actorFor(new stdClass()));
    }

    #[Test]
    public function theVoterUsesTheMappedActor(): void
    {
        $resolver = self::resolver();
        $voter    = new SplitKitVoter(new SplitKitGuard(new ConfigurableSplitKitAccessChecker([], null, $resolver), new EventDispatcher(), false, null, $resolver));
        $subject  = new SplitPermissionSubject(self::ledger(), self::aliceMember());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(self::token('alice@example.test'), $subject, ['SPLIT_VIEW']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(self::token('bob@example.test'), $subject, ['SPLIT_VIEW']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(self::token('nobody@example.test'), $subject, ['SPLIT_VIEW']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(self::token('root@example.test'), $subject, ['SPLIT_VIEW']));
    }

    #[Test]
    public function theDefaultCheckerMapsTheUserToo(): void
    {
        $checker = new ConfigurableSplitKitAccessChecker([], null, self::resolver());

        self::assertTrue($checker->can(new InMemoryUser('alice@example.test', null), SplitAction::View, self::ledger(), self::aliceMember()));
        self::assertFalse($checker->can(new InMemoryUser('nobody@example.test', null), SplitAction::View, self::ledger(), self::aliceMember()));
        self::assertFalse($checker->can(new InMemoryUser('root@example.test', null), SplitAction::View, self::ledger(), new SplitSubject(actorMember: new MemberRef(ActorRef::SYSTEM))));
        self::assertFalse((new ConfigurableSplitKitAccessChecker())->can(new InMemoryUser('system', null), SplitAction::View, self::ledger(), new SplitSubject(actorMember: new MemberRef(ActorRef::SYSTEM))));
    }

    private static function resolver(?TokenStorage $tokens = null): MappedActorResolver
    {
        return new MappedActorResolver(['alice@example.test' => self::ALICE, 'bob@example.test' => self::BOB, 'root@example.test' => ActorRef::SYSTEM], $tokens);
    }

    private static function token(string $identifier): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser($identifier, null, ['ROLE_USER']), 'main');
    }

    private static function ledger(): LedgerRef
    {
        return new LedgerRef('0193b0a1-0000-7000-8000-0000000001ed');
    }

    private static function aliceMember(): SplitSubject
    {
        return new SplitSubject(actorMember: new MemberRef(self::ALICE));
    }
}
