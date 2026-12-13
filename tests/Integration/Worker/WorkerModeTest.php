<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Worker;

use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * REQ-RUNTIME-002 (FrankenPHP worker, kernel kept between requests, no reset): one booted kernel serves many
 * "requests" with different users and ledgers; nothing of one request (actor, ledger, failure) reaches the next, and
 * memory stays flat.
 */
final class WorkerModeTest extends KernelTestCase
{
    #[Test]
    public function oneKernelServesManyRequestsWithoutLeaks(): void
    {
        $this->boot([], ['security' => true, 'quiet' => true, 'no_debug' => true]);
        $ops     = $this->service(SplitOperations::class, SplitOperations::class);
        $queries = $this->service(SplitQueries::class, SplitQueries::class);
        $tokens  = $this->service('security.token_storage', TokenStorageInterface::class);
        foreach (['l1', 'l2'] as $name) {
            $ops->ensureLedger(new LedgerRef($name), new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
            $ops->ensureMember(new LedgerRef($name), new MemberRef('alice'), null, Harness::as('host'));
        }
        $ops->ensureMember(new LedgerRef('l1'), new MemberRef('bob'), null, Harness::as('host'));

        $baseline = 0;
        for ($request = 0; $request < 300; ++$request) {
            $user = $request % 2 === 0 ? 'alice' : 'bob';
            $tokens->setToken(new UsernamePasswordToken(new InMemoryUser($user, null, ['ROLE_USER']), 'main', ['ROLE_USER']));
            if ($user === 'alice') {
                $ops->createExpense(new LedgerRef('l1'), Harness::equal('alice', 2, 'alice', 'bob'));
            } else {
                try {
                    $queries->balances(new LedgerRef('l2'));
                    self::fail('bob saw l2.');
                } catch (AccessDeniedException) {
                }
            }
            $tokens->setToken(null);
            if ($request === 50) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
        }
        gc_collect_cycles();
        self::assertLessThan(4 * 1024 * 1024, memory_get_usage() - $baseline);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('bob', null, ['ROLE_USER']), 'main', ['ROLE_USER']));
        self::assertSame(-150, $queries->balances(new LedgerRef('l1'))->balances[1]->netMinor);
    }
}
