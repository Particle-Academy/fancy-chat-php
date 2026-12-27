<?php

declare(strict_types=1);

namespace FancyChat;

use Closure;
use DateTimeImmutable;
use FancyChat\Backend\AgentBackend;
use FancyChat\Backend\CancelOutcome;
use FancyChat\Backend\SuggestionRequest;
use FancyChat\Backend\SuggestsReplies;
use FancyChat\Backend\TurnInput;
use FancyChat\Contract\Envelope;
use FancyChat\Contract\Hitl;
use FancyChat\Contract\Json;
use FancyChat\Contract\Machines;
use FancyChat\Contract\Parts;
use FancyChat\Contract\Plan;
use FancyChat\Contract\Projection;
use FancyChat\Contract\Suggestions;
use FancyChat\Contract\TypedApproval;
use FancyChat\Contract\Undo;
use FancyChat\Jobs\GenerateSuggestions;
use FancyChat\Jobs\RunTurn;
use FancyChat\Store\ExecutionTickets;
use FancyChat\Store\LocksThreads;
use FancyChat\Store\PendingExecutions;
use FancyChat\Store\ThreadEventStore;
use FancyChat\Events\ChatTurnParking;
use FancyChat\Events\ChatTurnSettled;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Throwable;

/**
 * The chat server: one thread log per conversation, replayed to any client
 * from a cursor, with turns driven by a host-bound AgentBackend.
 *
 * Nothing works until the host binds `actor()` and `access()` (default deny),
 * and no user model is assumed: an actor is `{kind, id}` from the host's own
 * resolver. Decisions and answers accept only a human actor, and the body of
 * a request can never choose the actor.
 */
final class FancyChat
{
    /** Approval states a human decision leads to (machines.json): what a resume carries. */
    private const array DECIDED_APPROVAL = ['approved', 'rejected', 'edited', 'applied', 'apply-failed'];

    private const string THREAD_ID = '/^[A-Za-z0-9._:-]{1,128}$/D';

    /** Event types a backend may never emit: they are the server's or the human's. */
    private const array BACKEND_FORBIDDEN = [
        'thread.snapshot', 'thread.reset', 'turn.started', 'delivery.changed',
        'approval.decided', 'approval.applied', 'approval.withdrawn', 'question.answered',
        // Quick replies come only from the server's generator, after its checks.
        'suggestions.updated',
        // The host opens an undo window; its timer or a person closes it.
        'undo.opened', 'undo.committed', 'undo.reverted',
    ];

    private ?Closure $actorResolver = null;

    private ?Closure $accessResolver = null;

    private ?AgentBackend $backend = null;

    /**
     * Approvals and questions a backend raised in a running turn, held until the
     * turn parks (keyed by turnId). Publishing them mid-run would let a human act
     * before the run, and whatever the host records about it, is durable.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $heldHitl = [];

    /**
     * Messages known not to be a person's, so streaming into one reads the thread once.
     *
     * @var array<string, array<string, true>>
     */
    private array $agentMessages = [];

    /** @var list<int>|null the nudges to send once the thread is let go; null while nothing holds it */
    private ?array $heldNudges = null;

    /** @var list<ChatTurnSettled> listeners run only after the outer store lock is released */
    private array $heldSettled = [];

    private ?Closure $clock = null;

    private ?Closure $sleeper = null;

    /** @var array<string, StagedWrite> */
    private array $stagedWrites = [];

    /** @var array<string, Undoable> */
    private array $undoables = [];

    public function __construct(private Container $app, private ThreadEventStore $store, private Repository $config) {}

    // ---------------------------------------------------------------- binding

    /** @param  callable(Request): (array{kind: string, id: string}|null)  $resolver */
    public function actor(callable $resolver): self
    {
        $this->actorResolver = Closure::fromCallable($resolver);

        return $this;
    }

    /** @param  callable(Request, string $threadId, string $ability): bool  $resolver  abilities: read, write, cancel, decide */
    public function access(callable $resolver): self
    {
        $this->accessResolver = Closure::fromCallable($resolver);

        return $this;
    }

    public function backend(AgentBackend $backend): self
    {
        $this->backend = $backend;

        return $this;
    }

    public function stagedWrite(string $name, StagedWrite $write): self
    {
        $this->stagedWrites[$name] = $write;

        return $this;
    }

    /** Registers the host's commit/revert for one undoable action kind. */
    public function undoable(string $kind, Undoable $undoable): self
    {
        $this->undoables[$kind] = $undoable;

        return $this;
    }

    /** @param  callable(): int  $clock  milliseconds since the epoch */
    public function clock(callable $clock): self
    {
        $this->clock = Closure::fromCallable($clock);

        return $this;
    }

    /** @param  callable(int $ms): void  $sleeper */
    public function sleeper(callable $sleeper): self
    {
        $this->sleeper = Closure::fromCallable($sleeper);

        return $this;
    }

    public function store(): ThreadEventStore
    {
        return $this->store;
    }

    public function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : (int) floor(microtime(true) * 1000);
    }

    public function sleep(int $ms): void
    {
        if ($ms <= 0) {
            return;
        }
        if ($this->sleeper !== null) {
            ($this->sleeper)($ms);
        } else {
            usleep($ms * 1000);
        }
    }

    /** Logs through the host's exception handler when there is one; never into the thread. */
    private function report(Throwable $e): void
    {
        if ($this->app->bound(\Illuminate\Contracts\Debug\ExceptionHandler::class)) {
            $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($e);
        }
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config->get('fancy-chat.'.$key, $default);
    }

    private function iso(int $ms): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)).sprintf('.%03dZ', $ms % 1000);
    }

    /**
     * Runs `$work` as one step on the thread, when the store can. Never call the
     * backend, the host or the queue in it: do that with what it returns.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function locked(string $threadId, Closure $work): mixed
    {
        if (! $this->store instanceof LocksThreads || $this->heldNudges !== null) {
            return $work();
        }
        try {
            $result = $this->store->locked($threadId, function () use ($work): mixed {
                $this->heldNudges = [];
                $this->heldSettled = [];

                return $work();
            });
            $nudges = $this->heldNudges ?? [];
            $settled = $this->heldSettled;
        } finally {
            $this->heldNudges = null;
            $this->heldSettled = [];
        }
        // Only now can another process read what they announce.
        foreach ($nudges as $seq) {
            $this->nudge($threadId, $seq);
        }
        foreach ($settled as $event) {
            $this->app->make('events')->dispatch($event);
        }

        return $result;
    }

    // ------------------------------------------------------------- the log

    /**
     * Appends one event. The store assigns `seq`; `v` and `threadId` are
     * always the server's, whatever the caller passed.
     *
     * @param  array<string, mixed>  $partial  type, data, actor?, runId?, turnId?, ...
     * @return array<string, mixed>
     */
    public function append(string $threadId, array $partial): array
    {
        return $this->appendAs($threadId, $partial, 'server');
    }

    /**
     * Every append goes through here, the host's own and a backend's alike, so an
     * approval or question record is checked (shape, option kinds, preview parts,
     * an id unused in ANY thread) and stamped with its turn on every path.
     *
     * @param  array<string, mixed>  $partial
     * @param  'server'|'agent'  $origin  whose parts an approval preview is
     * @return array<string, mixed>
     */
    private function appendAs(string $threadId, array $partial, string $origin): array
    {
        return $this->appendPrepared($threadId, $this->prepareEvent($threadId, $partial, $origin));
    }

    /** Validates and calls preview hooks BEFORE taking the thread lock. */
    private function prepareEvent(string $threadId, array $partial, string $origin): array
    {
        $this->assertThreadId($threadId);
        $hitlType = $partial['type'] ?? null;
        if ($hitlType === 'approval.requested' || $hitlType === 'question.asked') {
            $data = Json::isObject($partial['data'] ?? null) ? ($partial['data'] ?? []) : [];
            $turnId = is_string($partial['turnId'] ?? null) ? $partial['turnId'] : ($this->activeTurn($this->snapshot($threadId))['turnId'] ?? null);
            if ($hitlType === 'approval.requested') {
                [$record, $error] = $this->approvalRecord($data['approval'] ?? null, $turnId, $partial['runId'] ?? null, $origin, $threadId);
                $data['approval'] = $record;
            } else {
                [$record, $error] = $this->questionRecord($data['question'] ?? null, $turnId);
                $data['question'] = $record;
            }
            if ($error !== null) {
                throw new ChatException($error, str_ends_with($error, '.duplicate') ? 409 : 422);
            }
            $partial['data'] = $data;
            if ($turnId !== null) {
                $partial['turnId'] = $turnId;
            }
        }
        $event = [
            'v' => 1,
            'seq' => 1,
            'threadId' => $threadId,
            'at' => $this->iso($this->now()),
            'type' => $partial['type'] ?? null,
            'actor' => $partial['actor'] ?? ['kind' => 'system', 'id' => 'fancy-chat'],
            'data' => $partial['data'] ?? [],
        ];
        foreach (['runId', 'turnId', 'parentRunId', 'rootRunId'] as $key) {
            if (array_key_exists($key, $partial)) {
                $event[$key] = $partial[$key];
            }
        }
        $valid = Envelope::validate($event);
        if (! $valid['ok']) {
            throw new ChatException($valid['error'], 422);
        }
        $bytes = Json::bytes($event);
        if ($bytes === null) {
            throw new ChatException('event.data', 422);
        }
        if ($bytes > (int) $this->cfg('limits.event_bytes', 262144)) {
            throw new ChatException('event.size', 413);
        }

        return $event;
    }

    /** Stores a prepared envelope; no backend or preview callback runs here. */
    private function appendPrepared(string $threadId, array $event): array
    {
        $settledBefore = false;
        $stored = match ($event['type']) {
            'approval.requested' => $this->appendHitl($threadId, $event, $event['data']['approval']['approvalId'], 'approval', 'pending'),
            'question.asked' => $this->appendHitl($threadId, $event, $event['data']['question']['questionId'], 'question', 'open'),
            // A settle that changes nothing (a duplicate, or one the machine refuses) must
            // not announce again: one ChatTurnSettled per turn, whichever process ends it.
            'turn.settled' => $this->locked($threadId, function () use ($threadId, $event, &$settledBefore): array {
                $settledBefore = $this->turnIsSettled($threadId, $event['data']['turnId'] ?? null);

                $stored = $this->store->append($threadId, $event, $this->now());
                if ($this->turnIsSettled($threadId, $event['data']['turnId'] ?? null)) {
                    $this->withdrawApprovals($threadId, $event['data']['turnId'], $this->snapshot($threadId));
                    if ($this->store instanceof ExecutionTickets) {
                        $this->store->retireExecutions($threadId, $event['data']['turnId']);
                    }
                }

                return $stored;
            }),
            default => $this->store->append($threadId, $event, $this->now()),
        };
        if ($stored['type'] === 'turn.settled' && ! $settledBefore) {
            $this->announceSettled($threadId, $stored);
        }

        $keep = (int) $this->cfg('retention.events', 10000);
        if ($keep > 0 && $stored['seq'] > $keep + max(1, intdiv($keep, 10))) {
            $checkpoint = $this->store->checkpoint($threadId);
            if ($stored['seq'] - $checkpoint['seq'] > $keep + max(1, intdiv($keep, 10))) {
                $this->store->prune($threadId, $keep);
            }
        }

        $this->nudge($threadId, $stored['seq']);

        return $stored;
    }

    /**
     * Stores an approval or question with the claim on its id, or neither: when two
     * threads raise the same id at once, one of them gets it.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function appendHitl(string $threadId, array $event, string $id, string $kind, string $state): array
    {
        $work = function () use ($threadId, $event, $id, $kind, $state): array {
            if ($this->store->locate($id) !== null) {
                throw new ChatException($kind.'.duplicate', 409);
            }
            $turnId = $event['turnId'] ?? null;
            if (is_string($turnId) && ! $this->acceptsTurnEvents($threadId, $turnId)) {
                throw new ChatException($kind.'.state', 409);
            }
            $stored = $this->store->append($threadId, $event, $this->now());
            $this->store->index($id, $threadId, $kind, $state);
            if ($this->store->locate($id) !== $threadId) {
                throw new ChatException($kind.'.duplicate', 409);
            }

            return $stored;
        };
        // A parking batch catches an id conflict and keeps its other valid records.
        // Give this append its own savepoint so the caught conflict rolls back its
        // event as well. A different thread's unique-index winner is unaffected.
        if ($this->heldNudges !== null && $this->store instanceof LocksThreads) {
            return $this->store->locked($threadId, $work);
        }

        return $this->locked($threadId, $work);
    }

    /** Only an open turn can publish or accept a human decision. Call under locked(). */
    private function acceptsTurnEvents(string $threadId, string $turnId): bool
    {
        $turn = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId);

        return $turn !== null && ! in_array($turn['state'], ['settled', 'cancelling'], true);
    }

    /** Recheck and publish as one transaction, after all host callbacks. */
    private function appendRunning(string $threadId, string $turnId, array $partial, string $origin = 'server'): ?array
    {
        $event = $this->prepareEvent($threadId, $partial, $origin);

        return $this->locked($threadId, function () use ($threadId, $turnId, $event): ?array {
            $turn = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId);
            if (($turn['state'] ?? null) !== 'running') {
                return null;
            }

            return $this->appendPrepared($threadId, $event);
        });
    }

    private function turnIsSettled(string $threadId, mixed $turnId): bool
    {
        if (! is_string($turnId)) {
            return false;
        }

        return ($this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId)['state'] ?? null) === 'settled';
    }

    /** @param  array<string, mixed>  $stored */
    private function announceSettled(string $threadId, array $stored): void
    {
        $turnId = $stored['data']['turnId'] ?? null;
        if (! is_string($turnId)) {
            return;
        }
        $turn = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId);
        if ($turn === null || $turn['state'] !== 'settled' || ! is_string($turn['outcome'])) {
            return;
        }
        $event = new ChatTurnSettled($threadId, $turnId, $turn['outcome'], is_string($turn['reason'] ?? null) ? $turn['reason'] : null);
        if ($this->heldNudges !== null) {
            $this->heldSettled[] = $event;

            return;
        }
        $this->app->make('events')->dispatch($event);
    }

    private function nudge(string $threadId, int $seq): void
    {
        if (! $this->cfg('nudge.enabled', false)) {
            return;
        }
        if ($this->heldNudges !== null) {
            $this->heldNudges[] = $seq;

            return;
        }
        try {
            $channel = str_replace('{threadId}', $threadId, (string) $this->cfg('nudge.channel', 'private-fancy-chat.{threadId}'));
            $this->app->make('Illuminate\Broadcasting\BroadcastManager')
                ->connection($this->cfg('nudge.connection'))
                ->broadcast([$channel], (string) $this->cfg('nudge.event', 'fancy-chat.seq'), ['threadId' => $threadId, 'seq' => $seq]);
        } catch (Throwable) {
            // A nudge is a hint. A missed one costs nothing: clients resume from their cursor.
        }
    }

    /**
     * The projected thread at `$at` (default: now), from the checkpoint plus
     * the retained events.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $threadId, ?int $at = null): array
    {
        $checkpoint = $this->store->checkpoint($threadId);
        $last = $this->store->lastSeq($threadId);
        if ($at !== null && $at < $checkpoint['seq']) {
            throw new ChatException('snapshot.gone', 410);
        }
        if ($at !== null && $at > $last) {
            throw new ChatException('snapshot.at', 422);
        }
        $upTo = $at ?? $last;
        // A checkpoint written before a field existed reads it as its empty value (null rather than absent).
        $state = $checkpoint['state'] + ['suggestions' => null];
        $cursor = $checkpoint['seq'];
        while ($cursor < $upTo) {
            $page = $this->store->after($threadId, $cursor, 1000);
            if ($page === []) {
                break;
            }
            foreach ($page as $event) {
                if ($event['seq'] > $upTo) {
                    break 2;
                }
                Projection::apply($state, $event);
                $cursor = $event['seq'];
            }
        }

        return $state;
    }

    /**
     * Events after a cursor. A cursor older than retention gets a synthesized
     * `thread.reset` carrying the checkpoint, then the retained events.
     *
     * @return list<array<string, mixed>>
     */
    public function eventsAfter(string $threadId, int $after, int $limit): array
    {
        $checkpoint = $this->store->checkpoint($threadId);
        if ($checkpoint['seq'] > 0 && $after < $checkpoint['seq']) {
            $reset = [
                'v' => 1,
                'seq' => $checkpoint['seq'],
                'threadId' => $threadId,
                'at' => $this->iso($this->now()),
                'type' => 'thread.reset',
                'actor' => ['kind' => 'system', 'id' => 'fancy-chat'],
                'data' => ['snapshot' => $checkpoint['state']],
            ];

            return [$reset, ...$this->store->after($threadId, $checkpoint['seq'], max(0, $limit - 1))];
        }

        return $this->store->after($threadId, $after, $limit);
    }

    /**
     * Long-poll: waits up to `$waitMs` (clamped to poll.max_wait_ms) for events after the cursor.
     *
     * @return array{events: list<array<string, mixed>>, next: int}
     */
    public function poll(string $threadId, int $after, int $waitMs): array
    {
        $limit = max(1, (int) $this->cfg('poll.limit', 500));
        $wait = max(0, min($waitMs, (int) $this->cfg('poll.max_wait_ms', 30000)));
        $interval = max(1, (int) $this->cfg('poll.interval_ms', 250));
        $start = $this->now();
        while (true) {
            $events = $this->eventsAfter($threadId, $after, $limit);
            $elapsed = $this->now() - $start;
            if ($events !== [] || $elapsed >= $wait) {
                break;
            }
            $this->sleep(min($interval, $wait - $elapsed));
        }

        return ['events' => $events, 'next' => $events === [] ? $after : (int) end($events)['seq']];
    }

    /**
     * Writes the SSE stream: replay from the cursor, then live until
     * sse.max_duration_ms, with heartbeat comments while idle. Always returns.
     */
    public function stream(string $threadId, int $after): void
    {
        $level = ob_get_level();
        $write = function (string $chunk) use ($level): void {
            echo $chunk;
            if (ob_get_level() > $level) {
                ob_flush();
            }
            flush();
        };
        $limit = max(1, (int) $this->cfg('poll.limit', 500));
        $max = max(0, (int) $this->cfg('sse.max_duration_ms', 55000));
        $interval = max(1, (int) $this->cfg('sse.interval_ms', 250));
        $heartbeat = max(1, (int) $this->cfg('sse.heartbeat_ms', 15000));

        $emit = function () use (&$after, $threadId, $limit, $write): bool {
            $sent = false;
            while (true) {
                $events = $this->eventsAfter($threadId, $after, $limit);
                if ($events === []) {
                    return $sent;
                }
                foreach ($events as $event) {
                    $write('id: '.$event['seq']."\ndata: ".Json::encode($event)."\n\n");
                    $after = (int) $event['seq'];
                }
                $sent = true;
            }
        };

        $write('retry: '.(int) $this->cfg('sse.retry_ms', 2000)."\n\n");
        $start = $this->now();
        $lastWrite = $start;
        if ($emit()) {
            $lastWrite = $this->now();
        }
        while (! connection_aborted()) {
            $elapsed = $this->now() - $start;
            if ($elapsed >= $max) {
                break;
            }
            $this->sleep(min($interval, $max - $elapsed));
            if ($emit()) {
                $lastWrite = $this->now();
            } elseif ($this->now() - $lastWrite >= $heartbeat) {
                $write(": heartbeat\n\n");
                $lastWrite = $this->now();
            }
        }
    }

    // ------------------------------------------------------------ the host

    /** @return array{kind: string, id: string, label?: string} */
    public function resolveActor(Request $request): array
    {
        if ($this->actorResolver === null || $this->accessResolver === null) {
            throw new ChatException('chat.unconfigured', 403);
        }
        $actor = ($this->actorResolver)($request);
        if (! is_array($actor) || ! is_string($actor['kind'] ?? null) || ! is_string($actor['id'] ?? null) || $actor['id'] === '') {
            throw new ChatException('chat.actor', 401);
        }

        $out = ['kind' => $actor['kind'], 'id' => $actor['id']];
        // A display name the host resolved (never from the request body). It is shown,
        // never compared: decisions match on kind and id alone.
        if (is_string($actor['label'] ?? null) && $actor['label'] !== '') {
            $out['label'] = $actor['label'];
        }

        return $out;
    }

    /**
     * What the bound backend can do, as booleans; all false without a backend.
     *
     * @return array{steering: bool, cancel: bool, approvals: bool}
     */
    public function backendCapabilities(): array
    {
        $c = $this->backend?->capabilities() ?? [];

        return [
            'steering' => ($c['steering'] ?? null) === true,
            'cancel' => ($c['cancel'] ?? null) === true,
            'approvals' => ($c['approvals'] ?? null) === true,
        ];
    }

    /** @return array{steering: bool, cancel: bool, approvals: bool} */
    public function capabilities(Request $request, string $threadId): array
    {
        $this->resolveActor($request);
        $this->authorize($request, $threadId, 'read');

        return $this->backendCapabilities();
    }

    public function authorize(Request $request, string $threadId, string $ability): void
    {
        $this->assertThreadId($threadId);
        if ($this->accessResolver === null || ($this->accessResolver)($request, $threadId, $ability) !== true) {
            throw new ChatException('chat.access', 403);
        }
    }

    /** @param  array{kind: string, id: string}  $actor */
    private function requireHuman(array $actor): void
    {
        if (! Hitl::canDecide($actor)) {
            throw new ChatException('chat.actor.human', 403);
        }
    }

    public function assertThreadId(string $threadId): void
    {
        if (preg_match(self::THREAD_ID, $threadId) !== 1) {
            throw new ChatException('thread.id', 422);
        }
    }

    /** @return array{maxPartBytes: int, maxDepth: int, maxParts: int} */
    private function partLimits(): array
    {
        return [
            'maxPartBytes' => (int) $this->cfg('limits.part_bytes', 65536),
            'maxDepth' => (int) $this->cfg('limits.part_depth', 3),
            'maxParts' => (int) $this->cfg('limits.parts_per_message', 64),
        ];
    }

    // --------------------------------------------------------- the requests

    /**
     * A human sends a message. Parts are validated as untrusted (`agent`
     * origin). Mid-turn it queues; otherwise it starts a turn.
     *
     * @param  array<string, mixed>  $body  parts, supersedes?
     * @return array{messageId: string, seq: int, delivery: string}
     */
    /**
     * Re-sends a failed, interrupted or cancelled turn's ORIGINAL message parts as a
     * new turn (queued behind a running one, like any message). The parts come from
     * the log through the turn's messageId, so it needs no client state.
     *
     * @return array{messageId: string, seq: int, delivery: string}
     */
    public function retry(Request $request, string $threadId, string $turnId): array
    {
        $actor = $this->resolveActor($request);
        $this->authorize($request, $threadId, 'write');
        $this->requireHuman($actor);
        if ($this->backend === null) {
            throw new ChatException('chat.backend', 503);
        }
        $state = $this->snapshot($threadId);
        $turn = $this->findRecord($state, 'turns', 'turnId', $turnId) ?? throw new ChatException('turn.unknown', 404);
        if ($turn['state'] !== 'settled' || ! in_array($turn['outcome'], ['failed', 'interrupted', 'cancelled'], true)) {
            throw new ChatException('turn.state', 409);
        }
        $origin = is_string($turn['messageId'] ?? null) ? $this->findRecord($state, 'messages', 'id', $turn['messageId']) : null;
        if ($origin === null || $origin['parts'] === []) {
            throw new ChatException('turn.no-message', 422);
        }

        $messageId = 'm_'.bin2hex(random_bytes(8));

        return $this->enqueueOrStart($threadId, $actor, ['id' => $messageId, 'role' => 'user', 'parts' => $origin['parts'], 'delivery' => 'sent']);
    }

    /**
     * Appends a person's message and either queues it behind the active turn or
     * starts its turn: one step, so that messages arriving at once start one turn.
     *
     * @param  array{kind: string, id: string}  $actor
     * @param  array<string, mixed>  $message
     * @param  int|null  $createdSeq  when the message is already in the log
     * @return array{messageId: string, seq: int, delivery: string}
     */
    private function enqueueOrStart(string $threadId, array $actor, array $message, ?int $createdSeq = null): array
    {
        [$seq, $input] = $this->locked($threadId, function () use ($threadId, $actor, $message, $createdSeq): array {
            $state = $this->snapshot($threadId);
            $busy = $this->activeTurn($state) !== null;
            if ($busy && $createdSeq === null) {
                $queued = count(array_filter($state['messages'], fn (array $m): bool => $m['delivery'] === 'queued'));
                if ($queued >= (int) $this->cfg('limits.queue_length', 20)) {
                    throw new ChatException('queue.full', 429);
                }
            }
            $seq = $createdSeq ?? $this->append($threadId, ['type' => 'message.created', 'actor' => $actor, 'data' => ['message' => $message]])['seq'];
            if (! $busy) {
                return [$seq, $this->openTurn($threadId, $message['id'], $message['parts'])];
            }
            $this->dropWithdrawn($threadId);
            $this->append($threadId, ['type' => 'delivery.changed', 'data' => ['messageId' => $message['id'], 'action' => 'queue']]);

            return [$seq, null];
        });
        if ($input !== null) {
            $this->dispatch($input);
        }

        return ['messageId' => $message['id'], 'seq' => $seq, 'delivery' => $input === null ? 'queued' : 'sent'];
    }

    public function send(Request $request, string $threadId, array $body): array
    {
        $actor = $this->resolveActor($request);
        $this->authorize($request, $threadId, 'write');
        $this->requireHuman($actor);
        if ($this->backend === null) {
            throw new ChatException('chat.backend', 503);
        }
        $parts = $body['parts'] ?? null;
        $valid = Parts::validateList($parts, 'agent', $this->partLimits());
        if (! $valid['ok']) {
            throw new ChatException($valid['error'], 422);
        }
        $state = $this->snapshot($threadId);
        $supersedes = $body['supersedes'] ?? null;
        if ($supersedes !== null) {
            $policy = $this->editResendPolicy();
            // Edit and resend: only the author's own human message can be superseded.
            $target = is_string($supersedes) ? $this->findRecord($state, 'messages', 'id', $supersedes) : null;
            if ($target === null || ($target['role'] ?? null) !== 'user'
                || ($target['author']['kind'] ?? null) !== $actor['kind'] || ($target['author']['id'] ?? null) !== $actor['id']) {
                throw new ChatException('message.supersedes', 422);
            }
        }

        if ($supersedes === null) {
            $typed = $this->typedDecision($request, $threadId, $state, $actor, $parts);
            if ($typed !== null) {
                return $typed;
            }
        }

        $this->expireApprovals($threadId);

        $messageId = 'm_'.bin2hex(random_bytes(8));
        $message = ['id' => $messageId, 'role' => 'user', 'parts' => $parts, 'delivery' => 'sent'];
        if ($supersedes !== null) {
            $message['supersedes'] = $supersedes;
        }

        if ($supersedes !== null && $policy === 'truncate') {
            // Truncate first: it cancels the turns the removed branch left parked,
            // so the new message starts rather than queueing behind a dead turn.
            $created = $this->append($threadId, ['type' => 'message.created', 'actor' => $actor, 'data' => ['message' => $message]]);
            $this->truncateBranch($threadId, $messageId);

            return $this->enqueueOrStart($threadId, $actor, $message, $created['seq']);
        }

        return $this->enqueueOrStart($threadId, $actor, $message);
    }

    /** The host's edit-and-resend policy: `branch` (the default) or `truncate`. */
    private function editResendPolicy(): string
    {
        $policy = $this->cfg('edit_resend.policy', 'branch');
        if (! in_array($policy, ['branch', 'truncate'], true)) {
            throw new ChatException('config.edit_resend.policy', 500);
        }

        return $policy;
    }

    /**
     * Truncate policy: retracts every message in the branch `$byId` superseded
     * and withdraws its pending approvals. The branch is the projection's own
     * record, so it is the same rows the client shows.
     */
    private function truncateBranch(string $threadId, string $byId): void
    {
        $state = $this->snapshot($threadId);
        $rowIds = [];
        $supersededId = null;
        foreach ($state['branches'] as $branch) {
            if ($branch['byId'] === $byId) {
                $rowIds = $branch['rowIds'];
                $supersededId = $branch['supersededId'];
            }
        }
        foreach ($state['messages'] as $m) {
            if (in_array($m['id'], $rowIds, true) && $m['retracted'] === false) {
                $this->append($threadId, ['type' => 'message.retracted', 'data' => ['messageId' => $m['id']]]);
            }
        }
        foreach ($state['approvals'] as $a) {
            if (in_array($a['approvalId'], $rowIds, true) && $a['state'] === 'pending' && $this->store->claim($a['approvalId'], 'pending', 'withdrawn')) {
                $this->append($threadId, ['type' => 'approval.withdrawn', 'turnId' => $a['turnId'] ?? null, 'data' => ['approvalId' => $a['approvalId']]]);
            }
        }
        if ($supersededId !== null) {
            $this->cancelBranchTurns($threadId, $supersededId);
        }
    }

    /**
     * Cancels every unsettled turn a truncated branch referenced
     * (`Projection::turnsToCancelForBranch`). A parked turn has nothing
     * running, so it is settled here. An unstarted job also cannot be running;
     * a live backend is stopped outside the lock and its outcome is preserved.
     */
    private function cancelBranchTurns(string $threadId, string $supersededId): void
    {
        $state = $this->snapshot($threadId);
        foreach (Projection::turnsToCancelForBranch($state, $supersededId) as $turnId) {
            $turn = $this->locked($threadId, function () use ($threadId, $turnId): ?array {
                $turn = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId);
                if ($turn === null || $turn['state'] === 'settled') {
                    return null;
                }
                $turn['idle'] = $this->turnHasNoRunningJob($threadId, $turn);
                if ($turn['state'] !== 'cancelling') {
                    $this->append($threadId, ['type' => 'turn.transition', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'cancel']]);
                }
                $this->withdrawApprovals($threadId, $turnId, $this->snapshot($threadId));
                return $turn;
            });
            if ($turn === null) {
                continue;
            }
            $outcome = $this->cancelBackend($threadId, $turnId, 'stop');
            if ($turn['idle'] || $outcome === CancelOutcome::OK) {
                $this->settleIfOpen($threadId, $turnId, 'cancelled');
            }
        }
    }

    /**
     * Typed approval (opt-in per app). When the thread's one actionable HITL
     * item is a pending approval and the message is exactly one text part
     * matching the host's phrases, the message is the decision: it takes the
     * SAME decide path as the decision endpoint, is recorded as the human's
     * message, and is never delivered to the agent.
     *
     * @param  array<string, mixed>  $state
     * @param  array{kind: string, id: string}  $actor
     * @param  list<array<string, mixed>>  $parts
     * @return array<string, mixed>|null
     */
    private function typedDecision(Request $request, string $threadId, array $state, array $actor, array $parts): ?array
    {
        $config = (array) $this->cfg('typed_approval', []);
        if (($config['enabled'] ?? false) !== true || count($parts) !== 1 || ($parts[0]['kind'] ?? null) !== 'text' || ! is_string($parts[0]['text'] ?? null)) {
            return null;
        }
        $actionable = Hitl::pickActionable($this->hitlItems($state), null);
        $approval = $actionable === null ? null : $this->findRecord($state, 'approvals', 'approvalId', $actionable);
        $match = TypedApproval::match($parts[0]['text'], $approval, $config);
        if ($match === null || $approval === null) {
            return null;
        }

        $messageId = 'm_'.bin2hex(random_bytes(8));
        $created = $this->append($threadId, ['type' => 'message.created', 'actor' => $actor, 'data' => ['message' => [
            'id' => $messageId, 'role' => 'user', 'parts' => $parts, 'delivery' => 'sent',
        ]]]);
        try {
            $decided = $this->decide($request, $approval['approvalId'], ['optionId' => $match['optionId']]);
        } catch (Throwable $e) {
            // Not a decision after all: the message is dropped, the error stands, and nothing reached the agent.
            $this->append($threadId, ['type' => 'delivery.changed', 'data' => ['messageId' => $messageId, 'action' => 'drop']]);

            throw $e;
        }
        // Taken as the decision: `decided` is final, so the text can never reach the agent later.
        $this->append($threadId, ['type' => 'delivery.changed', 'data' => ['messageId' => $messageId, 'action' => 'decide']]);
        $this->append($threadId, ['type' => 'x-fancy-chat.typed-decision', 'actor' => $actor, 'data' => [
            'messageId' => $messageId, 'approvalId' => $approval['approvalId'], 'optionId' => $match['optionId'], 'decision' => $match['decision'],
        ]]);

        return [
            'messageId' => $messageId,
            'seq' => $created['seq'],
            'delivery' => 'decided',
            'typedDecision' => ['approvalId' => $approval['approvalId'], 'optionId' => $match['optionId'], 'decision' => $match['decision'], 'state' => $decided['approval']['state']],
        ];
    }

    /**
     * The thread's HITL items in seq order (order of first appearance), as
     * fancy-chat-js `pickActionable` takes them.
     *
     * @param  array<string, mixed>  $state
     * @return list<array{id: string, kind: string, state: string, seq: int}>
     */
    private function hitlItems(array $state): array
    {
        $items = [];
        foreach ($state['order'] as $index => $ref) {
            if ($ref['kind'] === 'approval') {
                $record = $this->findRecord($state, 'approvals', 'approvalId', $ref['id']);
            } elseif ($ref['kind'] === 'question') {
                $record = $this->findRecord($state, 'questions', 'questionId', $ref['id']);
            } else {
                continue;
            }
            $turnId = $record['turnId'] ?? null;
            if (is_string($turnId)) {
                $turn = $this->findRecord($state, 'turns', 'turnId', $turnId);
                if ($turn === null || in_array($turn['state'], ['settled', 'cancelling'], true)) {
                    continue;
                }
            }
            $items[] = ['id' => $ref['id'], 'kind' => $ref['kind'], 'state' => (string) ($record['state'] ?? 'open'), 'seq' => $index];
        }

        return $items;
    }

    // ------------------------------------------------------------- undo

    /**
     * Opens an undo window for an action the host just took. `$windowMs` is the
     * host's choice per action (default undo.default_ms), capped at undo.max_ms.
     */
    public function openUndo(string $threadId, string $kind, string $label, ?int $windowMs = null): string
    {
        $this->assertThreadId($threadId);
        if (! isset($this->undoables[$kind])) {
            throw new ChatException('undo.kind', 422);
        }
        $window = max(1, min($windowMs ?? (int) $this->cfg('undo.default_ms', 30000), (int) $this->cfg('undo.max_ms', 600000)));
        $actionId = 'ud_'.bin2hex(random_bytes(8));
        $deadline = $this->now() + $window;
        $this->store->openUndo($actionId, $threadId, $kind, $deadline);
        $this->append($threadId, ['type' => 'undo.opened', 'data' => ['actionId' => $actionId, 'label' => $label, 'deadline' => $this->iso($deadline)]]);

        return $actionId;
    }

    /**
     * A human reverts inside the window. The revert and the deadline's commit
     * each claim the window atomically, so exactly one of them runs, once.
     *
     * @return array{undo: array<string, mixed>, seq: int}
     */
    public function revertUndo(Request $request, string $actionId): array
    {
        $actor = $this->resolveActor($request);
        $this->requireHuman($actor);
        $action = $this->store->undoAction($actionId) ?? throw new ChatException('undo.unknown', 404);
        $threadId = $action['threadId'];
        $this->authorize($request, $threadId, 'write');
        if ($action['state'] !== 'open') {
            throw new ChatException('undo.state', 409);
        }
        if ($this->now() >= $action['deadlineMs']) {
            throw new ChatException('undo.expired', 409);
        }
        $undoable = $this->undoables[$action['kind']] ?? throw new ChatException('undo.kind', 409);
        if (! $this->store->claimUndo($actionId, 'open', 'reverting')) {
            throw new ChatException('undo.state', 409);
        }
        try {
            $undoable->revert($actionId, $threadId);
        } catch (Throwable $e) {
            $this->report($e);
            $this->store->setUndoState($actionId, 'open');

            throw new ChatException('undo.revert', 500);
        }
        $event = $this->append($threadId, ['type' => 'undo.reverted', 'actor' => $actor, 'data' => ['actionId' => $actionId, 'revertedBy' => $actor]]);
        $this->store->setUndoState($actionId, 'reverted');

        return ['undo' => $this->findRecord($this->snapshot($threadId), 'undos', 'actionId', $actionId), 'seq' => $event['seq']];
    }

    /** Commits every window whose deadline has passed. Each commit runs once; a throw leaves it open for the next run. */
    public function commitExpiredUndos(): int
    {
        $count = 0;
        foreach ($this->store->expiredUndos($this->now(), max(1, (int) $this->cfg('undo.batch', 200))) as $action) {
            $undoable = $this->undoables[$action['kind']] ?? null;
            if ($undoable === null || ! $this->store->claimUndo($action['actionId'], 'open', 'committing')) {
                continue;
            }
            try {
                $undoable->commit($action['actionId'], $action['threadId']);
            } catch (Throwable $e) {
                $this->report($e);
                $this->store->setUndoState($action['actionId'], 'open');

                continue;
            }
            $this->append($action['threadId'], ['type' => 'undo.committed', 'data' => ['actionId' => $action['actionId']]]);
            $this->store->setUndoState($action['actionId'], 'committed');
            $count++;
        }

        return $count;
    }

    /** @param  array<string, mixed>  $state */
    private function activeTurn(array $state): ?array
    {
        foreach (array_reverse($state['turns']) as $turn) {
            if ($turn['state'] !== 'settled') {
                return $turn;
            }
        }

        return null;
    }

    /**
     * Opens a turn in the log. The caller holds the thread, and dispatches what this
     * returns once it no longer does.
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private function openTurn(string $threadId, string $messageId, array $parts): TurnInput
    {
        $turnId = 'u_'.bin2hex(random_bytes(8));
        $this->append($threadId, ['type' => 'turn.started', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'messageId' => $messageId]]);

        return new TurnInput($threadId, $turnId, 'message', $messageId, $parts);
    }

    private function dispatch(TurnInput $input): void
    {
        $ticket = 'run:'.bin2hex(random_bytes(16));
        // This scans other threads too. Never acquire their rows while holding
        // the dispatch thread's lock (in particular on MySQL).
        if ($this->store instanceof ExecutionTickets) {
            try {
                $this->store->expireExecutions($this->now());
            } catch (Throwable $error) {
                // Collection is best effort. Ticket admission still enforces
                // expiry independently, even if the host's reporter fails.
                try {
                    $this->report($error);
                } catch (Throwable) {
                }
            }
        }
        $issued = $this->locked($input->threadId, function () use ($ticket, $input): bool {
            if (! $this->acceptsTurnEvents($input->threadId, $input->turnId)) {
                return false;
            }
            if ($this->store instanceof ExecutionTickets) {
                $this->store->issueExecution($ticket, $input->threadId, $input->turnId, $this->now() + max(1, (int) $this->cfg('queue.ticket_ttl_ms', 86400000)));
            } else {
                $this->store->index($ticket, $input->threadId, 'run', 'waiting');
            }

            return true;
        });
        if (! $issued) {
            return;
        }
        $job = new RunTurn($input->toArray(), $ticket);
        if ($this->cfg('queue.connection') !== null) {
            $job->onConnection($this->cfg('queue.connection'));
        }
        if ($this->cfg('queue.name') !== null) {
            $job->onQueue($this->cfg('queue.name'));
        }
        $this->app->make(Dispatcher::class)->dispatch($job);
    }

    /**
     * Runs one turn on the backend, appending each event it yields after the
     * contract's checks. Called by the RunTurn job, whose ticket lets it run once
     * however often the queue delivers it.
     */
    public function runTurn(TurnInput $input, ?string $ticket = null): void
    {
        $threadId = $input->threadId;
        $turnId = $input->turnId;
        $cancelled = false;
        $state = $this->locked($threadId, function () use ($input, $threadId, $turnId, $ticket, &$cancelled): ?array {
            if ($ticket === null) {
                // Pre-upgrade resume jobs have no once-only identity. Never guess a new one.
                if ($this->acceptsTurnEvents($threadId, $turnId)) {
                    $this->append($threadId, ['type' => 'x-fancy-chat.refused', 'turnId' => $turnId, 'data' => ['type' => 'run', 'error' => 'queue.ticket-missing']]);
                }

                return null;
            }
            $taken = $this->store instanceof ExecutionTickets
                ? $this->store->takeExecution($ticket, $threadId, $turnId, $this->now())
                : $this->store->claim($ticket, 'waiting', 'taken');
            if (! $taken) {
                return null;
            }
            $state = $this->snapshot($threadId);
            $turn = $this->findRecord($state, 'turns', 'turnId', $turnId);
            if ($turn === null || $this->backend === null) {
                return null;
            }
            if ($turn['state'] === 'cancelling') {
                // No start() can have happened for a ticket just claimed here.
                $this->settleCancelled($threadId, $turnId);
                $cancelled = true;
                return null;
            }
            if ($input->kind === 'message') {
                if ($turn['state'] !== 'pending') {
                    return null;
                }
                $this->append($threadId, ['type' => 'turn.transition', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'start']]);
                if ($input->messageId !== null) {
                    $this->append($threadId, ['type' => 'delivery.changed', 'turnId' => $turnId, 'data' => ['messageId' => $input->messageId, 'action' => 'deliver']]);
                }
            } elseif ($turn['state'] !== 'running') {
                return null;
            }

            return $state;
        });
        if ($state === null) {
            if ($cancelled) {
                $this->dequeueNext($threadId);
            }
            return;
        }

        // What this turn had decided before the run, so a park resumes only on a
        // decision made DURING it (queue-and-resume), never re-delivers an old one.
        $decidedBefore = $this->decidedIds($state, $turnId);
        $current = 'running';
        // How something else ended the turn while this run went on: a stop, or the reaper.
        $ended = null;
        $seen = $state['lastSeq'];
        try {
            foreach ($this->backend->start($input) as $raw) {
                $ended = $this->watchTurn($threadId, $turnId, $seen, $current) ?? $ended;
                if ($ended === 'reap') {
                    break;
                }
                if ($ended !== null) {
                    // It was told to stop and does so in its own time. Nothing it still says counts.
                    continue;
                }
                $this->appendFromBackend($threadId, $turnId, $raw, $current);
                if ($current === 'settled') {
                    break;
                }
            }
            $ended = $this->watchTurn($threadId, $turnId, $seen, $current) ?? $ended;
            if ($current === 'running') {
                $this->appendRunning($threadId, $turnId, ['type' => 'turn.settled', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'finish']]);
                $current = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId)['state'] ?? 'settled';
            }
        } catch (Throwable $e) {
            // The exception text may carry anything the provider said; it is logged, never stored.
            $this->report($e);
            $ended = $this->watchTurn($threadId, $turnId, $seen, $current) ?? $ended;
            if ($current === 'running') {
                $this->appendRunning($threadId, $turnId, ['type' => 'turn.settled', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'fail', 'reason' => 'backend.error']]);
                $current = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId)['state'] ?? 'settled';
            }
        }

        if ($current === 'cancelling') {
            // A stop the backend did not confirm: the run has ended now, so the turn has too.
            $this->settleCancelled($threadId, $turnId);
            $current = 'settled';
        }

        // A turn that ended without parking never publishes what it held: there is no
        // run left to resume, so an approval of it could only mislead.
        foreach ($ended === null ? $this->heldHitl[$turnId] ?? [] : [] as $held) {
            $this->append($threadId, ['type' => 'x-fancy-chat.refused', 'turnId' => $turnId, 'data' => ['type' => $held['type'], 'error' => $held['type'] === 'approval.requested' ? 'approval.unparked' : 'question.unparked']]);
        }
        unset($this->heldHitl[$turnId], $this->agentMessages[$threadId]);

        if ($current === 'awaiting-human') {
            // Queue-and-resume: a decision recorded while the turn was still running
            // (on an approval the host appended itself) resumes it now that it parked.
            $this->resumeParkedIfDecided($threadId, $turnId, $decidedBefore);
        }
        if ($current === 'settled') {
            $this->dequeueNext($threadId);
            // After the settle is in the log and announced, and after the next queued
            // turn is on its way: quick replies can never delay either.
            $this->offerSuggestions($threadId, $turnId);
        }
    }

    /**
     * What others appended about this turn since the run last looked: a stop moves
     * `$current` to `cancelling`, an end to `settled`.
     *
     * @return string|null the action that ended the turn, when something else ended it
     */
    private function watchTurn(string $threadId, string $turnId, int &$seen, string &$current): ?string
    {
        while ($current !== 'settled' && ($page = $this->store->after($threadId, $seen, 1000)) !== []) {
            foreach ($page as $event) {
                $seen = $event['seq'];
                $action = $event['data']['action'] ?? null;
                if (($event['data']['turnId'] ?? null) !== $turnId || ! is_string($action)) {
                    continue;
                }
                if ($event['type'] === 'turn.transition' && $action === 'cancel' && Machines::turn($current, $action)['ok']) {
                    $current = 'cancelling';
                } elseif ($event['type'] === 'turn.transition' && $action === 'resume' && $current === 'awaiting-human') {
                    // Another run has the turn from here on.
                    $current = 'resumed';
                } elseif ($event['type'] === 'turn.settled' && Machines::turn($current, $action)['ok']) {
                    $current = 'settled';

                    return $action;
                }
            }
        }

        return null;
    }

    private function settleIfOpen(string $threadId, string $turnId, string $action): void
    {
        $this->locked($threadId, function () use ($threadId, $turnId, $action): void {
            if (! $this->turnIsSettled($threadId, $turnId)) {
                $this->append($threadId, ['type' => 'turn.settled', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => $action]]);
            }
        });
    }

    /** Settles a turn that was being stopped, by how the person asked. */
    private function settleCancelled(string $threadId, string $turnId): void
    {
        $this->locked($threadId, function () use ($threadId, $turnId): void {
            $this->withdrawApprovals($threadId, $turnId, $this->snapshot($threadId));
            $this->settleIfOpen($threadId, $turnId, $this->store->claim('cancel:'.$turnId, 'interrupt', 'done') ? 'interrupted' : 'cancelled');
        });
    }

    // ---------------------------------------------------------- quick replies

    /**
     * Queues quick-reply generation for a turn that just settled `completed`, when
     * the host enabled it and the backend can suggest. Never throws.
     */
    private function offerSuggestions(string $threadId, string $turnId): void
    {
        if ($this->cfg('suggestions.enabled', false) !== true || ! $this->backend instanceof SuggestsReplies) {
            return;
        }
        try {
            if ($this->suggestionTarget($this->snapshot($threadId), $turnId) === null) {
                return;
            }
            $job = new GenerateSuggestions($threadId, $turnId);
            if ($this->cfg('queue.connection') !== null) {
                $job->onConnection($this->cfg('queue.connection'));
            }
            if ($this->cfg('queue.name') !== null) {
                $job->onQueue($this->cfg('queue.name'));
            }
            $this->app->make(Dispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    /**
     * Generates and appends quick replies for one settled turn (the
     * GenerateSuggestions job). Off unless `fancy-chat.suggestions.enabled` and the
     * backend's mode is listed in `fancy-chat.suggestions.modes`. Only the newest
     * turn, settled `completed`, gets them. The generator's ONLY inputs are the
     * user's message that started the turn and the agent's last reply in it.
     *
     * Never throws and never touches the turn: an error is logged through the
     * host's exception handler and nothing is appended.
     */
    public function generateSuggestions(string $threadId, string $turnId): void
    {
        try {
            $backend = $this->backend;
            if ($this->cfg('suggestions.enabled', false) !== true || ! $backend instanceof SuggestsReplies) {
                return;
            }
            $mode = $backend->replyMode($threadId);
            $modes = $this->cfg('suggestions.modes', []);
            if (! is_string($mode) || ! is_array($modes) || ! in_array($mode, $modes, true)) {
                return;
            }
            $target = $this->suggestionTarget($this->snapshot($threadId), $turnId);
            if ($target === null) {
                return;
            }
            $maxInput = max(0, (int) $this->cfg('suggestions.max_input_chars', 4000));
            $maxCount = max(0, (int) $this->cfg('suggestions.max_count', 3));
            $maxChars = max(0, (int) $this->cfg('suggestions.max_chars', 80));
            if ($maxCount === 0) {
                return;
            }
            $raw = $backend->suggestReplies(new SuggestionRequest(
                $threadId,
                $turnId,
                $mode,
                mb_substr($target['user'], 0, $maxInput, 'UTF-8'),
                mb_substr($target['agent'], 0, $maxInput, 'UTF-8'),
                $maxCount,
                $maxChars,
            ));
            $items = Suggestions::sanitize($raw, ['maxCount' => $maxCount, 'maxChars' => $maxChars], $this->refusedPhrases());
            // Generation takes time: a turn that started meanwhile makes these stale.
            if ($items === [] || $this->suggestionTarget($this->snapshot($threadId), $turnId) === null) {
                return;
            }
            $this->append($threadId, ['type' => 'suggestions.updated', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'items' => $items]]);
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    /**
     * The two inputs for a turn, or null when it gets no quick replies: it must be the
     * newest turn, settled `completed`, with a human message that started it and an
     * agent reply in it, each with some text.
     *
     * @param  array<string, mixed>  $state
     * @return array{user: string, agent: string}|null
     */
    private function suggestionTarget(array $state, string $turnId): ?array
    {
        $turns = $state['turns'];
        $last = $turns === [] ? null : $turns[count($turns) - 1];
        // An outcome exists only once a turn settled, so `completed` is the whole check.
        if ($last === null || $last['turnId'] !== $turnId || $last['outcome'] !== 'completed') {
            return null;
        }
        $user = null;
        $agent = null;
        foreach ($state['messages'] as $m) {
            if ($m['retracted'] || $m['superseded']) {
                continue;
            }
            if ($m['id'] === $last['messageId'] && ($m['author']['kind'] ?? null) === 'human') {
                $user = self::textOf($m['parts']);
            } elseif ($m['turnId'] === $turnId && ($m['author']['kind'] ?? null) === 'agent') {
                $agent = self::textOf($m['parts']);
            }
        }

        return is_string($user) && trim($user) !== '' && is_string($agent) && trim($agent) !== '' ? ['user' => $user, 'agent' => $agent] : null;
    }

    /** @param  list<array<string, mixed>>  $parts */
    private static function textOf(array $parts): string
    {
        $texts = [];
        foreach ($parts as $part) {
            if (($part['kind'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                $texts[] = $part['text'];
            }
        }

        return implode("\n\n", $texts);
    }

    /**
     * Phrases a suggestion may never be: every typed-approval phrase, the English
     * set and any the host configured in any locale, whether or not typed approval
     * is on, so a pick can never read as a decision.
     *
     * @return list<string>
     */
    private function refusedPhrases(): array
    {
        $out = [...TypedApproval::ENGLISH['approve'], ...TypedApproval::ENGLISH['reject']];
        $phrases = $this->cfg('typed_approval.phrases', []);
        foreach (is_array($phrases) ? $phrases : [] as $lists) {
            foreach (is_array($lists) ? $lists : [] as $list) {
                foreach (is_array($list) ? $list : [] as $phrase) {
                    if (is_string($phrase)) {
                        $out[] = $phrase;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string> the approval and question ids of the turn a human has decided or answered
     */
    private function decidedIds(array $state, string $turnId): array
    {
        $ids = [];
        foreach ($state['approvals'] as $a) {
            if (($a['turnId'] ?? null) === $turnId && in_array($a['state'], self::DECIDED_APPROVAL, true)) {
                $ids[] = $a['approvalId'];
            }
        }
        foreach ($state['questions'] as $q) {
            if (($q['turnId'] ?? null) === $turnId && $q['state'] === 'answered') {
                $ids[] = $q['questionId'];
            }
        }

        return $ids;
    }

    /** @param  list<string>  $decidedBefore */
    private function resumeParkedIfDecided(string $threadId, string $turnId, array $decidedBefore): void
    {
        $state = $this->snapshot($threadId);
        // Nothing new decided during the run: the turn waits for a human, whatever
        // was decided before (a backend that parks again must not loop on old decisions).
        if (array_diff($this->decidedIds($state, $turnId), $decidedBefore) === []) {
            return;
        }
        $approval = null;
        foreach ($state['approvals'] as $a) {
            if (($a['turnId'] ?? null) === $turnId && in_array($a['state'], self::DECIDED_APPROVAL, true)) {
                $approval = $a;
            }
        }
        $question = null;
        foreach ($state['questions'] as $q) {
            if (($q['turnId'] ?? null) === $turnId && $q['state'] === 'answered') {
                $question = $q;
            }
        }
        // Only a decision that exists: a turn parked on nothing decided waits for a human.
        if ($approval !== null || $question !== null) {
            $this->resumeIfReady($threadId, $turnId, $approval, $question);
        }
    }

    /** @param  mixed  $raw */
    private function appendFromBackend(string $threadId, string $turnId, mixed $raw, string &$current): void
    {
        $refuse = function (string $error, mixed $type = null) use ($threadId, $turnId): void {
            $this->appendRunning($threadId, $turnId, ['type' => 'x-fancy-chat.refused', 'turnId' => $turnId, 'data' => ['type' => is_string($type) ? $type : null, 'error' => $error]]);
        };
        if (! is_array($raw)) {
            $refuse('backend.shape');

            return;
        }
        $type = $raw['type'] ?? null;
        if (! Envelope::isEventType($type) || in_array($type, self::BACKEND_FORBIDDEN, true) || str_starts_with($type, 'x-fancy-chat.')) {
            $refuse('backend.type', $type);

            return;
        }
        $actor = $raw['actor'] ?? ['kind' => 'agent', 'id' => (string) $this->cfg('agent.id', 'agent')];
        if (! is_array($actor) || ($actor['kind'] ?? null) !== 'agent' || ! is_string($actor['id'] ?? null)) {
            $refuse('backend.actor', $type);

            return;
        }
        $data = Json::isObject($raw['data'] ?? []) ? ($raw['data'] ?? []) : null;
        if ($data === null) {
            $refuse('event.data', $type);

            return;
        }

        $error = null;
        switch ($type) {
            case 'turn.transition':
            case 'turn.settled':
                $action = is_string($data['action'] ?? null) ? $data['action'] : '';
                $next = Machines::isSettlingTurnAction($action) === ($type === 'turn.settled') ? Machines::turn($current, $action) : ['ok' => false];
                if (! $next['ok']) {
                    $error = 'turn.illegal';
                    break;
                }
                $data['turnId'] = $turnId;
                break;
            case 'message.created':
                $message = $data['message'] ?? null;
                $v = Json::isObject($message) ? Parts::validateList($message['parts'] ?? [], 'agent', $this->partLimits()) : ['ok' => false, 'error' => 'message.shape'];
                $error = $v['ok'] ? null : $v['error'];
                if ($v['ok'] && ! self::isAgentMessage($message)) {
                    $error = 'message.author';
                }
                break;
            case 'message.updated':
                $v = Parts::validateList($data['parts'] ?? null, 'agent', $this->partLimits());
                $error = $v['ok'] ? null : $v['error'];
                break;
            case 'part.started':
                $v = Parts::validate($data['part'] ?? null, 'agent', $this->partLimits());
                $error = $v['ok'] ? null : $v['error'];
                break;
            case 'part.delta':
                if (array_key_exists('part', $data)) {
                    $v = Parts::validate($data['part'], 'agent', $this->partLimits());
                    $error = $v['ok'] ? null : $v['error'];
                }
                break;
            case 'plan.updated':
                // A held step releases only through its approval: refused BEFORE it is appended.
                if (! Json::isList($data['steps'] ?? null)) {
                    $error = 'plan.steps';
                    break;
                }
                $state = $this->snapshot($threadId);
                $runId = is_string($raw['runId'] ?? null) ? $raw['runId'] : '_';
                $previous = $this->findRecord($state, 'plans', 'runId', $runId)['steps'] ?? [];
                $check = Plan::check($previous, $data['steps'], $state['approvals']);
                $error = $check['ok'] ? null : $check['error'];
                break;
            case 'tool.result':
                // A tool's output is bounded HERE, by characters, so a tool that
                // returns megabytes cannot flood every client. A cut output is
                // marked truncated; the host's outputRef points at the rest.
                if (array_key_exists('output', $data) && ! is_string($data['output'])) {
                    unset($data['output']);
                }
                if (is_string($data['output'] ?? null)) {
                    $max = max(0, (int) $this->cfg('limits.tool_output_chars', 16384));
                    if (mb_strlen($data['output']) > $max) {
                        $data['output'] = mb_substr($data['output'], 0, $max);
                        $data['truncated'] = true;
                    }
                }
                break;
            // approval.requested and question.asked: checked in appendAs, on every path.
        }
        if ($error === null && in_array($type, ['message.updated', 'message.retracted', 'part.started', 'part.delta', 'part.completed'], true)
            && ! $this->mayEditMessage($threadId, $data['messageId'] ?? null)) {
            $error = 'message.author';
        }
        if ($error !== null) {
            $refuse($error, $type);

            return;
        }

        $eventActor = ['kind' => 'agent', 'id' => $actor['id']];
        $label = $actor['label'] ?? null;
        if (is_string($label) && $label !== '') {
            $eventActor['label'] = $label;
        }
        $event = ['type' => $type, 'actor' => $eventActor, 'turnId' => $turnId, 'data' => $data];
        foreach (['runId', 'parentRunId', 'rootRunId'] as $key) {
            if (array_key_exists($key, $raw)) {
                $event[$key] = $raw[$key];
            }
        }
        if ($type === 'approval.requested' || $type === 'question.asked') {
            // Held, not published: see $heldHitl. Published with the park.
            $this->heldHitl[$turnId][] = $event;

            return;
        }
        try {
            if ($type === 'turn.transition' && ($data['action'] ?? null) === 'park') {
                $stored = $this->publishHeld($threadId, $turnId, $event);
            } else {
                $stored = $this->appendRunning($threadId, $turnId, $event, 'agent');
            }
            if ($stored === null) {
                $current = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId)['state'] ?? 'settled';

                return;
            }
        } catch (ChatException $e) {
            $refuse($e->error, $type);

            return;
        }
        if ($type === 'turn.transition' || $type === 'turn.settled') {
            $current = Machines::turn($current, $data['action'])['to'] ?? $current;
        }
    }

    /**
     * Whether a backend's message is an agent's own: no other author, not the
     * user's role, not queued for delivery and not replacing another message.
     *
     * @param  array<string, mixed>  $message
     */
    private static function isAgentMessage(array $message): bool
    {
        $author = $message['author'] ?? null;

        return ($author === null || (is_array($author) && ($author['kind'] ?? null) === 'agent'))
            && ($message['role'] ?? null) !== 'user'
            && ($message['delivery'] ?? null) !== 'queued'
            && ($message['supersedes'] ?? null) === null;
    }

    /** A backend may change any message but a person's. An unknown one is the projection's to refuse. */
    private function mayEditMessage(string $threadId, mixed $messageId): bool
    {
        if (! is_string($messageId) || isset($this->agentMessages[$threadId][$messageId])) {
            return true;
        }
        $message = $this->findRecord($this->snapshot($threadId), 'messages', 'id', $messageId);
        if (($message['author']['kind'] ?? null) === 'human') {
            return false;
        }
        if ($message !== null) {
            $this->agentMessages[$threadId][$messageId] = true;
        }

        return true;
    }

    /** Prepare outside the lock; publish the complete batch and park atomically. */
    private function publishHeld(string $threadId, string $turnId, array $park): ?array
    {
        $held = $this->heldHitl[$turnId] ?? [];
        unset($this->heldHitl[$turnId]);
        if ($held !== []) {
            $ids = array_map(fn (array $e): string => (string) ($e['type'] === 'approval.requested' ? ($e['data']['approval']['approvalId'] ?? '') : ($e['data']['question']['questionId'] ?? '')), $held);
            $this->app->make('events')->dispatch(new ChatTurnParking($threadId, $turnId, $ids));
        }
        $prepared = [];
        foreach ($held as $event) {
            try {
                $prepared[] = $this->prepareEvent($threadId, $event, 'agent');
            } catch (ChatException $e) {
                $prepared[] = $this->prepareEvent($threadId, ['type' => 'x-fancy-chat.refused', 'turnId' => $turnId, 'data' => ['type' => $event['type'], 'error' => $e->error]], 'server');
            }
        }
        $park = $this->prepareEvent($threadId, $park, 'agent');

        return $this->locked($threadId, function () use ($threadId, $turnId, $prepared, $park): ?array {
            $turn = $this->findRecord($this->snapshot($threadId), 'turns', 'turnId', $turnId);
            if (($turn['state'] ?? null) !== 'running') {
                return null;
            }
            foreach ($prepared as $event) {
                try {
                    $this->appendPrepared($threadId, $event);
                } catch (ChatException $e) {
                    $this->append($threadId, ['type' => 'x-fancy-chat.refused', 'turnId' => $turnId, 'data' => ['type' => $event['type'], 'error' => $e->error]]);
                }
            }

            return $this->appendPrepared($threadId, $park);
        });
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    private function approvalRecord(mixed $a, ?string $turnId, mixed $runId, string $origin, string $threadId): array
    {
        if (! Json::isObject($a) || ! is_string($a['approvalId'] ?? null) || $a['approvalId'] === '' || ! is_string($a['title'] ?? null) || ! Json::isList($a['options'] ?? null) || $a['options'] === []) {
            return [null, 'approval.record'];
        }
        foreach ($a['options'] as $option) {
            if (! Json::isObject($option) || ! is_string($option['id'] ?? null) || ! is_string($option['label'] ?? null) || Machines::optionTone((string) ($option['kind'] ?? ''))['decision'] === null) {
                return [null, 'approval.record'];
            }
        }
        // One id, one meaning: a decision names an option by its id alone.
        $optionIds = array_column($a['options'], 'id');
        if (count(array_unique($optionIds)) !== count($optionIds)) {
            return [null, 'approval.record'];
        }
        if (($a['expiresAt'] ?? null) !== null && self::timestampMs($a['expiresAt']) === null) {
            return [null, 'approval.record'];
        }
        if ($this->store->locate($a['approvalId']) !== null) {
            return [null, 'approval.duplicate'];
        }
        if ($turnId !== null && ! $this->locked($threadId, fn (): bool => $this->acceptsTurnEvents($threadId, $turnId))) {
            throw new ChatException('approval.state', 409);
        }
        $write = is_string($a['stagedWrite'] ?? null) ? ($this->stagedWrites[$a['stagedWrite']] ?? null) : null;
        if ($write !== null) {
            $preview = $write->preview(Json::isObject($a['proposal'] ?? null) ? $a['proposal'] : []);
            $v = Parts::validateList($preview, 'server', $this->partLimits());
        } else {
            $preview = $a['preview'] ?? [];
            $v = Parts::validateList($preview, $origin, $this->partLimits());
        }
        if (! $v['ok']) {
            return [null, $v['error']];
        }

        return [array_merge($a, [
            'summary' => is_string($a['summary'] ?? null) ? $a['summary'] : '',
            'preview' => $preview,
            'turnId' => $turnId,
            'runId' => is_string($runId) ? $runId : ($a['runId'] ?? null),
            'state' => 'pending',
        ]), null];
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    private function questionRecord(mixed $q, ?string $turnId): array
    {
        if (! Json::isObject($q) || ! is_string($q['questionId'] ?? null) || $q['questionId'] === '' || ! is_string($q['prompt'] ?? null) || ! Json::isList($q['fields'] ?? null)) {
            return [null, 'question.record'];
        }
        foreach ($q['fields'] as $field) {
            if (! Json::isObject($field) || ! is_string($field['id'] ?? null) || ! in_array($field['type'] ?? null, ['single', 'multi', 'text'], true) || ! is_bool($field['required'] ?? null)) {
                return [null, 'question.record'];
            }
        }
        if ($this->store->locate($q['questionId']) !== null) {
            return [null, 'question.duplicate'];
        }

        return [array_merge($q, ['allowNote' => ($q['allowNote'] ?? false) === true, 'turnId' => $turnId, 'state' => 'open']), null];
    }

    /**
     * Drops every queued message that must never reach the agent: its author
     * replaced it, it was retracted, or its own turn ended before it began.
     */
    private function dropWithdrawn(string $threadId): void
    {
        $state = $this->snapshot($threadId);
        foreach ($state['messages'] as $m) {
            $turn = is_string($m['turnId'] ?? null) ? $this->findRecord($state, 'turns', 'turnId', $m['turnId']) : null;
            if ($m['delivery'] === 'queued' && ($m['superseded'] || $m['retracted'] || ($turn['state'] ?? null) === 'settled')) {
                $this->append($threadId, ['type' => 'delivery.changed', 'data' => ['messageId' => $m['id'], 'action' => 'drop']]);
            }
        }
    }

    private function dequeueNext(string $threadId): void
    {
        $input = $this->locked($threadId, function () use ($threadId): ?TurnInput {
            $this->dropWithdrawn($threadId);
            $state = $this->snapshot($threadId);
            if ($this->activeTurn($state) === null) {
                foreach ($state['messages'] as $message) {
                    if ($message['delivery'] === 'queued') {
                        return $this->openTurn($threadId, $message['id'], $message['parts']);
                    }
                }
            }

            return null;
        });
        if ($input !== null) {
            $this->dispatch($input);
        }
    }

    /**
     * Records a human decision on an approval, applies its staged write (only
     * for approve or edit, and only once the decision record exists), then
     * resumes the parked turn when nothing else in it is waiting.
     *
     * @param  array<string, mixed>  $body  optionId, note?, edited?
     * @return array{approval: array<string, mixed>, seq: int}
     */
    public function decide(Request $request, string $approvalId, array $body): array
    {
        $actor = $this->resolveActor($request);
        $this->requireHuman($actor);
        $threadId = $this->store->locate($approvalId) ?? throw new ChatException('approval.unknown', 404);
        $this->authorize($request, $threadId, 'decide');
        try {
            [$record, $decision] = $this->locked($threadId, function () use ($threadId, $approvalId, $body, $actor): array {
                $state = $this->snapshot($threadId);
                $record = $this->findRecord($state, 'approvals', 'approvalId', $approvalId) ?? throw new ChatException('approval.unknown', 404);
                $turn = is_string($record['turnId'] ?? null) ? $this->findRecord($state, 'turns', 'turnId', $record['turnId']) : null;
                // `stalled`: the reaper ended the turn. Older versions left its approvals pending.
                if ($record['state'] !== 'pending' || (is_string($record['turnId'] ?? null) && ($turn === null || in_array($turn['state'], ['settled', 'cancelling'], true)))) {
                    throw new ChatException('approval.state', 409);
                }
                if ($this->isPastDeadline($record)) {
                    throw new ChatException('approval.expired', 409);
                }
                $matches = array_values(array_filter($record['options'], fn (array $o): bool => ($o['id'] ?? null) === ($body['optionId'] ?? null)));
                $option = count($matches) === 1 ? $matches[0] : null;
                $decision = $option === null ? null : Machines::optionTone((string) $option['kind'])['decision'];
                if ($decision === null) {
                    throw new ChatException('approval.option', 422);
                }
                if (! $this->store->claim($approvalId, 'pending', 'deciding')) {
                    throw new ChatException('approval.in-flight', 409);
                }

                try {
                    $this->append($threadId, ['type' => 'approval.decided', 'actor' => $actor, 'turnId' => $record['turnId'] ?? null, 'data' => [
                        'approvalId' => $approvalId,
                        'decision' => $decision,
                        'decidedBy' => $actor,
                        'optionId' => $option['id'],
                        'note' => is_string($body['note'] ?? null) ? $body['note'] : null,
                    ]]);
                } catch (Throwable $e) {
                    $this->store->setHitlState($approvalId, 'pending');

                    throw $e;
                }
                return [$record, $decision];
            });
        } catch (ChatException $e) {
            if ($e->error === 'approval.expired') {
                $this->expireApprovals($threadId);
            }
            throw $e;
        }
        $writeName = $record['stagedWrite'] ?? null;
        if ($decision !== 'reject' && is_string($writeName)) {
            $this->applyStagedWriteOnce($threadId, $approvalId, $body['edited'] ?? null, true);
        }
        $final = $this->findRecord($this->snapshot($threadId), 'approvals', 'approvalId', $approvalId);
        $this->store->setHitlState($approvalId, (string) $final['state']);
        $this->resumeIfReady($threadId, $record['turnId'] ?? null, $final, null);

        return ['approval' => $final, 'seq' => $this->store->lastSeq($threadId)];
    }

    private static function timestampMs(mixed $value): ?int
    {
        if (! Envelope::isTimestamp($value)) {
            return null;
        }
        try {
            return (int) (new DateTimeImmutable($value))->format('Uv');
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  array<string, mixed>  $approval */
    private function isPastDeadline(array $approval): bool
    {
        $deadline = self::timestampMs($approval['expiresAt'] ?? null);

        return $deadline !== null && $this->now() >= $deadline;
    }

    /**
     * Expires the thread's pending approvals whose `expiresAt` has passed. A turn
     * parked on one cannot go on, so it ends (failed, `approval.expired`), its other
     * approvals are withdrawn, and the next queued message starts.
     *
     * @return int turns ended
     */
    private function expireApprovals(string $threadId): int
    {
        $count = $this->locked($threadId, fn (): int => $this->expireApprovalsLocked($threadId));
        if ($count > 0) {
            $this->dequeueNext($threadId);
        }

        return $count;
    }

    private function expireApprovalsLocked(string $threadId): int
    {
        foreach ($this->snapshot($threadId)['approvals'] as $a) {
            if ($a['state'] === 'pending' && $this->isPastDeadline($a) && $this->store->claim($a['approvalId'], 'pending', 'expired')) {
                $this->append($threadId, ['type' => 'approval.withdrawn', 'turnId' => $a['turnId'] ?? null, 'data' => ['approvalId' => $a['approvalId'], 'expired' => true]]);
            }
        }
        $count = 0;
        $state = $this->snapshot($threadId);
        foreach ($state['turns'] as $turn) {
            $approvals = array_filter($state['approvals'], fn (array $a): bool => ($a['turnId'] ?? null) === $turn['turnId']);
            if ($turn['state'] !== 'awaiting-human' || ! in_array('expired', array_column($approvals, 'state'), true)) {
                continue;
            }
            $this->withdrawApprovals($threadId, $turn['turnId'], $state);
            $this->append($threadId, ['type' => 'turn.settled', 'turnId' => $turn['turnId'], 'data' => ['turnId' => $turn['turnId'], 'action' => 'reap', 'reason' => 'approval.expired']]);
            $count++;
        }
        return $count;
    }

    /** @param  array<string, mixed>  $state */
    private function withdrawApprovals(string $threadId, string $turnId, array $state): void
    {
        foreach ($state['approvals'] as $a) {
            if (($a['turnId'] ?? null) === $turnId && $a['state'] === 'pending' && $this->store->claim($a['approvalId'], 'pending', 'withdrawn')) {
                $this->append($threadId, ['type' => 'approval.withdrawn', 'turnId' => $turnId, 'data' => ['approvalId' => $a['approvalId']]]);
            }
        }
        // The v1 wire contract has no question-withdrawn event. Retire its
        // actionable index; a human may still record an answer without a resume.
        foreach ($state['questions'] as $question) {
            if (($question['turnId'] ?? null) === $turnId && $question['state'] === 'open') {
                $this->store->claim($question['questionId'], 'open', 'withdrawn');
            }
        }
    }

    /**
     * Runs an approval's staged write. Refuses unless the projection holds a
     * human decision (approved or edited) for it: `apply` never runs on a
     * proposal alone.
     */
    public function applyStagedWrite(string $threadId, string $approvalId, mixed $edited = null): void
    {
        $final = $this->applyStagedWriteOnce($threadId, $approvalId, $edited);
        $this->resumeIfReady($threadId, $final['turnId'] ?? null, $final, null);
    }

    /** Applies once; the caller owns the single resume for this completion. */
    private function applyStagedWriteOnce(string $threadId, string $approvalId, mixed $edited, bool $failUnregistered = false): array
    {
        [$record, $write] = $this->locked($threadId, function () use ($threadId, $approvalId, $failUnregistered): array {
            $record = $this->findRecord($this->snapshot($threadId), 'approvals', 'approvalId', $approvalId);
            if ($record === null || ! in_array($record['state'], ['approved', 'edited'], true) || ! Hitl::canDecide($record['decidedBy'] ?? null)) {
                throw new ChatException('approval.undecided', 409);
            }
            if (is_string($record['turnId'] ?? null) && ! $this->acceptsTurnEvents($threadId, $record['turnId'])) {
                throw new ChatException('approval.state', 409);
            }
            $write = $this->stagedWrites[$record['stagedWrite'] ?? ''] ?? null;
            if ($write === null && ! $failUnregistered) {
                throw new ChatException('approval.staged-write', 409);
            }
            // A public host application can race the decider's application too.
            // Keep callbacks outside the lock, but atomically reserve this one.
            foreach (['deciding', 'approved', 'edited', 'pending'] as $from) {
                if ($this->store->claim($approvalId, $from, 'applying')) {
                    return [$record, $write];
                }
            }
            throw new ChatException('approval.in-flight', 409);
        });
        try {
            $result = $write === null ? ['ok' => false, 'error' => 'apply.unregistered']
                : $write->apply($record, (string) $record['decision'], $edited);
        } catch (Throwable $e) {
            $this->report($e);
            $result = ['ok' => false, 'error' => 'apply.exception'];
        }
        $data = ['approvalId' => $approvalId, 'ok' => ($result['ok'] ?? false) === true];
        if (! $data['ok']) {
            $data['error'] = is_string($result['error'] ?? null) ? $result['error'] : 'apply.failed';
        }
        $this->append($threadId, ['type' => 'approval.applied', 'turnId' => $record['turnId'] ?? null, 'data' => $data]);
        $expected = Machines::approval($record['state'], $data['ok'] ? 'apply' : 'apply-fail')['to'] ?? null;
        $final = $this->findRecord($this->snapshot($threadId), 'approvals', 'approvalId', $approvalId);
        if (! is_string($expected) || ($final['state'] ?? null) !== $expected) {
            // An uncertain publication must not reopen the application claim.
            throw new ChatException('approval.state', 409);
        }
        $this->store->setHitlState($approvalId, $expected);
        return $final;
    }

    /**
     * A human answers a question. The answer must be complete; the actor comes
     * only from the host resolver.
     *
     * @param  array<string, mixed>  $body  values, notes?
     * @return array{question: array<string, mixed>, seq: int}
     */
    public function answer(Request $request, string $questionId, array $body): array
    {
        $actor = $this->resolveActor($request);
        $this->requireHuman($actor);
        $threadId = $this->store->locate($questionId) ?? throw new ChatException('question.unknown', 404);
        $this->authorize($request, $threadId, 'decide');
        [$record, $final] = $this->locked($threadId, function () use ($threadId, $questionId, $body, $actor): array {
            $record = $this->findRecord($this->snapshot($threadId), 'questions', 'questionId', $questionId) ?? throw new ChatException('question.unknown', 404);
            if ($record['state'] !== 'open') {
                throw new ChatException('question.state', 409);
            }
            $ended = is_string($record['turnId'] ?? null) && ! $this->acceptsTurnEvents($threadId, $record['turnId']);
            $draft = ['values' => Json::isObject($body['values'] ?? null) ? $body['values'] : [], 'notes' => Json::isObject($body['notes'] ?? null) ? $body['notes'] : []];
            $check = Hitl::canSubmitAnswer($record, $draft);
            if (! $check['ok']) {
                throw new ChatException($check['error'], 422);
            }
            $claimed = $this->store->claim($questionId, 'open', 'answering') ? 'open'
                : ($ended && $this->store->claim($questionId, 'withdrawn', 'answering') ? 'withdrawn' : null);
            if ($claimed === null) {
                throw new ChatException('question.in-flight', 409);
            }
            try {
                $this->append($threadId, ['type' => 'question.answered', 'actor' => $actor, 'turnId' => $record['turnId'] ?? null, 'data' => [
                    'questionId' => $questionId,
                    'answeredBy' => $actor,
                    'values' => $draft['values'],
                    'notes' => $draft['notes'],
                ]]);
            } catch (Throwable $e) {
                $this->store->setHitlState($questionId, $claimed);

                throw $e;
            }
            $this->store->setHitlState($questionId, 'answered');
            $final = $this->findRecord($this->snapshot($threadId), 'questions', 'questionId', $questionId);
            return [$record, $final];
        });
        $this->resumeIfReady($threadId, $record['turnId'] ?? null, null, $final);

        return ['question' => $final, 'seq' => $this->store->lastSeq($threadId)];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    private function findRecord(array $state, string $list, string $key, string $id): ?array
    {
        foreach ($state[$list] as $record) {
            if (($record[$key] ?? null) === $id) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $approval
     * @param  array<string, mixed>|null  $question
     */
    private function resumeIfReady(string $threadId, ?string $turnId, ?array $approval, ?array $question): void
    {
        if ($turnId === null) {
            return;
        }
        // One step: two people deciding the last two approvals at once resume the turn once.
        $input = $this->locked($threadId, fn (): ?TurnInput => $this->resumption($threadId, $turnId, $approval, $question));
        if ($input !== null) {
            $this->dispatch($input);
        }
    }

    /**
     * Moves a parked turn that waits for nobody any more back to running.
     *
     * @param  array<string, mixed>|null  $approval
     * @param  array<string, mixed>|null  $question
     */
    private function resumption(string $threadId, string $turnId, ?array $approval, ?array $question): ?TurnInput
    {
        $state = $this->snapshot($threadId);
        $turn = $this->findRecord($state, 'turns', 'turnId', $turnId);
        if ($turn === null || $turn['state'] !== 'awaiting-human') {
            return null;
        }
        foreach ($state['approvals'] as $a) {
            if (($a['turnId'] ?? null) === $turnId && (in_array($a['state'], ['pending', 'deciding', 'applying'], true) || $this->awaitsApplication($a))) {
                return null;
            }
        }
        foreach ($state['questions'] as $q) {
            if (($q['turnId'] ?? null) === $turnId && $q['state'] === 'open') {
                return null;
            }
        }
        $this->append($threadId, ['type' => 'turn.transition', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'resume']]);
        // Every approval of this turn a human decided, and every question answered, in
        // the order they were raised: a backend that parked on several needs them all.
        $approvals = array_values(array_filter($state['approvals'], fn (array $a): bool => ($a['turnId'] ?? null) === $turnId && in_array($a['state'], self::DECIDED_APPROVAL, true)));
        $questions = array_values(array_filter($state['questions'], fn (array $q): bool => ($q['turnId'] ?? null) === $turnId && $q['state'] === 'answered'));

        return new TurnInput($threadId, $turnId, 'resume', null, [], $approval, $question, $approvals, $questions);
    }

    /**
     * Stops or interrupts the thread's turn. A stop withdraws every approval
     * the turn has parked on.
     *
     * @param  array<string, mixed>  $body  mode: stop | interrupt
     */
    public function cancel(Request $request, string $threadId, array $body): string
    {
        $actor = $this->resolveActor($request);
        $this->authorize($request, $threadId, 'cancel');
        $this->requireHuman($actor);
        $mode = $body['mode'] ?? 'stop';
        if (! in_array($mode, ['stop', 'interrupt'], true)) {
            throw new ChatException('cancel.mode', 422);
        }
        $turn = $this->locked($threadId, function () use ($threadId, $actor, $mode): array|string {
            $state = $this->snapshot($threadId);
            if ($state['turns'] === []) {
                return CancelOutcome::NO_TURN;
            }
            $turn = $this->activeTurn($state);
            if ($turn === null) {
                return CancelOutcome::NOT_RUNNING;
            }
            $turnId = $turn['turnId'];
            $turn['idle'] = $this->turnHasNoRunningJob($threadId, $turn);
            if ($turn['state'] !== 'cancelling') {
                $this->store->index('cancel:'.$turnId, $threadId, 'cancel', $mode);
                $this->append($threadId, ['type' => 'turn.transition', 'turnId' => $turnId, 'actor' => $actor, 'data' => ['turnId' => $turnId, 'action' => 'cancel']]);
            }
            $this->withdrawApprovals($threadId, $turnId, $state);
            return $turn;
        });
        if (is_string($turn)) {
            return $turn;
        }
        $turnId = $turn['turnId'];
        $outcome = $this->cancelBackend($threadId, $turnId, $mode);
        // Even unsupported/throwing transports cannot leave an inactive turn actionable.
        if ($turn['idle'] || $outcome === CancelOutcome::OK) {
            $this->settleCancelled($threadId, $turnId);
        }
        if ($this->turnIsSettled($threadId, $turnId)) {
            $this->dequeueNext($threadId);
        }

        return $outcome;
    }

    private function turnHasNoRunningJob(string $threadId, array $turn): bool
    {
        return in_array($turn['state'], ['pending', 'awaiting-human'], true)
            || ($this->store instanceof PendingExecutions && $this->store->executionIsWaiting($threadId, $turn['turnId']));
    }

    private function cancelBackend(string $threadId, string $turnId, string $mode): string
    {
        try {
            $outcome = $this->backend === null || ($this->backend->capabilities()['cancel'] ?? false) !== true
                ? CancelOutcome::UNSUPPORTED
                : $this->backend->cancel($threadId, $turnId, $mode, (int) $this->cfg('cancel.confirm_wait_ms', 2000));
        } catch (Throwable $e) {
            $this->report($e);
            return CancelOutcome::UNCERTAIN;
        }
        return in_array($outcome, CancelOutcome::ALL, true) ? $outcome : CancelOutcome::UNCERTAIN;
    }

    private function awaitsApplication(array $approval): bool
    {
        return is_string($approval['stagedWrite'] ?? null) && in_array($approval['state'], ['approved', 'edited'], true);
    }

    /**
     * The author takes a queued message back.
     *
     * @return array{messageId: string, delivery: string, seq: int}
     */
    public function unsend(Request $request, string $threadId, string $messageId): array
    {
        $actor = $this->resolveActor($request);
        $this->authorize($request, $threadId, 'write');
        $this->requireHuman($actor);
        $message = $this->findRecord($this->snapshot($threadId), 'messages', 'id', $messageId) ?? throw new ChatException('message.unknown', 404);
        if (($message['author']['kind'] ?? null) !== $actor['kind'] || ($message['author']['id'] ?? null) !== $actor['id']) {
            throw new ChatException('message.author', 403);
        }
        if ($message['delivery'] !== 'queued') {
            throw new ChatException('delivery.illegal', 409);
        }
        $event = $this->append($threadId, ['type' => 'delivery.changed', 'actor' => $actor, 'data' => ['messageId' => $messageId, 'action' => 'unsend']]);

        return ['messageId' => $messageId, 'delivery' => 'unsent', 'seq' => $event['seq']];
    }

    /**
     * Settles every turn whose thread has been silent for reaper.timeout_ms, and
     * starts the next message queued behind it.
     * Parked turns are left alone unless reaper.include_parked is on, or an
     * approval they wait for has expired.
     */
    public function reap(): int
    {
        $this->commitExpiredUndos();
        $timeout = max(0, (int) $this->cfg('reaper.timeout_ms', 600000));
        $includeParked = (bool) $this->cfg('reaper.include_parked', false);
        $count = 0;
        if ($this->store instanceof ExecutionTickets) {
            $this->store->expireExecutions($this->now());
        }
        $cutoff = $this->now() - $timeout;
        foreach ($this->store->staleThreads($cutoff) as $threadId) {
            $ended = $this->locked($threadId, function () use ($threadId, $cutoff, $includeParked): int {
                $state = $this->snapshot($threadId);
                $latest = $this->store->after($threadId, max(0, $state['lastSeq'] - 1), 1)[0] ?? null;
                if ($latest !== null && (self::timestampMs($latest['at']) ?? PHP_INT_MAX) > $cutoff) {
                    return 0;
                }
                $ended = $this->expireApprovalsLocked($threadId);
                $state = $this->snapshot($threadId);
                foreach ($state['turns'] as $turn) {
                    if ($turn['state'] === 'settled') {
                        continue;
                    }
                    $lostApply = array_filter($state['approvals'], fn (array $a): bool => ($a['turnId'] ?? null) === $turn['turnId'] && $this->awaitsApplication($a)) !== [];
                    if ($turn['state'] === 'awaiting-human' && ! $includeParked && ! $lostApply) {
                        continue;
                    }
                    $this->withdrawApprovals($threadId, $turn['turnId'], $state);
                    $this->append($threadId, ['type' => 'turn.settled', 'turnId' => $turn['turnId'], 'data' => ['turnId' => $turn['turnId'], 'action' => 'reap']]);
                    $ended++;
                }

                return $ended;
            });
            $count += $ended;
            if ($ended > 0) {
                $this->dequeueNext($threadId);
            }
        }

        return $count;
    }
}
