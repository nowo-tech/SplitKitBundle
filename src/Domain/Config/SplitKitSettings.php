<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Config;

use Nowo\SplitKitBundle\Domain\Balance\TransferPlanner;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;
use Nowo\SplitKitBundle\Domain\Split\Splitter;

use function in_array;

/**
 * The runtime settings (REQ-RUNTIME-004, contract section 16), served by
 * {@see SplitKitConfigProviderInterface} on every operation. Values are clamped to the
 * hard bounds, so a provider can never lift them.
 */
final readonly class SplitKitSettings
{
    /** Default maximum amount (≈ 10^9 units at two decimals). */
    public const DEFAULT_MAX_AMOUNT = 99_999_999_999;

    /** Shortest idempotency TTL (Q-SPL-7). */
    public const MIN_IDEMPOTENCY_TTL = 30 * 86_400;

    public int $maxAmountMinor;

    public int $maxParticipants;

    public int $maxMembersPerLedger;

    public int $exactMaxMembers;

    public int $voidWindowSeconds;

    public ?int $idempotencyTtlSeconds;

    /**
     * @param list<OperationName> $idempotencyRequiredFor
     */
    public function __construct(
        int $maxAmountMinor = self::DEFAULT_MAX_AMOUNT,
        int $maxParticipants = 200,
        int $maxMembersPerLedger = 500,
        int $exactMaxMembers = 12,
        int $voidWindowSeconds = 86_400,
        ?int $idempotencyTtlSeconds = null,
        public array $idempotencyRequiredFor = [OperationName::RecordSettlement],
        public bool $leaveRequiresZero = true,
        public bool $requireReasonAfterSettlement = true,
    ) {
        $this->maxAmountMinor        = max(1, min($maxAmountMinor, Splitter::HARD_MAX_AMOUNT));
        $this->maxParticipants       = max(1, min($maxParticipants, Splitter::HARD_MAX_PARTICIPANTS));
        $this->maxMembersPerLedger   = max(2, min($maxMembersPerLedger, 10_000));
        $this->exactMaxMembers       = max(0, min($exactMaxMembers, TransferPlanner::MAX_EXACT_MEMBERS));
        $this->voidWindowSeconds     = max(0, $voidWindowSeconds);
        $this->idempotencyTtlSeconds = $idempotencyTtlSeconds === null ? null : max(self::MIN_IDEMPOTENCY_TTL, $idempotencyTtlSeconds);
    }

    /**
     * Whether the operation needs an idempotency key.
     */
    public function requiresKey(OperationName $operation): bool
    {
        return in_array($operation, $this->idempotencyRequiredFor, true);
    }
}
