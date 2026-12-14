<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\View;

/**
 * One keyset page: the items and the cursor of the next page (the last item's id), or null on the last page.
 *
 * @template T of object
 */
final readonly class Page
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items, public ?string $next)
    {
    }
}
