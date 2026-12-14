<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Event;

/**
 * Event names of the bundle (the domain events are dispatched by class name).
 */
final class SplitKitEvents
{
    /** {@see SplitAccessCheckEvent}: before every read and write (`SPLIT_ACCESS_CHECK`). */
    public const ACCESS_CHECK = 'nowo_split_kit.access_check';
}
