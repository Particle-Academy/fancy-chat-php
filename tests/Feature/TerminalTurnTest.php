<?php

declare(strict_types=1);

use FancyChat\Backend\TurnInput;
use FancyChat\Events\ChatTurnParking;
use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Support\Facades\Queue;

require_once dirname(__DIR__).'/Support/TerminalFixtures.php';

it('discards a held approval when the parking callback stops the turn', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $write = new CountingWrite;
    bindHost()->stagedWrite('terminal-write', $write)->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => terminalApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    app('events')->listen(ChatTurnParking::class, function (): void {
        http('POST', '/fancy-chat/threads/terminal/cancel', ['mode' => 'stop'], 'human:u_1');
    });
    http('POST', '/fancy-chat/threads/terminal/messages', textMessage('go'), 'human:u_1');
    $snapshot = chat()->snapshot('terminal');
    expect($snapshot['turns'][0]['outcome'])->toBe('cancelled')->and($snapshot['approvals'])->toBe([]);
    expect(http('POST', '/fancy-chat/approvals/terminal-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(404);
    expect($write->applied)->toBe([]);
})->with('stores');

it('refuses a pending approval bound to a terminal turn', function (string $store, string $action): void {
    chatApp(['fancy-chat.store' => $store]);
    Queue::fake();
    $write = new CountingWrite;
    bindHost()->stagedWrite('terminal-write', $write)->backend(new ScriptedBackend(fn (): array => []));
    http('POST', '/fancy-chat/threads/terminal/messages', textMessage('go'), 'human:u_1');
    $turn = chat()->snapshot('terminal')['turns'][0]['turnId'];
    chat()->append('terminal', ['type' => 'approval.requested', 'turnId' => $turn, 'data' => ['approval' => terminalApproval()]]);
    chat()->append('terminal', ['type' => 'turn.transition', 'data' => ['turnId' => $turn, 'action' => 'start']]);
    chat()->append('terminal', ['type' => 'turn.settled', 'data' => ['turnId' => $turn, 'action' => $action]]);
    expect(http('POST', '/fancy-chat/approvals/terminal-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(409)
        ->and($write->applied)->toBe([])->and(chat()->snapshot('terminal')['approvals'][0]['state'])->toBe('withdrawn');
    expect(array_filter(chat()->store()->after('terminal', 0, 100), fn (array $e): bool => $e['type'] === 'approval.decided'))->toBe([]);
})->with('stores')->with(['finish', 'reap']);

it('still applies a standalone host approval with no turn binding', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $write = new CountingWrite;
    bindHost()->stagedWrite('terminal-write', $write);
    chat()->append('standalone', ['type' => 'approval.requested', 'data' => ['approval' => terminalApproval()]]);
    expect(http('POST', '/fancy-chat/approvals/terminal-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200)
        ->and($write->applied)->toHaveCount(1)->and(chat()->snapshot('standalone')['approvals'][0]['turnId'])->toBeNull();
})->with('stores');

it('retires consumed run tickets instead of accumulating tombstones', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    Queue::fake();
    bindHost()->backend(replyBackend());
    for ($i = 0; $i < 5; $i++) {
        http('POST', '/fancy-chat/threads/tickets/messages', textMessage('go '.$i), 'human:u_1');
        $job = Queue::pushed(RunTurn::class)->last();
        $job->handle(chat());
        expect(chat()->store()->locate($job->ticket))->toBeNull();
        $before = chat()->store()->lastSeq('tickets');
        $job->handle(chat());
        expect(chat()->store()->lastSeq('tickets'))->toBe($before);
    }
})->with('stores');
