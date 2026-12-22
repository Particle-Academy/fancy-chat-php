<?php

declare(strict_types=1);

namespace FancyChat\Tests\Support;

use Closure;
use FancyChat\Store\ExecutionTickets;
use FancyChat\Store\LocksThreads;
use FancyChat\Store\PendingExecutions;
use FancyChat\Store\ThreadEventStore;

/** Transparent observer: the real store still owns its transactions and all state. */
final class ObservedStore implements ExecutionTickets, LocksThreads, PendingExecutions, ThreadEventStore
{
    public int $depth = 0;
    public array $trace = [];
    public ?Closure $beforeIndex = null;
    public ?Closure $beforeAppend = null;
    public ?Closure $afterRead = null;
    public ?Closure $locateRead = null;
    public ?Closure $beforeExpire = null;
    public array $foreignOwners = [];

    public function __construct(private ThreadEventStore $inner) {}

    public function locked(string $threadId, Closure $work): mixed
    {
        return $this->inner->locked($threadId, function () use ($work): mixed {
            $this->depth++;
            try {
                return $work();
            } finally {
                $this->depth--;
            }
        });
    }

    public function append(string $threadId, array $event, int $nowMs): array
    {
        $this->trace[] = ['method' => 'append', 'depth' => $this->depth, 'args' => [$threadId, $event, $nowMs]];
        if ($this->beforeAppend !== null) {
            ($this->beforeAppend)($threadId, $event);
        }
        return $this->inner->append($threadId, $event, $nowMs);
    }

    public function after(string $threadId, int $after, int $limit): array
    {
        $this->trace[] = ['method' => 'after', 'depth' => $this->depth, 'args' => [$threadId, $after, $limit]];
        $events = $this->inner->after($threadId, $after, $limit);
        return $this->afterRead === null ? $events : ($this->afterRead)($threadId, $after, $limit, $events);
    }

    public function lastSeq(string $threadId): int
    {
        $this->trace[] = ['method' => 'lastSeq', 'depth' => $this->depth, 'args' => [$threadId]];
        return $this->inner->lastSeq($threadId);
    }

    public function checkpoint(string $threadId): array
    {
        $this->trace[] = ['method' => 'checkpoint', 'depth' => $this->depth, 'args' => [$threadId]];
        return $this->inner->checkpoint($threadId);
    }

    public function prune(string $threadId, int $keep): void
    {
        $this->trace[] = ['method' => 'prune', 'depth' => $this->depth, 'args' => [$threadId, $keep]];
        $this->inner->prune($threadId, $keep);
    }

    public function index(string $hitlId, string $threadId, string $kind, string $state): void
    {
        $this->trace[] = ['method' => 'index', 'depth' => $this->depth, 'args' => [$hitlId, $threadId, $kind, $state]];
        if ($this->beforeIndex !== null && ($this->beforeIndex)($hitlId, $kind) === false) {
            return;
        }
        $this->inner->index($hitlId, $threadId, $kind, $state);
    }

    public function locate(string $hitlId): ?string
    {
        $this->trace[] = ['method' => 'locate', 'depth' => $this->depth, 'args' => [$hitlId]];
        if (isset($this->foreignOwners[$hitlId])) {
            return $this->foreignOwners[$hitlId];
        }
        $owner = $this->inner->locate($hitlId);
        return $this->locateRead === null ? $owner : ($this->locateRead)($hitlId, $owner);
    }

    public function claim(string $hitlId, string $from, string $to): bool
    {
        $this->trace[] = ['method' => 'claim', 'depth' => $this->depth, 'args' => [$hitlId, $from, $to]];
        return $this->inner->claim($hitlId, $from, $to);
    }

    public function setHitlState(string $hitlId, string $state): void
    {
        $this->trace[] = ['method' => 'setHitlState', 'depth' => $this->depth, 'args' => [$hitlId, $state]];
        $this->inner->setHitlState($hitlId, $state);
    }

    public function staleThreads(int $beforeMs): array
    {
        $this->trace[] = ['method' => 'staleThreads', 'depth' => $this->depth, 'args' => [$beforeMs]];
        return $this->inner->staleThreads($beforeMs);
    }

    public function openUndo(string $actionId, string $threadId, string $kind, int $deadlineMs): void
    {
        $this->trace[] = ['method' => 'openUndo', 'depth' => $this->depth, 'args' => [$actionId, $threadId, $kind, $deadlineMs]];
        $this->inner->openUndo($actionId, $threadId, $kind, $deadlineMs);
    }

    public function undoAction(string $actionId): ?array
    {
        $this->trace[] = ['method' => 'undoAction', 'depth' => $this->depth, 'args' => [$actionId]];
        return $this->inner->undoAction($actionId);
    }

    public function claimUndo(string $actionId, string $from, string $to): bool
    {
        $this->trace[] = ['method' => 'claimUndo', 'depth' => $this->depth, 'args' => [$actionId, $from, $to]];
        return $this->inner->claimUndo($actionId, $from, $to);
    }

    public function setUndoState(string $actionId, string $state): void
    {
        $this->trace[] = ['method' => 'setUndoState', 'depth' => $this->depth, 'args' => [$actionId, $state]];
        $this->inner->setUndoState($actionId, $state);
    }

    public function expiredUndos(int $nowMs, int $limit): array
    {
        $this->trace[] = ['method' => 'expiredUndos', 'depth' => $this->depth, 'args' => [$nowMs, $limit]];
        return $this->inner->expiredUndos($nowMs, $limit);
    }

    public function issueExecution(string $ticket, string $threadId, string $turnId, int $expiresAt): void
    {
        $this->trace[] = ['method' => 'issueExecution', 'depth' => $this->depth, 'args' => [$ticket, $threadId, $turnId, $expiresAt]];
        $this->inner->issueExecution($ticket, $threadId, $turnId, $expiresAt);
    }

    public function takeExecution(string $ticket, string $threadId, string $turnId, int $nowMs): bool
    {
        $this->trace[] = ['method' => 'takeExecution', 'depth' => $this->depth, 'args' => [$ticket, $threadId, $turnId, $nowMs]];
        return $this->inner->takeExecution($ticket, $threadId, $turnId, $nowMs);
    }

    public function retireExecutions(string $threadId, string $turnId): void
    {
        $this->trace[] = ['method' => 'retireExecutions', 'depth' => $this->depth, 'args' => [$threadId, $turnId]];
        $this->inner->retireExecutions($threadId, $turnId);
    }

    public function expireExecutions(int $nowMs): void
    {
        $this->trace[] = ['method' => 'expireExecutions', 'depth' => $this->depth, 'args' => [$nowMs]];
        if ($this->beforeExpire !== null) {
            ($this->beforeExpire)();
        }
        $this->inner->expireExecutions($nowMs);
    }

    public function executionIsWaiting(string $threadId, string $turnId): bool
    {
        $this->trace[] = ['method' => 'executionIsWaiting', 'depth' => $this->depth, 'args' => [$threadId, $turnId]];
        return $this->inner instanceof PendingExecutions && $this->inner->executionIsWaiting($threadId, $turnId);
    }
}
