<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Bridge\Scheduler;

use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The schedule `nowo_split_kit` (`scheduler.enabled`): {@see PurgeSplitIdempotency} every `scheduler.frequency`
 * (default one day). Consume it with `messenger:consume scheduler_nowo_split_kit`.
 */
final readonly class SplitKitPurgeSchedule implements ScheduleProviderInterface
{
    /** Schedule name (transport `scheduler_nowo_split_kit`). */
    public const NAME = 'nowo_split_kit';

    /**
     * @param string $frequency a `RecurringMessage::every()` frequency (`1 day`, `PT12H`)
     */
    public function __construct(private string $frequency = '1 day')
    {
    }

    /**
     * {@inheritDoc}
     */
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every($this->frequency, new PurgeSplitIdempotency()));
    }
}
