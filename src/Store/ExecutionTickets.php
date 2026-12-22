<?php

declare(strict_types=1);

namespace FancyChat\Store;

/** Optional bounded, one-use execution index. A missing/expired ticket always refuses. */
interface ExecutionTickets
{
    public function issueExecution(string $ticket, string $threadId, string $turnId, int $expiresAt): void;

    /** Atomically consumes and DELETES a waiting ticket, scoped to its turn. */
    public function takeExecution(string $ticket, string $threadId, string $turnId, int $nowMs): bool;

    /** Retires run and cancel rows for a terminal turn, never approval/question ids. */
    public function retireExecutions(string $threadId, string $turnId): void;

    /** Drops expired waiting tickets and pre-upgrade run tombstones. */
    public function expireExecutions(int $nowMs): void;
}
