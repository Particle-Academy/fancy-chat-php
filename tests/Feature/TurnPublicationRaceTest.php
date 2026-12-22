<?php

declare(strict_types=1);

use FancyChat\Backend\TurnInput;
use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;

it('discards a backend event when stop commits after its last watch read', function (string $action): void {
    chatApp(['fancy-chat.store' => 'database', 'fancy-chat.reaper.timeout_ms' => 1]);
    $armed = false;
    $fired = false;
    $reads = 0;
    $ended = null;
    bindHost()->backend(new ScriptedBackend(function () use (&$armed): iterable {
        $armed = true;
        yield ['type' => 'message.created', 'data' => ['message' => ['id' => 'late-message', 'role' => 'assistant', 'parts' => textMessage('after stop')['parts']]]];
    }));
    app('db')->listen(function ($query) use (&$armed, &$fired, &$ended, &$reads, $action): void {
        if (!$armed || $fired || !str_starts_with($query->sql, 'select') || !str_contains($query->sql, 'fancy_chat_events')) {
            return;
        }
        if (++$reads !== 2) {
            return;
        }
        // QueryExecuted fires after SQLite has returned the old watcher result.
        // Another request commits the terminal event before this worker appends.
        $fired = true;
        $armed = false;
        if ($action === 'stop') {
            $ended = http('POST', '/fancy-chat/threads/review-race/cancel', ['mode' => 'stop'], 'human:u_1');
        } else {
            tick(2);
            $ended = chat()->reap();
        }
    });
    $response = http('POST', '/fancy-chat/threads/review-race/messages', textMessage('go'), 'human:u_1');
    $snapshot = chat()->snapshot('review-race');
    $events = chat()->store()->after('review-race', 0, 100);
    expect($fired)->toBeTrue()->and($snapshot['turns'][0]['state'])->toBe('settled')
        ->and(array_column($snapshot['messages'], 'id'))->not->toContain('late-message');
})->with(['stop', 'reap']);

it('refuses ticketless legacy resumes and deduplicates ticketed resumes', function (bool $legacy, string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    Queue::fake();
    $resumeJob = null;
    $calls = 0;
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input) use (&$resumeJob, &$calls): iterable {
        if ($input->kind === 'message') {
            yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'review-ap', 'title' => 'Go?', 'options' => [['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once']]]]];
            yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
            return;
        }
        $calls++;
        if ($calls === 1) {
            $resumeJob->handle(chat());
        }
        yield ['type' => 'usage', 'data' => []];
    }));
    expect(http('POST', '/fancy-chat/threads/review-old-job/messages', textMessage('go'), 'human:u_1')['status'])->toBe(201);
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    expect(http('POST', '/fancy-chat/approvals/review-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200);
    $resumeJob = unserialize(serialize(Queue::pushed(RunTurn::class)->last()));
    if ($legacy) {
        // This is the property default when unserializing a pre-upgrade RunTurn.
        unset($resumeJob->ticket);
        $resumeJob = unserialize(serialize($resumeJob));
    }
    $resumeJob->handle(chat());
    expect($calls)->toBe($legacy ? 0 : 1);
    if ($legacy) {
        $refused = array_filter(chat()->store()->after('review-old-job', 0, 100), fn (array $e): bool => ($e['data']['error'] ?? null) === 'queue.ticket-missing');
        expect($refused)->toHaveCount(1);
    }
})->with([false, true])->with('stores');

it('never exposes or decides a run ticket as an approval', function (): void {
    chatApp(['fancy-chat.store' => 'database']);
    Queue::fake();
    bindHost()->backend(replyBackend());
    expect(http('POST', '/fancy-chat/threads/review-ticket/messages', textMessage('go'), 'human:u_1')['status'])->toBe(201);
    $ticket = Queue::pushed(RunTurn::class)->first()->ticket;
    expect($ticket)->toStartWith('run:');
    $before = app('db')->table('fancy_chat_hitl')->where('hitl_id', $ticket)->first();
    $snapshot = http('GET', '/fancy-chat/threads/review-ticket/snapshot', null, 'human:u_1');
    $poll = http('GET', '/fancy-chat/threads/review-ticket/events/poll?after=0&wait=0', null, 'human:u_1');
    $decide = http('POST', '/fancy-chat/approvals/'.$ticket.'/decision', ['optionId' => 'yes'], 'human:u_1');
    $answer = http('POST', '/fancy-chat/questions/'.$ticket.'/answer', ['values' => []], 'human:u_1');
    $after = app('db')->table('fancy_chat_hitl')->where('hitl_id', $ticket)->first();
    expect($snapshot['raw'].$poll['raw'])->not->toContain($ticket)
        ->and([$decide['status'], $answer['status']])->toBe([404, 404])
        ->and($snapshot['body']['snapshot']['approvals'])->toBe([])
        ->and($before)->toEqual($after);
});
