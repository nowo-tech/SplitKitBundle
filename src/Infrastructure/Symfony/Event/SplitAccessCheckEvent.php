<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Event;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * `nowo_split_kit.access_check` (`SPLIT_ACCESS_CHECK`, contract section 11.3): dispatched before every read and write
 * with the action, ledger, subject, channel, actor, the security user (null without one) and the default decision.
 * `grant()` / `deny()` override it; a deny sticks, so one listener can never re-open what another closed. Write
 * decisions are taken inside the write unit on locked rows: a listener must not write.
 */
final class SplitAccessCheckEvent extends Event
{
    private bool $granted = false;

    private bool $denied = false;

    /**
     * Builds the event.
     */
    public function __construct(
        public readonly SplitAction $action,
        public readonly LedgerRef $ledger,
        public readonly SplitSubject $subject,
        public readonly Channel $channel,
        public readonly ActorRef $actor,
        public readonly ?object $user,
        public readonly bool $defaultGranted,
    ) {
    }

    /**
     * Grants (ignored after a deny).
     */
    public function grant(): void
    {
        if (!$this->denied) {
            // @igor-ignore - per-call event object, not a shared worker service.
            $this->granted = true;
        }
    }

    /**
     * Denies (sticks).
     */
    public function deny(): void
    {
        // @igor-ignore - per-call event object, not a shared worker service.
        $this->denied = true;
        // @igor-ignore - per-call event object, not a shared worker service.
        $this->granted = false;
    }

    /**
     * Whether a listener denied.
     */
    public function isDenied(): bool
    {
        return $this->denied;
    }

    /**
     * The final decision: denied ⇒ false, granted ⇒ true, else the default.
     */
    public function isGranted(): bool
    {
        return !$this->denied && ($this->granted || $this->defaultGranted);
    }
}
