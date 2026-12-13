<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Keeps the dispatched events.
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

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
