<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Security;

use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitPermissionSubject;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class SecurityTest extends KernelTestCase
{
    #[Test]
    public function theVoterAndTheOperationsUseTheSecurityUser(): void
    {
        $this->boot(['security' => ['manager_roles' => ['ROLE_SPLIT_MANAGER']]], ['security' => true]);
        $ref = $this->trip();
        $this->login('alice', ['ROLE_USER']);
        $checker = $this->service('security.authorization_checker', AuthorizationCheckerInterface::class);
        $subject = new SplitPermissionSubject($ref, new SplitSubject(actorMember: new MemberRef('alice')));

        self::assertTrue($checker->isGranted('SPLIT_VIEW', $subject));
        self::assertTrue($checker->isGranted('SPLIT_EXPENSE_CREATE', $subject));
        self::assertFalse($checker->isGranted('SPLIT_LEDGER_MANAGE', $subject));
        self::assertFalse($checker->isGranted('SPLIT_VIEW', new SplitPermissionSubject($ref)));
        self::assertFalse($checker->isGranted('SPLIT_VIEW', $ref));
        self::assertSame('alice', $this->service(SplitActorResolverInterface::class, SplitActorResolverInterface::class)->current()?->value);

        $ops = $this->service(SplitOperations::class, SplitOperations::class);
        $ops->createExpense($ref, Harness::equal('alice', 100, 'alice', 'bob'));
        self::assertCount(2, $this->service(SplitQueries::class, SplitQueries::class)->balances($ref)->balances);

        $this->login('manager', ['ROLE_SUPER']);
        self::assertTrue($checker->isGranted('SPLIT_LEDGER_MANAGE', new SplitPermissionSubject($ref)));
        self::assertTrue($checker->isGranted('SPLIT_EXPENSE_CORRECT_SETTLED', new SplitPermissionSubject($ref)));
        $this->listener()->deny = ['SPLIT_LEDGER_MANAGE'];
        self::assertFalse($checker->isGranted('SPLIT_LEDGER_MANAGE', new SplitPermissionSubject($ref)));
        $this->listener()->reset();

        // A user acting for someone else is not trusted with that actor's rights.
        try {
            $ops->createExpense($ref, Harness::equal('alice', 100, 'alice'), null, SplitContext::http(new ActorRef('alice')));
            self::fail('Impersonation accepted.');
        } catch (AccessDeniedException $e) {
            self::assertSame('ACCESS_001', $e->errorCode());
        }
    }

    #[Test]
    public function aReservedOrInvalidIdentifierIsNoActor(): void
    {
        $this->boot([], ['security' => true]);
        $resolver = $this->service(SplitActorResolverInterface::class, SplitActorResolverInterface::class);
        self::assertNull($resolver->current());
        $this->login('system', ['ROLE_USER']);
        self::assertNull($resolver->current());
        $checker = $this->service('security.authorization_checker', AuthorizationCheckerInterface::class);
        self::assertFalse($checker->isGranted('SPLIT_VIEW', new SplitPermissionSubject(new LedgerRef('x'))));
        $this->login(' padded', ['ROLE_USER']);
        self::assertNull($resolver->current());
        self::assertFalse($checker->isGranted('SPLIT_VIEW', new SplitPermissionSubject(new LedgerRef('x'))));
    }

    #[Test]
    public function allowUnauthenticatedIsForDemosOnly(): void
    {
        $this->boot(['security' => ['allow_unauthenticated' => true]], ['security' => true]);
        $ref = $this->trip();
        $ops = $this->service(SplitOperations::class, SplitOperations::class);
        $ops->createExpense($ref, Harness::equal('bob', 100, 'alice', 'bob'), null, SplitContext::http(new ActorRef('bob')));
        self::assertSame(-50, $this->service(SplitQueries::class, SplitQueries::class)->balances($ref, SplitContext::http(new ActorRef('bob')))->balances[0]->netMinor);
    }

    private function trip(): LedgerRef
    {
        $ops = $this->service(SplitOperations::class, SplitOperations::class);
        $ref = new LedgerRef('secure');
        $ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        foreach (['alice', 'bob'] as $member) {
            $ops->ensureMember($ref, new MemberRef($member), null, Harness::as('host'));
        }

        return $ref;
    }

    /**
     * @param list<string> $roles
     */
    private function login(string $identifier, array $roles): void
    {
        $user = new InMemoryUser($identifier, null, $roles);
        $this->service('security.token_storage', TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $roles));
    }
}
