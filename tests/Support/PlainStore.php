<?php

declare(strict_types=1);

namespace FancyChat\Tests\Support;

use FancyChat\Store\ThreadEventStore;

/** A host's own store: the required contract and none of the optional interfaces. */
final class PlainStore implements ThreadEventStore
{
    public function __construct(private ThreadEventStore $inner) {}

    public function append(string $threadId, array $event, int $nowMs): array { return $this->inner->append($threadId, $event, $nowMs); }

    public function after(string $threadId, int $after, int $limit): array { return $this->inner->after($threadId, $after, $limit); }

    public function lastSeq(string $threadId): int { return $this->inner->lastSeq($threadId); }

    public function checkpoint(string $threadId): array { return $this->inner->checkpoint($threadId); }

    public function prune(string $threadId, int $keep): void { $this->inner->prune($threadId, $keep); }

    public function index(string $hitlId, string $threadId, string $kind, string $state): void { $this->inner->index($hitlId, $threadId, $kind, $state); }

    public function locate(string $hitlId): ?string { return $this->inner->locate($hitlId); }

    public function claim(string $hitlId, string $from, string $to): bool { return $this->inner->claim($hitlId, $from, $to); }

    public function setHitlState(string $hitlId, string $state): void { $this->inner->setHitlState($hitlId, $state); }

    public function staleThreads(int $beforeMs): array { return $this->inner->staleThreads($beforeMs); }

    public function openUndo(string $actionId, string $threadId, string $kind, int $deadlineMs): void { $this->inner->openUndo($actionId, $threadId, $kind, $deadlineMs); }

    public function undoAction(string $actionId): ?array { return $this->inner->undoAction($actionId); }

    public function claimUndo(string $actionId, string $from, string $to): bool { return $this->inner->claimUndo($actionId, $from, $to); }

    public function setUndoState(string $actionId, string $state): void { $this->inner->setUndoState($actionId, $state); }

    public function expiredUndos(int $nowMs, int $limit): array { return $this->inner->expiredUndos($nowMs, $limit); }
}
