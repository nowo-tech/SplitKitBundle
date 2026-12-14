<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Testing;

use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\ConfigurableSplitKitAccessChecker;
use Nowo\SplitKitBundle\Testing\SplitKitAccessCheckerContractTestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The shipped contract test kit run against the default checker.
 */
final class ConfigurableCheckerContractTest extends SplitKitAccessCheckerContractTestCase
{
    protected function createChecker(): SplitKitAccessCheckerInterface
    {
        return new ConfigurableSplitKitAccessChecker(['ROLE_SPLIT_MANAGER'], new RoleHierarchy(['ROLE_ADMIN' => ['ROLE_SPLIT_MANAGER']]));
    }

    protected function createPlainUser(string $identifier): InMemoryUser
    {
        return new InMemoryUser($identifier, null, ['ROLE_USER']);
    }
}
