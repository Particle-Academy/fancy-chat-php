<?php

declare(strict_types=1);

use FancyChat\Backend\TurnInput;
use FancyChat\ChatException;
use FancyChat\Contract\Json;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Http\Request;

/** A POST whose body is sent exactly as written. @return array{0: int, 1: mixed} */
function postRaw(string $uri, string $body): array
{
    $request = Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WHO' => 'human:u_1'], $body);
    app()->instance('request', $request);
    $response = app('router')->dispatch($request);

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true, 2048)];
}

/** @return array{0: int, 1: mixed} */
function getDeep(string $uri): array
{
    $got = http('GET', $uri, null, 'human:u_1');

    return [$got['status'], json_decode($got['raw'], true, 2048)];
}

function nested(int $levels): string
{
    return str_repeat('[', $levels).str_repeat(']', $levels);
}

function tableBody(int $levels): string
{
    return '{"parts":[{"id":"p","kind":"table","columns":[],"rows":[{"a":'.nested($levels).'}]}]}';
}

// ---------------------------------------------------------------- nesting

it('refuses a message nested deeper than every reader can send back', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(replyBackend());
    foreach ([400, 480, 492, 493, 494, 500, 504, 505, 506] as $levels) {
        [$status] = postRaw("/fancy-chat/threads/t_{$levels}/messages", tableBody($levels));
        expect($status)->toBeIn([201, 422])->and($levels > 400 || $status === 201)->toBeTrue();
        // Accepted or not, the thread reads with an ordinary 512-level decoder.
        $poll = http('GET', "/fancy-chat/threads/t_{$levels}/events/poll?after=0&wait=0", null, 'human:u_1');
        $snapshot = http('GET', "/fancy-chat/threads/t_{$levels}/snapshot", null, 'human:u_1');
        expect([$poll['status'], $snapshot['status']])->toBe([200, 200])
            ->and($poll['body'])->toBeArray()->and($snapshot['body'])->toBeArray()
            ->and($poll['body']['events'] === [])->toBe($status === 422);
    }
    expect(postRaw('/fancy-chat/threads/t_504/messages', tableBody(504)))->toBe([422, ['error' => 'part.shape']]);
})->with('stores');

it('refuses a deep event from a backend and carries on', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'tool.called', 'data' => ['toolCallId' => 'tc', 'name' => 'x', 'args' => ['a' => json_decode(nested(505), true)]]];
        yield ['type' => 'usage', 'data' => []];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hi'), 'human:u_1');
    $refused = array_values(array_filter(pollAll('t_1'), fn (array $e): bool => $e['type'] === 'x-fancy-chat.refused'));
    expect(array_column($refused, 'data'))->toBe([['type' => 'tool.called', 'error' => 'event.data']])
        ->and(chat()->snapshot('t_1')['turns'][0]['outcome'])->toBe('completed');
})->with('stores');

it('reads a thread again that already holds the deepest event an older version stored', function (int $levels): void {
    chatApp(['fancy-chat.store' => 'database', 'fancy-chat.retention.events' => 2, 'fancy-chat.sse.max_duration_ms' => 0]);
    bindHost()->backend(replyBackend());
    // What 0.6.0 and earlier wrote: up to 512 levels, the deepest PHP's own encoder takes.
    $part = json_decode(tableBody($levels), true)['parts'][0];
    app('db')->table('fancy_chat_threads')->insert(['thread_id' => 't_1', 'last_seq' => 1, 'touched_at' => 1]);
    app('db')->table('fancy_chat_events')->insert(['thread_id' => 't_1', 'seq' => 1, 'type' => 'message.created', 'payload' => json_encode([
        'v' => 1, 'seq' => 1, 'threadId' => 't_1', 'at' => '2026-01-01T00:00:00.000Z', 'type' => 'message.created',
        'actor' => ['kind' => 'human', 'id' => 'u_1'], 'data' => ['message' => ['id' => 'm_1', 'role' => 'user', 'parts' => [$part], 'delivery' => 'sent']],
    ], JSON_THROW_ON_ERROR)]);

    $read = function () use ($part): void {
        [$status, $page] = getDeep('/fancy-chat/threads/t_1/events/poll?after=0&wait=0');
        $first = $page['events'][0];
        expect($status)->toBe(200)->and(($first['data']['message'] ?? $first['data']['snapshot']['messages'][0])['parts'][0])->toEqual($part);
        [$status, $body] = getDeep('/fancy-chat/threads/t_1/snapshot');
        expect($status)->toBe(200)->and($body['snapshot']['messages'][0]['parts'][0])->toEqual($part);
    };
    $read();
    expect(http('GET', '/fancy-chat/threads/t_1/events?after=0', null, 'human:u_1')['raw'])->toContain('m_1');

    // It carries on, and still reads once the deep event has folded into the checkpoint.
    expect(http('POST', '/fancy-chat/threads/t_1/messages', textMessage('still here?'), 'human:u_1')['status'])->toBe(201);
    expect(chat()->store()->checkpoint('t_1')['seq'])->toBeGreaterThan(1);
    $read();
    expect(chat()->snapshot('t_1')['turns'][0]['outcome'])->toBe('completed');
})->with([503, 504, 505]);

// ---------------------------------------------------------------- approvals

/** A backend that raises these approvals and parks, then says "Done." on a resume. @param  list<array<string, mixed>>  $approvals */
function asking(array $approvals, array &$inputs = []): ScriptedBackend
{
    return new ScriptedBackend(function (TurnInput $input) use ($approvals, &$inputs): iterable {
        $inputs[] = $input;
        if ($input->kind === 'resume' || count($inputs) > 1) {
            yield ['type' => 'message.created', 'data' => ['message' => ['id' => 'done_'.count($inputs), 'role' => 'assistant', 'parts' => textMessage('Done.')['parts']]]];

            return;
        }
        foreach ($approvals as $approval) {
            yield ['type' => 'approval.requested', 'data' => ['approval' => $approval + ['title' => 'Send it?', 'options' => yesNo()]]];
        }
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    });
}

/** @return list<array<string, string>> */
function yesNo(): array
{
    return [['id' => 'yes', 'kind' => 'allow-once', 'label' => 'Yes'], ['id' => 'no', 'kind' => 'reject-once', 'label' => 'No']];
}

function decide(string $approvalId, string $optionId): array
{
    $got = http('POST', "/fancy-chat/approvals/{$approvalId}/decision", ['optionId' => $optionId], 'human:u_1');

    return [$got['status'], $got['body']['error'] ?? null];
}

/** The clock starts at 09:46:40; this is one minute later. */
const SOON = '2025-11-15T09:47:40.000Z';

it('takes a decision until the deadline and none after it', function (string $store): void {
    foreach ([59_999 => [200, null], 60_000 => [409, 'approval.expired']] as $wait => $expected) {
        chatApp(['fancy-chat.store' => $store]);
        $write = new CountingWrite;
        $inputs = [];
        bindHost()->backend(asking([['approvalId' => 'ap_1', 'expiresAt' => SOON, 'stagedWrite' => 'w'], ['approvalId' => 'ap_2']], $inputs))->stagedWrite('w', $write);
        http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
        http('POST', '/fancy-chat/threads/t_1/messages', textMessage('next'), 'human:u_1');
        tick($wait);
        expect(decide('ap_1', 'yes'))->toBe($expected);
        $state = chat()->snapshot('t_1');
        if ($wait === 59_999) {
            expect(count($write->applied))->toBe(1)->and($state['turns'][0]['state'])->toBe('awaiting-human');

            continue;
        }
        // The turn cannot go on without it: it ends, takes its other requests with it, and the queue moves.
        expect($write->applied)->toBe([])
            ->and(array_column($state['approvals'], 'state'))->toBe(['expired', 'withdrawn'])
            ->and($state['turns'][0])->toMatchArray(['state' => 'settled', 'outcome' => 'failed', 'reason' => 'approval.expired'])
            ->and($state['turns'][1]['outcome'])->toBe('completed')
            ->and($state['illegal'])->toBe(0)
            ->and(count($inputs))->toBe(2)
            ->and(decide('ap_1', 'yes'))->toBe([409, 'approval.state']);
    }
})->with('stores');

it('refuses a phrase typed too late, and never gives it to the agent', function (): void {
    chatApp(['fancy-chat.typed_approval' => ['enabled' => true, 'locale' => 'en', 'phrases' => ['en' => ['approve' => ['ok'], 'reject' => ['no']]]]]);
    $inputs = [];
    bindHost()->backend(asking([['approvalId' => 'ap_1', 'expiresAt' => SOON]], $inputs));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    tick(60_000);
    $late = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('ok'), 'human:u_1');
    expect([$late['status'], $late['body']])->toBe([409, ['error' => 'approval.expired']])->and(count($inputs))->toBe(1)
        ->and(chat()->snapshot('t_1')['messages'][1]['delivery'])->toBe('dropped');
});

it('starts a message sent after the deadline instead of queueing it for good', function (): void {
    chatApp();
    $inputs = [];
    bindHost()->backend(asking([['approvalId' => 'ap_1', 'expiresAt' => SOON]], $inputs));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    tick(60_000);
    expect(http('POST', '/fancy-chat/threads/t_1/messages', textMessage('never mind'), 'human:u_1')['body']['delivery'])->toBe('sent')
        ->and(chat()->snapshot('t_1')['approvals'][0]['state'])->toBe('expired')
        ->and(count($inputs))->toBe(2);
});

it('the reaper ends a parked turn whose approval expired, and only that', function (): void {
    chatApp(['fancy-chat.reaper.timeout_ms' => 60_000]);
    foreach (['t_1' => ['expiresAt' => SOON], 't_2' => [], 't_3' => ['expiresAt' => '2025-11-16T00:00:00Z'], 't_4' => ['expiresAt' => null]] as $thread => $extra) {
        $inputs = [];
        bindHost()->backend(asking([['approvalId' => 'ap_'.$thread] + $extra], $inputs));
        http('POST', "/fancy-chat/threads/{$thread}/messages", textMessage('go'), 'human:u_1');
    }
    tick(60_000);
    expect(chat()->reap())->toBe(1);
    $states = array_map(fn (string $t): string => chat()->snapshot($t)['approvals'][0]['state'], ['t_1', 't_2', 't_3', 't_4']);
    expect($states)->toBe(['expired', 'pending', 'pending', 'pending'])
        ->and(chat()->snapshot('t_1')['turns'][0]['reason'])->toBe('approval.expired');
});

it('refuses an approval whose deadline is no timestamp', function (mixed $deadline): void {
    chatApp();
    bindHost();
    $approval = ['approvalId' => 'ap_1', 'title' => 'x', 'options' => yesNo(), 'expiresAt' => $deadline];
    expect(fn () => chat()->append('t_1', ['type' => 'approval.requested', 'data' => ['approval' => $approval]]))->toThrow(ChatException::class, 'approval.record');
})->with(['tomorrow', '', '2025-02-30T25:00:00Z', 5]);

// ---------------------------------------------------------------- who wrote it

/** The errors the server recorded for events it refused. @return list<string> */
function refusals(string $thread = 't_1'): array
{
    return array_values(array_map(fn (array $e): string => $e['data']['type'].' '.$e['data']['error'], array_filter(chat()->store()->after($thread, 0, 1000), fn (array $e): bool => $e['type'] === 'x-fancy-chat.refused')));
}

it('refuses a message a backend writes as a person', function (array $message): void {
    chatApp();
    $runs = 0;
    bindHost()->backend(new ScriptedBackend(function () use (&$runs, $message): iterable {
        $runs++;
        yield ['type' => 'message.created', 'data' => ['message' => $message + ['id' => 'f', 'parts' => textMessage('x')['parts']]]];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hello'), 'human:u_1');
    expect(refusals())->toBe(['message.created message.author'])->and($runs)->toBe(1)
        ->and(array_column(chat()->snapshot('t_1')['messages'], 'superseded'))->toBe([false]);
})->with([
    'a human author' => [['role' => 'assistant', 'author' => ['kind' => 'human', 'id' => 'u_1']]],
    'the system as author' => [['role' => 'assistant', 'author' => ['kind' => 'system', 'id' => 's']]],
    'an author of no kind' => [['role' => 'assistant', 'author' => ['id' => 'u_1']]],
    'the user role' => [['role' => 'user']],
    'a place in the queue' => [['role' => 'assistant', 'delivery' => 'queued']],
    'a replacement for another message' => [['role' => 'assistant', 'supersedes' => 'm_1']],
]);

it('still takes a message a backend writes as an agent', function (): void {
    chatApp();
    bindHost()->backend(new ScriptedBackend(fn (): array => [
        ['type' => 'message.created', 'data' => ['message' => ['id' => 'a', 'role' => 'assistant', 'author' => ['kind' => 'agent', 'id' => 'helper'], 'delivery' => null, 'supersedes' => null, 'parts' => []]]],
        ['type' => 'message.created', 'data' => ['message' => ['id' => 'b', 'role' => 'assistant', 'author' => null, 'parts' => []]]],
        ['type' => 'message.updated', 'data' => ['messageId' => 'a', 'parts' => textMessage('new')['parts']]],
        ['type' => 'message.retracted', 'data' => ['messageId' => 'b']],
    ]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hello'), 'human:u_1');
    [, $a, $b] = chat()->snapshot('t_1')['messages'];
    expect(refusals())->toBe([])->and($a['author']['id'])->toBe('helper')->and($a['parts'][0]['text'])->toBe('new')->and($b['retracted'])->toBeTrue();
});

it('refuses a backend that changes what a person wrote', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input): iterable {
        $mine = ['messageId' => $input->messageId];
        yield ['type' => 'message.updated', 'data' => $mine + ['parts' => textMessage('other')['parts']]];
        yield ['type' => 'message.retracted', 'data' => $mine];
        yield ['type' => 'part.started', 'data' => $mine + ['part' => ['id' => 'p2'] + textMessage('x')['parts'][0]]];
        yield ['type' => 'part.delta', 'data' => $mine + ['partId' => 'p1', 'text' => ' and more']];
        // An id already taken by the person's message makes it nobody else's.
        yield ['type' => 'message.created', 'data' => ['message' => ['id' => $input->messageId, 'role' => 'assistant', 'parts' => []]]];
        yield ['type' => 'part.delta', 'data' => $mine + ['partId' => 'p1', 'text' => ' and more']];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hello'), 'human:u_1');
    [$message] = chat()->snapshot('t_1')['messages'];
    expect($message['parts'])->toBe(textMessage('hello')['parts'])->and($message['retracted'])->toBeFalse()
        ->and(refusals())->toBe([
            'message.updated message.author', 'message.retracted message.author', 'part.started message.author',
            'part.delta message.author', 'part.delta message.author',
        ]);
})->with('stores');

// ---------------------------------------------------------------- the queue

it('never delivers a queued message its author replaced', function (string $policy): void {
    chatApp(['fancy-chat.edit_resend.policy' => $policy, 'fancy-chat.limits.queue_length' => 2]);
    $seen = [];
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input) use (&$seen): iterable {
        $seen[] = $input->parts[0]['text'];
        if ($seen === ['A']) {
            $b = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('B'), 'human:u_1')['body']['messageId'];
            $c = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('C') + ['supersedes' => $b], 'human:u_1');
            // The one it replaced holds no place in the queue any more.
            $d = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('D'), 'human:u_1');
            expect([$c['body']['delivery'], $d['body']['delivery'] ?? $d['body']['error']])->toBe(['queued', 'queued']);
        }
        yield ['type' => 'usage'];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('A'), 'human:u_1');
    $state = chat()->snapshot('t_1');
    expect($seen)->toBe(['A', 'C', 'D'])->and(array_column($state['messages'], 'delivery'))->toBe(['delivered', 'dropped', 'delivered', 'delivered'])
        ->and($state['illegal'])->toBe(0);
})->with(['branch', 'truncate']);

it('drops what a truncate retracted along with it', function (): void {
    chatApp(['fancy-chat.edit_resend.policy' => 'truncate']);
    $seen = [];
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input) use (&$seen): iterable {
        $seen[] = $input->parts[0]['text'];
        if ($seen === ['A']) {
            $b = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('B'), 'human:u_1')['body']['messageId'];
            http('POST', '/fancy-chat/threads/t_1/messages', textMessage('after B'), 'human:u_1');
            http('POST', '/fancy-chat/threads/t_1/messages', textMessage('C') + ['supersedes' => $b], 'human:u_1');
        }
        yield ['type' => 'usage'];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('A'), 'human:u_1');
    expect($seen)->toBe(['A', 'C']);
});

it('passes over a queued message the host retracted, or an older version left queued', function (): void {
    chatApp();
    $seen = [];
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input) use (&$seen): iterable {
        $seen[] = $input->parts[0]['text'];
        if ($seen === ['A']) {
            $b = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('B'), 'human:u_1')['body']['messageId'];
            http('POST', '/fancy-chat/threads/t_1/messages', textMessage('C'), 'human:u_1');
            chat()->append('t_1', ['type' => 'message.retracted', 'data' => ['messageId' => $b]]);
        }
        yield ['type' => 'usage'];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('A'), 'human:u_1');
    expect($seen)->toBe(['A', 'C'])->and(chat()->snapshot('t_1')['messages'][1]['delivery'])->toBe('dropped');
});

// ---------------------------------------------------------------- one id, one meaning

it('refuses an approval that uses one option id twice', function (): void {
    chatApp();
    bindHost();
    $options = [['id' => 'x', 'kind' => 'reject-once', 'label' => 'No'], ['id' => 'x', 'kind' => 'allow-once', 'label' => 'Yes']];
    expect(fn () => chat()->append('t_1', ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'options' => $options]]]))
        ->toThrow(ChatException::class, 'approval.record');
    expect(chat()->store()->locate('ap_1'))->toBeNull();
});

it('takes no decision by an option id an older version let stand for two', function (): void {
    chatApp();
    bindHost();
    $options = [['id' => 'x', 'kind' => 'reject-once', 'label' => 'No'], ['id' => 'x', 'kind' => 'allow-once', 'label' => 'Yes'], ['id' => 'no', 'kind' => 'reject-once', 'label' => 'No']];
    chat()->store()->append('t_1', ['v' => 1, 'threadId' => 't_1', 'at' => '2026-01-01T00:00:00.000Z', 'type' => 'approval.requested', 'actor' => ['kind' => 'agent', 'id' => 'a'],
        'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'summary' => '', 'preview' => [], 'options' => $options, 'turnId' => null, 'runId' => null, 'state' => 'pending']]], 1);
    chat()->store()->index('ap_1', 't_1', 'approval', 'pending');
    expect(decide('ap_1', 'x'))->toBe([422, 'approval.option'])->and(chat()->snapshot('t_1')['approvals'][0]['state'])->toBe('pending')
        ->and(decide('ap_1', 'no'))->toBe([200, null]);
});

// ---------------------------------------------------------------- the reaper

it('withdraws the approvals of a turn it reaps', function (string $store): void {
    chatApp(['fancy-chat.store' => $store, 'fancy-chat.reaper.include_parked' => true, 'fancy-chat.reaper.timeout_ms' => 1000]);
    $write = new CountingWrite;
    bindHost()->backend(asking([['approvalId' => 'ap_1', 'stagedWrite' => 'w'], ['approvalId' => 'ap_2']]))->stagedWrite('w', $write);
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    tick(1000);
    expect(chat()->reap())->toBe(1);
    $state = chat()->snapshot('t_1');
    expect($state['turns'][0]['reason'])->toBe('stalled')->and(array_column($state['approvals'], 'state'))->toBe(['withdrawn', 'withdrawn'])
        ->and(decide('ap_1', 'yes'))->toBe([409, 'approval.state'])->and($write->applied)->toBe([])->and($state['illegal'])->toBe(0);
})->with('stores');

it('takes no decision for a turn an older version reaped', function (): void {
    chatApp();
    $write = new CountingWrite;
    bindHost()->backend(asking([['approvalId' => 'ap_1', 'stagedWrite' => 'w']]))->stagedWrite('w', $write);
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    $turn = chat()->snapshot('t_1')['turns'][0]['turnId'];
    chat()->append('t_1', ['type' => 'turn.settled', 'data' => ['turnId' => $turn, 'action' => 'reap']]);
    expect(decide('ap_1', 'yes'))->toBe([409, 'approval.state'])->and($write->applied)->toBe([]);
});

it('refuses an approval bound by the host to a turn that completed', function (): void {
    chatApp();
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input): iterable {
        chat()->append('t_1', ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'options' => yesNo()]]]);
        yield ['type' => 'usage'];
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    expect(chat()->snapshot('t_1')['turns'][0]['outcome'])->toBe('completed')->and(decide('ap_1', 'yes'))->toBe([409, 'approval.state']);
});

// ---------------------------------------------------------------- what JSON cannot hold

it('refuses a number JSON cannot hold, whatever else is in the part', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(replyBackend());
    $body = '{"parts":[{"id":"p","kind":"text","format":"plain","text":"'.str_repeat('x', 70000).'","n":1e999}]}';
    expect(postRaw('/fancy-chat/threads/t_1/messages', $body))->toBe([422, ['error' => 'part.shape']])
        ->and(pollAll('t_1'))->toBe([]);
})->with('stores');

it('refuses a backend event JSON cannot hold and carries on', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(new ScriptedBackend(fn (): array => [
        ['type' => 'usage', 'data' => ['cost' => INF]],
        ['type' => 'usage', 'data' => ['note' => "\xff"]],
        ['type' => 'usage', 'data' => ['cost' => 1.5]],
    ]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hi'), 'human:u_1');
    expect(refusals())->toBe(['usage event.data', 'usage event.data'])
        ->and(chat()->snapshot('t_1')['turns'][0]['outcome'])->toBe('completed')
        ->and(count(array_filter(pollAll('t_1'), fn (array $e): bool => $e['type'] === 'usage')))->toBe(1);
})->with('stores');

// ---------------------------------------------------------------- events of the server

it('refuses the server\'s own events from a backend', function (string $type): void {
    chatApp();
    $chat = bindHost();
    $chat->undoable('mail', new class implements \FancyChat\Undoable
    {
        public function commit(string $actionId, string $threadId): void {}

        public function revert(string $actionId, string $threadId): void {}
    });
    $id = $chat->openUndo('t_1', 'mail', 'Sent');
    $chat->backend(new ScriptedBackend(fn (): array => [['type' => $type, 'data' => ['actionId' => $id]]]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hi'), 'human:u_1');
    expect(refusals())->toBe([$type.' backend.type'])->and(chat()->snapshot('t_1')['undos'][0]['state'])->toBe('open')
        ->and(http('POST', "/fancy-chat/undo/{$id}/revert", [], 'human:u_1')['status'])->toBe(200);
})->with(['undo.opened', 'undo.committed', 'undo.reverted', 'x-fancy-chat.refused', 'x-fancy-chat.typed-decision']);

it('still takes a backend\'s own extension events', function (): void {
    chatApp();
    bindHost()->backend(new ScriptedBackend(fn (): array => [['type' => 'x-fancy-chat-prism.note'], ['type' => 'x-acme.note']]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hi'), 'human:u_1');
    expect(refusals())->toBe([]);
});

// ---------------------------------------------------------------- stopping

function stop(string $mode = 'stop'): mixed
{
    return http('POST', '/fancy-chat/threads/t_1/cancel', ['mode' => $mode], 'human:u_1')['body']['outcome'] ?? null;
}

function said(string $id): array
{
    return ['type' => 'message.created', 'data' => ['message' => ['id' => $id, 'role' => 'assistant', 'parts' => textMessage($id)['parts']]]];
}

const CAN_CANCEL = ['steering' => false, 'cancel' => true, 'approvals' => true];

it('ends a turn whose stop was not confirmed, once its run ends', function (string $mode, string $outcome, string $end): void {
    chatApp();
    $runs = 0;
    bindHost()->backend(new ScriptedBackend(function () use (&$runs, $mode, $end): iterable {
        if (++$runs > 1) {
            return;
        }
        http('POST', '/fancy-chat/threads/t_1/messages', textMessage('next'), 'human:u_1');
        expect(stop($mode))->toBe('uncertain');
        yield said('still_going');
        yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'options' => yesNo()]]];
        if ($end === 'throws') {
            throw new RuntimeException('down');
        }
        yield ['type' => $end === 'parks' ? 'turn.transition' : 'turn.settled', 'data' => ['action' => $end === 'parks' ? 'park' : 'finish']];
    }, CAN_CANCEL, 'uncertain'));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    $state = chat()->snapshot('t_1');
    // Local stop intent discards later output even while remote confirmation is uncertain.
    expect($state['turns'][0])->toMatchArray(['state' => 'settled', 'outcome' => $outcome])
        ->and(array_column($state['messages'], 'id'))->not->toContain('still_going')
        ->and($state['approvals'])->toBe([])
        ->and($state['turns'][1]['outcome'])->toBe('completed')
        ->and($state['illegal'])->toBe(0);
})->with(['stop' => ['stop', 'cancelled'], 'interrupt' => ['interrupt', 'interrupted']])->with(['finishes', 'parks', 'throws']);

it('shows nothing a run says after its stop was confirmed', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $ended = false;
    bindHost()->backend(new ScriptedBackend(function () use (&$ended): iterable {
        yield said('before');
        expect(stop())->toBe('ok');
        yield said('late');
        yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'options' => yesNo()]]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
        $ended = true;
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    $state = chat()->snapshot('t_1');
    $events = chat()->store()->after('t_1', 0, 100);
    expect(array_slice(array_column($state['messages'], 'id'), 1))->toBe(['before'])->and($state['approvals'])->toBe([])
        ->and(end($events)['type'])->toBe('turn.settled')->and($state['turns'][0]['outcome'])->toBe('cancelled')
        // The backend stops in its own time and is let to finish.
        ->and($ended)->toBeTrue()->and($state['illegal'])->toBe(0);
})->with('stores');

it('lets go of a run whose turn was reaped', function (): void {
    chatApp(['fancy-chat.reaper.timeout_ms' => 1000]);
    $on = false;
    bindHost()->backend(new ScriptedBackend(function () use (&$on): iterable {
        tick(1000);
        chat()->reap();
        yield said('late');
        $on = true;
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    expect($on)->toBeFalse()->and(count(chat()->snapshot('t_1')['messages']))->toBe(1);
});

it('ends a parked turn on a stop, and reports whatever the backend answers', function (string $answer): void {
    chatApp();
    $inputs = [];
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input) use (&$inputs): iterable {
        $inputs[] = $input;
        if (count($inputs) === 1) {
            yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'options' => yesNo()]]];
            yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
        }
    }, CAN_CANCEL, $answer));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('next'), 'human:u_1');
    expect(stop())->toBe($answer);
    $state = chat()->snapshot('t_1');
    expect($state['turns'][0]['outcome'])->toBe('cancelled')->and($state['approvals'][0]['state'])->toBe('withdrawn')
        ->and($state['turns'][1]['outcome'])->toBe('completed')->and($state['illegal'])->toBe(0);
})->with(['ok', 'uncertain', 'not-running', 'no-turn', 'refused']);

it('says nothing about an approval a stopped run had raised but not parked on', function (): void {
    chatApp();
    bindHost()->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_1', 'title' => 'x', 'options' => yesNo()]]];
        expect(stop())->toBe('ok');
        yield said('late');
    }));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    $events = chat()->store()->after('t_1', 0, 100);
    expect(end($events)['type'])->toBe('turn.settled')->and(chat()->snapshot('t_1')['approvals'])->toBe([]);
});

it('settles a turn once when its run ends while the stop is being confirmed', function (): void {
    chatApp();
    \Illuminate\Support\Facades\Queue::fake();
    bindHost()->backend(new class implements \FancyChat\Backend\AgentBackend
    {
        public function start(TurnInput $input): iterable
        {
            return [];
        }

        public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
        {
            chat()->append($threadId, ['type' => 'turn.settled', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'cancelled']]);

            return 'ok';
        }

        public function capabilities(): array
        {
            return CAN_CANCEL;
        }
    });
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    expect(stop())->toBe('ok');
    $settled = array_filter(chat()->store()->after('t_1', 0, 100), fn (array $e): bool => $e['type'] === 'turn.settled');
    expect(count($settled))->toBe(1)->and(chat()->snapshot('t_1')['illegal'])->toBe(0);
});

it('ends a turn that was stopped before its job began', function (): void {
    chatApp();
    Illuminate\Support\Facades\Queue::fake();
    $runs = 0;
    bindHost()->backend(new ScriptedBackend(function () use (&$runs): iterable {
        $runs++;

        return [];
    }, CAN_CANCEL, 'not-running'));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('next'), 'human:u_1');
    expect(stop())->toBe('not-running');
    Illuminate\Support\Facades\Queue::pushed(FancyChat\Jobs\RunTurn::class)->first()->handle(chat());
    $turns = chat()->snapshot('t_1')['turns'];
    expect($runs)->toBe(0)->and($turns[0]['outcome'])->toBe('cancelled')->and($turns[1]['state'])->toBe('pending');
});

// ---------------------------------------------------------------- ids

it('refuses a thread id with a line break at its end', function (): void {
    chatApp();
    $asked = [];
    bindHost()->access(function (Request $request, string $threadId) use (&$asked): bool {
        $asked[] = $threadId;

        return true;
    });
    expect(http('GET', '/fancy-chat/threads/t_1%0A/snapshot', null, 'human:u_1')['status'])->toBe(422)
        ->and(http('GET', '/fancy-chat/threads/t_1/snapshot', null, 'human:u_1')['status'])->toBe(200)
        ->and($asked)->toBe(['t_1'])
        ->and(fn () => chat()->append("t_1\n", ['type' => 'usage']))->toThrow(ChatException::class, 'thread.id');
});

it('reads a line break at the end of a type, kind or timestamp as JavaScript does', function (): void {
    expect(\FancyChat\Contract\Envelope::isEventType('x-acme.note'))->toBeTrue()
        ->and(\FancyChat\Contract\Envelope::isEventType("x-acme.note\n"))->toBeFalse()
        ->and(\FancyChat\Contract\Envelope::isTimestamp("2026-01-01T00:00:00Z\n"))->toBeFalse()
        ->and(\FancyChat\Contract\Parts::validate(['id' => 'p', 'kind' => "x-acme.note\n"], 'agent')['ok'])->toBeFalse();
});

// ---------------------------------------------------------------- the nudge

it('nudges only for what other processes can already read', function (): void {
    chatApp(['fancy-chat.store' => 'database', 'fancy-chat.nudge.enabled' => true, 'broadcasting.connections.probe' => ['driver' => 'probe'], 'fancy-chat.nudge.connection' => 'probe']);
    $seen = new ArrayObject;
    app('Illuminate\Broadcasting\BroadcastManager')->extend('probe', fn () => new class($seen) extends \Illuminate\Broadcasting\Broadcasters\NullBroadcaster
    {
        public function __construct(private ArrayObject $seen) {}

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            $this->seen[] = [$payload['seq'], app('db')->transactionLevel()];
        }
    });
    bindHost()->backend(replyBackend());
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('hi'), 'human:u_1');
    $last = chat()->store()->lastSeq('t_1');
    expect($seen->getArrayCopy())->toBe(array_map(fn (int $seq): array => [$seq, 0], range(1, $last)));
});

// ---------------------------------------------------------------- two people at once

it('resumes a turn once when its last two approvals are decided at the same moment', function (): void {
    chatApp(['fancy-chat.store' => 'database']);
    \Illuminate\Support\Facades\Queue::fake();
    bindHost()->backend(asking([['approvalId' => 'ap_1'], ['approvalId' => 'ap_2']]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    \Illuminate\Support\Facades\Queue::pushed(\FancyChat\Jobs\RunTurn::class)->first()->handle(chat());

    $turn = chat()->snapshot('t_1')['turns'][0]['turnId'];
    // Another process has recorded the decision on ap_2, and resumes the turn just as this one is about to.
    $human = ['kind' => 'human', 'id' => 'u_2'];
    chat()->append('t_1', ['type' => 'approval.decided', 'actor' => $human, 'data' => ['approvalId' => 'ap_2', 'decision' => 'approve', 'decidedBy' => $human, 'optionId' => 'yes']]);
    $step = 0;
    \Illuminate\Support\Facades\DB::listen(function ($query) use (&$step, $turn): void {
        if ($step === 0 && str_starts_with($query->sql, 'update "fancy_chat_hitl"') && in_array('approved', $query->bindings, true)) {
            $step = 1;
        } elseif ($step === 1 && str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'fancy_chat_threads')) {
            $step = 2;
            chat()->append('t_1', ['type' => 'turn.transition', 'data' => ['turnId' => $turn, 'action' => 'resume']]);
        }
    });
    expect(decide('ap_1', 'yes'))->toBe([200, null])->and($step)->toBe(2);
    $resumes = array_filter(chat()->store()->after('t_1', 0, 100), fn (array $e): bool => ($e['data']['action'] ?? null) === 'resume');
    expect(count($resumes))->toBe(1);
});

// ---------------------------------------------------------------- what comes after an end

it('starts the next queued message after the reaper ends a turn', function (string $store): void {
    chatApp(['fancy-chat.store' => $store, 'fancy-chat.reaper.timeout_ms' => 1000]);
    \Illuminate\Support\Facades\Queue::fake();
    bindHost()->backend(replyBackend());
    foreach (['A', 'B', 'C'] as $text) {
        http('POST', '/fancy-chat/threads/t_1/messages', textMessage($text), 'human:u_1');
    }
    tick(1000);
    expect(chat()->reap())->toBe(1);
    $state = chat()->snapshot('t_1');
    expect(array_column($state['turns'], 'state'))->toBe(['settled', 'pending'])->and($state['turns'][1]['messageId'])->toBe($state['messages'][1]['id']);
    // B's job is lost as well. Its turn is over with it: C is next, and B does not come round again.
    tick(1000);
    expect(chat()->reap())->toBe(1);
    $state = chat()->snapshot('t_1');
    expect($state['turns'][2]['messageId'])->toBe($state['messages'][2]['id'])
        ->and(array_column($state['messages'], 'delivery'))->toBe(['sent', 'dropped', 'queued']);
    tick(1000);
    chat()->reap();
    $state = chat()->snapshot('t_1');
    expect(count($state['turns']))->toBe(3)->and($state['messages'][2]['delivery'])->toBe('dropped')->and($state['illegal'])->toBe(0);
})->with('stores');

it('does not start old queued messages of a thread it had nothing to end in', function (): void {
    chatApp(['fancy-chat.reaper.timeout_ms' => 1000]);
    bindHost()->backend(replyBackend());
    chat()->append('t_1', ['type' => 'message.created', 'actor' => ['kind' => 'human', 'id' => 'u_1'], 'data' => ['message' => ['id' => 'm', 'role' => 'user', 'parts' => [], 'delivery' => 'queued']]]);
    tick(1000);
    expect(chat()->reap())->toBe(0)->and(chat()->snapshot('t_1')['turns'])->toBe([]);
});

it('does not start a message again whose turn was stopped before it began', function (): void {
    chatApp();
    \Illuminate\Support\Facades\Queue::fake();
    bindHost()->backend(replyBackend());
    foreach (['A', 'B'] as $text) {
        http('POST', '/fancy-chat/threads/t_1/messages', textMessage($text), 'human:u_1');
    }
    expect([stop(), stop(), stop()])->toBe(['ok', 'ok', 'not-running'])
        ->and(count(chat()->snapshot('t_1')['turns']))->toBe(2);
});

it('ends a truncated turn whose backend cannot stop, once its run ends', function (): void {
    chatApp(['fancy-chat.edit_resend.policy' => 'truncate']);
    $seen = [];
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input) use (&$seen): iterable {
        $seen[] = $input->parts[0]['text'];
        if ($seen === ['A']) {
            $resent = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('A2') + ['supersedes' => $input->messageId], 'human:u_1');
            expect($resent['body']['delivery'])->toBe('queued');
        }
        yield ['type' => 'usage'];
    }, ['steering' => false, 'cancel' => false, 'approvals' => true]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('A'), 'human:u_1');
    expect($seen)->toBe(['A', 'A2'])->and(array_column(chat()->snapshot('t_1')['turns'], 'outcome'))->toBe(['cancelled', 'completed']);
});

it('refuses an approval or question id its own thread already used', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost();
    $approval = ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap', 'title' => 'T', 'options' => [['id' => 'y', 'kind' => 'allow-once', 'label' => 'Y']]]]];
    $question = ['type' => 'question.asked', 'data' => ['question' => ['questionId' => 'q', 'prompt' => 'T', 'fields' => [['id' => 'f', 'type' => 'text', 'required' => true]]]]];
    foreach (['approval' => $approval, 'question' => $question] as $kind => $event) {
        chat()->append('t_1', $event);
        $last = chat()->store()->lastSeq('t_1');
        expect(fn () => chat()->append('t_1', $event))->toThrow(ChatException::class, $kind.'.duplicate')
            ->and(chat()->store()->lastSeq('t_1'))->toBe($last);
    }
})->with('stores');

// ---------------------------------------------------------------- how a turn ends

/** The withdrawals and settlements of a thread, in the order a client receives them. @return list<string> */
function endings(string $thread): array
{
    $events = array_filter(chat()->store()->after($thread, 0, 1000), fn (array $e): bool => in_array($e['type'], ['approval.withdrawn', 'turn.settled'], true));

    return array_values(array_map(fn (array $e): string => $e['type'].' '.($e['data']['approvalId'] ?? $e['data']['reason'] ?? $e['data']['action']), $events));
}

it('withdraws approvals before it ends the turn that asked for them', function (string $store, string $why): void {
    chatApp(['fancy-chat.store' => $store, 'fancy-chat.reaper.timeout_ms' => 60_000, 'fancy-chat.reaper.include_parked' => $why === 'reaped']);
    $first = $why === 'expired' ? ['approvalId' => 'ap_1', 'expiresAt' => SOON] : ['approvalId' => 'ap_1'];
    bindHost()->backend(asking([$first, ['approvalId' => 'ap_2']]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    tick(60_001);
    expect(chat()->reap())->toBe(1)
        ->and(endings('t_1'))->toBe(['approval.withdrawn ap_1', 'approval.withdrawn ap_2', $why === 'expired' ? 'turn.settled approval.expired' : 'turn.settled reap']);
})->with('stores')->with(['expired', 'reaped']);

it('refuses a decision for an ended turn whose approval an older version left pending', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $inputs = [];
    bindHost()->backend(asking([['approvalId' => 'ap_1']], $inputs));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    $turnId = chat()->snapshot('t_1')['turns'][0]['turnId'];
    // Straight into the store, as an older version logged it: the turn ends, the approval does not.
    chat()->store()->append('t_1', ['type' => 'turn.settled', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'reap']], TestClock::$now);
    $before = chat()->snapshot('t_1');
    expect($before['turns'][0]['state'])->toBe('settled')->and($before['approvals'][0]['state'])->toBe('pending')
        ->and(decide('ap_1', 'yes'))->toBe([409, 'approval.state'])
        ->and(chat()->snapshot('t_1')['approvals'][0]['state'])->toBe('pending')
        ->and(count($inputs))->toBe(1);
})->with('stores');

it('ends a turn stopped before its job, on a store that cannot say whether a job waits', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    app()->instance(FancyChat\FancyChat::class, new FancyChat\FancyChat(app(), new FancyChat\Tests\Support\PlainStore(chat()->store()), app('config')));
    Illuminate\Support\Facades\Queue::fake();
    bindHost()->backend(new ScriptedBackend(fn (): iterable => [], CAN_CANCEL, 'not-running'));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    expect(chat()->snapshot('t_1')['turns'][0]['state'])->toBe('pending');
    expect(stop())->toBe('not-running');
    expect(chat()->snapshot('t_1')['turns'][0])->toMatchArray(['state' => 'settled', 'outcome' => 'cancelled']);
    Illuminate\Support\Facades\Queue::pushed(FancyChat\Jobs\RunTurn::class)->first()->handle(chat());
    expect(array_column(chat()->snapshot('t_1')['messages'], 'role'))->toBe(['user']);
})->with('stores');

it('withdraws an approval no turn owns when the message above it is edited away', function (string $store): void {
    chatApp(['fancy-chat.store' => $store, 'fancy-chat.edit_resend.policy' => 'truncate']);
    bindHost()->backend(replyBackend());
    $first = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('go'), 'human:u_1');
    $messageId = chat()->snapshot('t_1')['messages'][0]['id'];
    chat()->append('t_1', ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'ap_free', 'title' => 'Send it?', 'options' => yesNo()]]]);
    $edited = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('edited') + ['supersedes' => $messageId], 'human:u_1');
    expect([$first['status'], $edited['status']])->toBe([201, 201])
        ->and(chat()->snapshot('t_1')['approvals'][0]['state'])->toBe('withdrawn')
        ->and(decide('ap_free', 'yes'))->toBe([409, 'approval.state']);
})->with('stores');
