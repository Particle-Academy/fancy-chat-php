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
