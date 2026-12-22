<?php

declare(strict_types=1);

namespace FancyChat\Store;

use Closure;

/**
 * A store that can make several appends to one thread one step. The server asks
 * for it wherever it decides by the thread's state and then appends: without it,
 * two processes can both decide. Both stores of this package implement it; a
 * store of your own keeps working without it, minus that guarantee.
 */
interface LocksThreads
{
    /**
     * Runs `$work` while no other process appends to the thread. All of what it
     * stored is kept, or none if it throws. It may run again after a deadlock.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function locked(string $threadId, Closure $work): mixed;
}
