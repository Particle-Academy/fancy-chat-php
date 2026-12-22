<?php

declare(strict_types=1);

use FancyChat\Backend\AgentBackend;
use FancyChat\Backend\CancelOutcome;
use FancyChat\Backend\TurnInput;
use FancyChat\ChatException;
use FancyChat\FancyChat;
use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ObservedStore;
use FancyChat\Tests\Support\SurvivorWrite;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

function reviewApproval(string $id = 'review-approval', bool $staged = false): array
{
    $record = ['approvalId' => $id, 'title' => 'Continue?', 'options' => [
        ['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once'],
        ['id' => 'no', 'label' => 'No', 'kind' => 'reject-once'],
    ]];
    if ($staged) $record['stagedWrite'] = 'review-write';
    return $record;
}

function reviewBackend(Closure $script, string $cancel = 'ok'): AgentBackend
{
    return new class($script, $cancel) implements AgentBackend {
        public function __construct(private Closure $script, private string $cancel) {}
        public function start(TurnInput $input): iterable { return ($this->script)($input); }
        public function capabilities(): array { return ['steering' => false, 'cancel' => $this->cancel !== 'unsupported', 'approvals' => true]; }
        public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
        {
            if ($this->cancel === 'throw') throw new RuntimeException('controlled cancellation failure');
            return $this->cancel;
        }
    };
}

function reviewStore(string $store, array $config = []): ObservedStore
{
    chatApp(['fancy-chat.store' => $store] + $config);
    $observed = new ObservedStore(chat()->store());
    app()->instance(FancyChat::class, new FancyChat(app(), $observed, app('config')));
    bindHost();
    return $observed;
}

it('runs both directions of the execution migration on the configured second connection', function (string $direction): void {
    chatApp();
    config(['database.connections.chat-review' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'fancy-chat.connection' => 'chat-review']);
    $base = require dirname(__DIR__, 2).'/database/migrations/2026_11_15_000000_create_fancy_chat_tables.php';
    $base->up();
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_22_000000_bound_fancy_chat_execution_tickets.php';
    $secondary = Schema::connection('chat-review');
    if ($direction === 'down') {
        $secondary->table('fancy_chat_hitl', function ($table): void {
            $table->string('turn_id', 128)->nullable()->index();
            $table->bigInteger('expires_at_ms')->nullable()->index();
        });
    }
    $defaultBefore = Schema::getColumnListing('fancy_chat_hitl');
    $error = null;
    try { $migration->{$direction}(); } catch (Throwable $failure) { $error = $failure->getMessage(); }
    expect($error)->toBeNull()->and($secondary->hasColumn('fancy_chat_hitl', 'turn_id'))->toBe($direction === 'up')
        ->and($secondary->hasColumn('fancy_chat_hitl', 'expires_at_ms'))->toBe($direction === 'up')
        ->and(Schema::getColumnListing('fancy_chat_hitl'))->toBe($defaultBefore);
})->with(['up', 'down']);

it('settles a stopped queued resume immediately and advances its next message', function (string $store, string $cancel): void {
    reviewStore($store);
    Queue::fake();
    $starts = 0;
    bindHost()->backend(reviewBackend(function (TurnInput $input) use (&$starts): iterable {
        $starts++;
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }, $cancel));
    http('POST', '/fancy-chat/threads/queued-resume/messages', textMessage('first'), 'human:u_1');
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    expect(http('POST', '/fancy-chat/approvals/review-approval/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200);
    $resume = Queue::pushed(RunTurn::class)->last();
    expect(http('POST', '/fancy-chat/threads/queued-resume/messages', textMessage('next'), 'human:u_1')['body']['delivery'])->toBe('queued');
    $stop = http('POST', '/fancy-chat/threads/queued-resume/cancel', ['mode' => 'stop'], 'human:u_1');
    $state = chat()->snapshot('queued-resume');
    expect($stop['status'])->toBe(200)->and($state['turns'][0]['outcome'])->toBe('cancelled')
        ->and($state['turns'])->toHaveCount(2)->and($state['turns'][1]['state'])->toBe('pending')
        ->and($state['turns'][1]['messageId'])->toBe($state['messages'][1]['id']);
    $resume->handle(chat());
    expect($starts)->toBe(1)->and(Queue::pushed(RunTurn::class))->toHaveCount(3);
})->with('stores')->with(['unsupported', 'throw', 'no-turn', 'not-running']);

it('truncating an unstarted message never strands it or loses the edited message when cancel fails', function (string $store, string $cancel): void {
    reviewStore($store, ['fancy-chat.edit_resend.policy' => 'truncate']);
    Queue::fake();
    bindHost()->backend(reviewBackend(fn (): array => [], $cancel));
    $first = http('POST', '/fancy-chat/threads/truncate-review/messages', textMessage('first'), 'human:u_1');
    $oldJob = Queue::pushed(RunTurn::class)->first();
    $error = null;
    $edited = null;
    try {
        $edited = http('POST', '/fancy-chat/threads/truncate-review/messages', textMessage('edited') + ['supersedes' => $first['body']['messageId']], 'human:u_1');
    } catch (Throwable $failure) { $error = $failure->getMessage(); }
    $state = chat()->snapshot('truncate-review');
    expect($error)->toBeNull()->and($edited['status'])->toBe(201)->and($edited['body']['delivery'])->toBe('sent')
        ->and($state['turns'][0]['outcome'])->toBe('cancelled')->and($state['turns'])->toHaveCount(2);
    $oldJob->handle(chat());
    expect(chat()->snapshot('truncate-review')['turns'][1]['state'])->toBe('pending');
})->with('stores')->with(['unsupported', 'throw', 'no-turn', 'not-running']);

it('withdraws host approvals on completion before a later typed approval is selected', function (string $store): void {
    $observed = reviewStore($store, ['fancy-chat.typed_approval.enabled' => true, 'fancy-chat.typed_approval.phrases' => ['en' => ['approve' => ['yes']]]]);
    $count = 0;
    bindHost()->backend(reviewBackend(function (TurnInput $input) use (&$count): iterable {
        if (++$count === 1) {
            chat()->append($input->threadId, ['type' => 'question.asked', 'turnId' => $input->turnId, 'data' => ['question' => ['questionId' => 'earlier-ended-question', 'prompt' => 'When?', 'fields' => []]]]);
            chat()->append($input->threadId, ['type' => 'approval.requested', 'turnId' => $input->turnId, 'data' => ['approval' => reviewApproval('ended-host')]]);
            return;
        }
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval('live-host')]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/typed-review/messages', textMessage('first'), 'human:u_1');
    $withdrawals = array_values(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'append' && $row['args'][1]['type'] === 'approval.withdrawn'));
    expect(chat()->snapshot('typed-review')['approvals'][0]['state'])->toBe('withdrawn')->and($withdrawals)->toHaveCount(1)
        ->and($withdrawals[0]['depth'])->toBeGreaterThan(0);
    http('POST', '/fancy-chat/threads/typed-review/messages', textMessage('second'), 'human:u_1');
    Queue::fake();
    $yes = http('POST', '/fancy-chat/threads/typed-review/messages', textMessage('yes'), 'human:u_1');
    expect($yes['status'])->toBe(201)->and(array_key_exists('typedDecision', $yes['body']))->toBeTrue();
    expect($yes['body']['typedDecision']['approvalId'])->toBe('live-host');
})->with('stores');

it('settles a cancelling job at arrival without invoking a backend even through the legacy store seam', function (string $store): void {
    $observed = reviewStore($store);
    Queue::fake();
    $starts = 0;
    bindHost()->backend(reviewBackend(function () use (&$starts): array { $starts++; return []; }, 'unsupported'));
    http('POST', '/fancy-chat/threads/cancelling-arrival/messages', textMessage('first'), 'human:u_1');
    $job = Queue::pushed(RunTurn::class)->first();
    $turn = chat()->snapshot('cancelling-arrival')['turns'][0]['turnId'];
    http('POST', '/fancy-chat/threads/cancelling-arrival/messages', textMessage('next'), 'human:u_1');
    // Equivalent to a pre-upgrade stop: no helper has observed its waiting job.
    chat()->append('cancelling-arrival', ['type' => 'turn.transition', 'data' => ['turnId' => $turn, 'action' => 'cancel']]);
    $job->handle(chat());
    $state = chat()->snapshot('cancelling-arrival');
    expect($starts)->toBe(0)->and($state['turns'][0]['outcome'])->toBe('cancelled')
        ->and($state['turns'])->toHaveCount(2)->and($state['turns'][1]['state'])->toBe('pending');
})->with('stores');

it('retires question actionability transactionally but records an ended answer without a resume', function (string $store, string $end): void {
    $observed = reviewStore($store);
    bindHost()->backend(reviewBackend(function (TurnInput $input) use ($end): iterable {
        chat()->append($input->threadId, ['type' => 'question.asked', 'turnId' => $input->turnId, 'data' => ['question' => ['questionId' => 'ended-question', 'prompt' => 'When?', 'fields' => []]]]);
        if ($end === 'stop') {
            yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
        }
    }));
    http('POST', '/fancy-chat/threads/question-review/messages', textMessage('ask'), 'human:u_1');
    if ($end === 'stop') http('POST', '/fancy-chat/threads/question-review/cancel', ['mode' => 'stop'], 'human:u_1');
    $before = $observed->lastSeq('question-review');
    $answer = http('POST', '/fancy-chat/questions/ended-question/answer', ['values' => []], 'human:u_1');
    expect($answer['status'])->toBe(200)->and($answer['body']['question']['state'])->toBe('answered')
        ->and($observed->lastSeq('question-review'))->toBe($before + 1)
        ->and(chat()->snapshot('question-review')['turns'][0]['state'])->toBe('settled');
    $withdrawals = array_values(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'claim' && $row['args'] === ['ended-question', 'open', 'withdrawn']));
    expect($withdrawals)->not->toBe([])->and($withdrawals[0]['depth'])->toBeGreaterThan(0);
})->with('stores')->with(['finish', 'stop']);

it('does not resume while an approved staged write is applying and releases after success or failure', function (string $store, bool $throws): void {
    reviewStore($store);
    Queue::fake();
    $write = new SurvivorWrite;
    $write->onApply = function () use ($throws): void {
        Fiber::suspend('write-in-progress');
        if ($throws) throw new RuntimeException('controlled apply failure');
    };
    bindHost()->stagedWrite('review-write', $write)->backend(reviewBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval('applying-review', true)]];
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval('other-review')]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/apply-review/messages', textMessage('go'), 'human:u_1');
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    $decision = new Fiber(fn (): array => http('POST', '/fancy-chat/approvals/applying-review/decision', ['optionId' => 'yes'], 'human:u_1'));
    expect($decision->start())->toBe('write-in-progress');
    $other = http('POST', '/fancy-chat/approvals/other-review/decision', ['optionId' => 'no'], 'human:u_1');
    expect($other['status'])->toBe(200)->and(chat()->snapshot('apply-review')['turns'][0]['state'])->toBe('awaiting-human')
        ->and(Queue::pushed(RunTurn::class))->toHaveCount(1);
    $decision->resume();
    expect($decision->getReturn()['status'])->toBe(200)->and(Queue::pushed(RunTurn::class))->toHaveCount(2)
        ->and(chat()->snapshot('apply-review')['approvals'][0]['state'])->toBe($throws ? 'apply-failed' : 'applied')->and($write->writes)->toBe(1);
})->with('stores')->with([false, true]);

it('reaps a lost staged write without reopening its application or blocking the queue forever', function (string $store): void {
    $observed = reviewStore($store, ['fancy-chat.reaper.timeout_ms' => 10]);
    Queue::fake();
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('review-write', $write)->backend(reviewBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval('lost-review', true)]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/lost-review/messages', textMessage('first'), 'human:u_1');
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    $observed->beforeAppend = function (string $thread, array $event): void {
        if ($event['type'] === 'approval.applied') throw new RuntimeException('controlled lost outcome');
    };
    $error = null;
    try { http('POST', '/fancy-chat/approvals/lost-review/decision', ['optionId' => 'yes'], 'human:u_1'); } catch (Throwable $failure) { $error = $failure->getMessage(); }
    expect($error)->toBe('controlled lost outcome');
    $observed->beforeAppend = null;
    http('POST', '/fancy-chat/threads/lost-review/messages', textMessage('next'), 'human:u_1');
    tick(11);
    expect(chat()->reap())->toBe(1)->and(chat()->snapshot('lost-review')['turns'][0]['outcome'])->toBe('failed')
        ->and(chat()->snapshot('lost-review')['turns'][0]['reason'])->toBe('stalled')
        ->and(chat()->snapshot('lost-review')['turns'][1]['messageId'])->toBe(chat()->snapshot('lost-review')['messages'][1]['id'])->and($write->writes)->toBe(1);
    expect(fn () => chat()->applyStagedWrite('lost-review', 'lost-review'))->toThrow(ChatException::class, 'approval.state');
    expect($write->writes)->toBe(1);
})->with('stores');

it('publishes no illegal park or held row when the parking callback ends the turn', function (string $store): void {
    reviewStore($store);
    bindHost()->backend(reviewBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval()]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    app('events')->listen(\FancyChat\Events\ChatTurnParking::class, function (): void {
        http('POST', '/fancy-chat/threads/park-guard/cancel', ['mode' => 'stop'], 'human:u_1');
    });
    http('POST', '/fancy-chat/threads/park-guard/messages', textMessage('go'), 'human:u_1');
    $events = chat()->store()->after('park-guard', 0, 100);
    expect(chat()->snapshot('park-guard')['illegal'])->toBe(0)->and(chat()->snapshot('park-guard')['approvals'])->toBe([]);
    expect(array_filter($events, fn (array $e): bool => $e['type'] === 'turn.transition' && ($e['data']['action'] ?? null) === 'park'))->toBe([]);
})->with('stores');

it('refuses a previously approved public application after stop even without pending approvals', function (string $store): void {
    reviewStore($store);
    Queue::fake();
    bindHost()->backend(reviewBackend(fn (): array => []));
    http('POST', '/fancy-chat/threads/ended-application/messages', textMessage('go'), 'human:u_1');
    chat()->append('ended-application', ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval('approved-before-stop', true)]]);
    $actor = ['kind' => 'human', 'id' => 'u_1'];
    chat()->append('ended-application', ['type' => 'approval.decided', 'actor' => $actor, 'data' => ['approvalId' => 'approved-before-stop', 'optionId' => 'yes', 'decision' => 'approve', 'decidedBy' => $actor]]);
    http('POST', '/fancy-chat/threads/ended-application/cancel', ['mode' => 'stop'], 'human:u_1');
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('review-write', $write);
    expect(fn () => chat()->applyStagedWrite('ended-application', 'approved-before-stop'))->toThrow(ChatException::class, 'approval.state');
    expect($write->writes)->toBe(0);
})->with('stores');

it('collects global execution expiry before acquiring a dispatch thread lock', function (string $store): void {
    $observed = reviewStore($store);
    Queue::fake();
    bindHost()->backend(reviewBackend(fn (): array => []));
    http('POST', '/fancy-chat/threads/expiry-order/messages', textMessage('go'), 'human:u_1');
    $expiry = array_values(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'expireExecutions'));
    expect($expiry)->toHaveCount(1)->and($expiry[0]['depth'])->toBe(0);
})->with('stores');

it('distinguishes an executing backend from an unrelated queued ticket', function (string $store): void {
    reviewStore($store);
    $duringStop = null;
    bindHost()->backend(reviewBackend(function (TurnInput $input) use (&$duringStop): iterable {
        chat()->store()->issueExecution('run:other-thread', 'another-thread', $input->turnId, TestClock::$now + 100);
        chat()->store()->issueExecution('run:other-turn', $input->threadId, 'another-turn', TestClock::$now + 100);
        http('POST', '/fancy-chat/threads/active-review/cancel', ['mode' => 'stop'], 'human:u_1');
        $duringStop = chat()->snapshot('active-review')['turns'][0]['state'];
        yield ['type' => 'usage', 'data' => []];
    }, 'unsupported'));
    http('POST', '/fancy-chat/threads/active-review/messages', textMessage('go'), 'human:u_1');
    expect($duringStop)->toBe('cancelling')->and(chat()->snapshot('active-review')['turns'][0]['outcome'])->toBe('cancelled');
})->with('stores');

it('does not issue another execution cleanup per already settled turn on each reap', function (string $store): void {
    $observed = reviewStore($store, ['fancy-chat.reaper.timeout_ms' => 1]);
    bindHost()->backend(reviewBackend(fn (): array => []));
    http('POST', '/fancy-chat/threads/retired-review/messages', textMessage('go'), 'human:u_1');
    $observed->trace = [];
    tick(2);
    expect(chat()->reap())->toBe(0);
    expect(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'retireExecutions'))->toBe([]);
})->with('stores');

it('resumes after the host later completes an approved public application', function (string $store): void {
    reviewStore($store);
    Queue::fake();
    bindHost()->backend(reviewBackend(function (): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => reviewApproval('later-apply', true)]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/later-apply/messages', textMessage('go'), 'human:u_1');
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    $turn = chat()->snapshot('later-apply')['turns'][0]['turnId'];
    $actor = ['kind' => 'human', 'id' => 'u_1'];
    chat()->append('later-apply', ['type' => 'approval.decided', 'turnId' => $turn, 'actor' => $actor,
        'data' => ['approvalId' => 'later-apply', 'optionId' => 'yes', 'decision' => 'approve', 'decidedBy' => $actor]]);
    expect(chat()->snapshot('later-apply')['turns'][0]['state'])->toBe('awaiting-human');
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('review-write', $write);
    chat()->applyStagedWrite('later-apply', 'later-apply');
    expect($write->writes)->toBe(1)->and(chat()->snapshot('later-apply')['turns'][0]['state'])->toBe('running')
        ->and(Queue::pushed(RunTurn::class))->toHaveCount(2);
})->with('stores');
