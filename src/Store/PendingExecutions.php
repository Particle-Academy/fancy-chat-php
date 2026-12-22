<?php

declare(strict_types=1);

namespace FancyChat\Store;

/** Optional queued-job observation. Read under the same thread lock as ticket claims. */
interface PendingExecutions
{
    public function executionIsWaiting(string $threadId, string $turnId): bool;
}
