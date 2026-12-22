<?php

declare(strict_types=1);

use FancyChat\FancyChat;
use FancyChat\Events\ChatTurnSettled;
use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ObservedStore;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Support\Facades\Queue;

require_once dirname(__DIR__).'/Support/TerminalFixtures.php';

it('keeps decision admission and its fresh state read under the real thread lock', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $observed = new ObservedStore(chat()->store());
    app()->instance(FancyChat::class, new FancyChat(app(), $observed, app('config')));
    Queue::fake();
    bindHost()->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => terminalApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/boundary/messages', textMessage('go'), 'human:u_1');
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    $observed->trace = [];
    expect(http('POST', '/fancy-chat/approvals/terminal-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200);
    $claim = array_values(array_filter($observed->trace, fn (array $t): bool => $t['method'] === 'claim' && $t['args'][0] === 'terminal-ap'))[0];
    $append = array_values(array_filter($observed->trace, fn (array $t): bool => $t['method'] === 'append' && $t['args'][1]['type'] === 'approval.decided'))[0];
    $read = array_values(array_filter($observed->trace, fn (array $t): bool => $t['method'] === 'after'))[0];
    expect([$claim['depth'], $append['depth'], $read['depth']])->each->toBeGreaterThan(0);
})->with('stores');

it('rolls back an approval event when another thread wins its id during the parking batch', function (): void {
    chatApp(['fancy-chat.store' => 'database']);
    $observed = new ObservedStore(chat()->store());
    app()->instance(FancyChat::class, new FancyChat(app(), $observed, app('config')));
    // The independent owner is outside this connection's rollback scope. The real
    // store still performs the losing event's append and transaction rollback.
    $observed->beforeIndex = function (string $id, string $kind) use ($observed): bool {
        if ($kind !== 'approval') { return true; }
        $observed->foreignOwners[$id] = 'other-thread';
        return false;
    };
    bindHost()->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => terminalApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/collision/messages', textMessage('go'), 'human:u_1');
    expect(chat()->snapshot('collision')['approvals'])->toBe([])->and($observed->locate('terminal-ap'))->toBe('other-thread');
    expect(array_filter($observed->after('collision', 0, 100), fn (array $e): bool => ($e['data']['error'] ?? null) === 'approval.duplicate'))->toHaveCount(1);
});

it('runs settlement listeners after releasing the store lock', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $observed = new ObservedStore(chat()->store());
    app()->instance(FancyChat::class, new FancyChat(app(), $observed, app('config')));
    $depths = [];
    app('events')->listen(ChatTurnSettled::class, function () use ($observed, &$depths): void { $depths[] = $observed->depth; });
    bindHost()->backend(replyBackend());
    http('POST', '/fancy-chat/threads/listeners/messages', textMessage('go'), 'human:u_1');
    expect($depths)->toBe([0]);
})->with('stores');

it('drops a prepared approval when its preview hook stops the turn', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $write = new class implements \FancyChat\StagedWrite {
        public function preview(array $proposal): array
        {
            http('POST', '/fancy-chat/threads/preview/cancel', ['mode' => 'stop'], 'human:u_1');
            return [];
        }
        public function apply(array $approval, string $decision, mixed $edited = null): array
        {
            throw new LogicException('A stopped preview must never be applied.');
        }
    };
    bindHost()->stagedWrite('terminal-write', $write)->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => terminalApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/preview/messages', textMessage('go'), 'human:u_1');
    expect(chat()->snapshot('preview')['approvals'])->toBe([])->and(chat()->snapshot('preview')['turns'][0]['outcome'])->toBe('cancelled');
})->with('stores');

it('does not consume a ticket for another turn and removes pre-upgrade run tombstones', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $index = chat()->store();
    $index->issueExecution('run:owned', 'owner', 'u_owner', TestClock::$now + 10);
    expect($index->takeExecution('run:owned', 'other', 'u_owner', TestClock::$now))->toBeFalse()
        ->and($index->takeExecution('run:owned', 'owner', 'u_other', TestClock::$now))->toBeFalse()
        ->and($index->takeExecution('run:owned', 'owner', 'u_owner', TestClock::$now))->toBeTrue()
        ->and($index->takeExecution('run:owned', 'owner', 'u_owner', TestClock::$now))->toBeFalse();
    $index->index('run:legacy', 'owner', 'run', 'taken');
    $index->index('approval-kept', 'owner', 'approval', 'pending');
    $index->expireExecutions(TestClock::$now);
    expect($index->locate('run:legacy'))->toBeNull()->and($index->locate('approval-kept'))->toBe('owner');
})->with('stores');

it('expires waiting tickets at the configured deadline without running the backend', function (string $store): void {
    chatApp(['fancy-chat.store' => $store, 'fancy-chat.queue.ticket_ttl_ms' => 10]);
    Queue::fake();
    $runs = 0;
    bindHost()->backend(new ScriptedBackend(function () use (&$runs): array { $runs++; return []; }));
    http('POST', '/fancy-chat/threads/ttl/messages', textMessage('go'), 'human:u_1');
    $job = Queue::pushed(RunTurn::class)->first();
    tick(10);
    $job->handle(chat());
    expect($runs)->toBe(0);
    chat()->reap();
    expect(chat()->store()->locate($job->ticket))->toBeNull();
    $job->handle(chat());
    expect($runs)->toBe(0);
})->with('stores');

it('retires cancellation rows on settlement and preserves approval routing', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(new ScriptedBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => terminalApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/retire/messages', textMessage('go'), 'human:u_1');
    $turn = chat()->snapshot('retire')['turns'][0]['turnId'];
    http('POST', '/fancy-chat/threads/retire/cancel', ['mode' => 'interrupt'], 'human:u_1');
    expect(chat()->store()->locate('cancel:'.$turn))->toBeNull()->and(chat()->store()->locate('terminal-ap'))->toBe('retire');
    expect(chat()->snapshot('retire')['turns'][0]['outcome'])->toBe('interrupted');
})->with('stores');
