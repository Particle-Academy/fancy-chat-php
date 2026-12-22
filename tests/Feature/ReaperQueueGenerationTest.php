<?php

declare(strict_types=1);

use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Support\Facades\Queue;

it('does not reap the fresh queued turn started while expiring an approval', function (string $store): void {
    chatApp(['fancy-chat.store' => $store, 'fancy-chat.reaper.timeout_ms' => 1000]);
    Queue::fake();
    bindHost()->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'expiry-review', 'title' => 'Go?', 'expiresAt' => '2025-11-15T09:46:41.000Z', 'options' => [['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once']]]]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    expect(http('POST', '/fancy-chat/threads/expiry-review/messages', textMessage('first'), 'human:u_1')['status'])->toBe(201);
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    expect(http('POST', '/fancy-chat/threads/expiry-review/messages', textMessage('next'), 'human:u_1')['body']['delivery'])->toBe('queued');
    tick(1001);
    $reaped = chat()->reap();
    $snapshot = chat()->snapshot('expiry-review');
    expect($snapshot['turns'][0])->toMatchArray(['state' => 'settled', 'reason' => 'approval.expired'])
        ->and($snapshot['turns'][1]['state'])->toBe('pending')->and($reaped)->toBe(1);
})->with('stores');
