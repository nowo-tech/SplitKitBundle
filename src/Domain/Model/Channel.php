<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * Where a call comes from: the access decision and the audit depend on it.
 */
enum Channel: string
{
    /** A controller of the host or of the bundle UI (security user). */
    case Http = 'http';
    /** The JSON API (0.2). */
    case Api = 'api';
    /** A console command (granted by default; `--actor` on writes). */
    case Console = 'console';
    /** The host's own application code (DDD use cases): members and ledger management granted, the rest checked. */
    case Host = 'host';
}
