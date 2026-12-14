<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Testing;

use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\ConfigurableSplitKitAccessChecker;
use Nowo\SplitKitBundle\Testing\SplitKitAccessCheckerContractTestCase;
use Nowo\SplitKitBundle\Tests\Fixtures\MappedActorResolver;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The contract test kit with host-shaped refs (UUIDs) and e-mail identifiers mapped by the actor resolver.
 */
final class HostShapedRefsContractTest extends SplitKitAccessCheckerContractTestCase
{
    private const IDS = [
        'alice'   => '0193b0a1-0000-7000-8000-00000000a11c',
        'bob'     => '0193b0a1-0000-7000-8000-000000000b0b',
        'carol'   => '0193b0a1-0000-7000-8000-0000000ca201',
        'mallory' => '0193b0a1-0000-7000-8000-0000000ba11e',
    ];

    protected function createChecker(): SplitKitAccessCheckerInterface
    {
        $map = [];
        foreach (self::IDS as $role => $id) {
            $map[$role . '@example.test'] = $id;
        }

        return new ConfigurableSplitKitAccessChecker([], null, new MappedActorResolver($map));
    }

    protected function createPlainUser(string $identifier): InMemoryUser
    {
        $role = array_search($identifier, self::IDS, true);
        self::assertIsString($role, 'The kit passes the actor ref of a member.');

        return new InMemoryUser($role . '@example.test', null, ['ROLE_USER']);
    }

    protected function ledgerRef(): LedgerRef
    {
        return new LedgerRef('0193b0a1-0000-7000-8000-0000000001ed');
    }

    protected function memberRef(string $role): MemberRef
    {
        return new MemberRef(self::IDS[$role]);
    }
}
