<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;

/**
 * One revision of an expense: payer, total, mode, shares in member ref byte order, texts, author and time.
 */
final readonly class RevisionView
{
    /**
     * @param list<ShareView> $shares
     */
    public function __construct(
        public int $revision,
        public string $payerRef,
        public int $totalMinor,
        public SplitMode $mode,
        public array $shares,
        public ?string $label,
        public ?string $occurredOn,
        public ?string $externalRef,
        public string $author,
        public DateTimeImmutable $createdAt,
        public ?string $reason,
    ) {
    }
}
