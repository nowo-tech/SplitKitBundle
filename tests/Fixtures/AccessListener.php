<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitAccessCheckEvent;

use function in_array;

/**
 * Records the access checks and grants or denies the actions listed by the test.
 */
final class AccessListener
{
    /** @var list<SplitAccessCheckEvent> */
    public array $seen = [];

    /** @var list<string> */
    public array $deny = [];

    /** @var list<string> */
    public array $grant = [];

    public function onAccessCheck(SplitAccessCheckEvent $event): void
    {
        $this->seen[] = $event;
        if (in_array($event->action->value, $this->grant, true)) {
            $event->grant();
        }
        if (in_array($event->action->value, $this->deny, true)) {
            $event->deny();
        }
    }

    public function reset(): void
    {
        $this->seen  = [];
        $this->deny  = [];
        $this->grant = [];
    }
}
