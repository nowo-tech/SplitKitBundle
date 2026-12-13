<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `ACCESS_001` (the ledger is not visible to the actor: answered as "not found") or `ACCESS_002` (visible, action
 * denied).
 */
final class AccessDeniedException extends SplitKitException
{
    /** Hidden: 404. */
    public const HIDDEN = 'ACCESS_001';

    /** Forbidden: 403. */
    public const FORBIDDEN = 'ACCESS_002';

    /**
     * Builds the exception.
     */
    public function __construct(public readonly bool $hidden)
    {
        parent::__construct($hidden ? self::HIDDEN : self::FORBIDDEN, $hidden ? 'split_kit.error.ledger_not_found' : 'split_kit.error.access_denied');
    }

    /**
     * {@inheritDoc}
     */
    public function httpStatus(): int
    {
        return $this->hidden ? 404 : 403;
    }

    /**
     * {@inheritDoc}
     */
    public function exitCode(): int
    {
        return 4;
    }
}
