<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Closure;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Keeps the dispatched events.
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    /** @var (Closure(object): void)|null called for every event, like a host listener */
    public ?Closure $listener = null;

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        if ($this->listener instanceof Closure) {
            ($this->listener)($event);
        }

        return $event;
    }

    /**
     * Short class names of the events, in order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (object $e): string => substr(strrchr($e::class, '\\') ?: $e::class, 1), $this->events);
    }
}
