<?php

declare(strict_types=1);

use FancyChat\Backend\AgentBackend;
use FancyChat\Backend\TurnInput;
use FancyChat\ChatException;
use FancyChat\FancyChat;
use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ObservedStore;
use FancyChat\Tests\Support\SurvivorWrite;
use Illuminate\Support\Facades\Queue;

function decisionReviewStore(string $store, array $config = []): ObservedStore
{
    chatApp(['fancy-chat.store' => $store] + $config);
    $observed = new ObservedStore(chat()->store());
    app()->instance(FancyChat::class, new FancyChat(app(), $observed, app('config')));
    bindHost();
    return $observed;
}

function decisionReviewBackend(Closure $script, string $cancel = 'ok'): AgentBackend
{
    return new class($script, $cancel) implements AgentBackend {
        public function __construct(private Closure $script, private string $cancel) {}
        public function start(TurnInput $input): iterable { return ($this->script)($input); }
        public function capabilities(): array { return ['steering' => false, 'cancel' => true, 'approvals' => true]; }
        public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string { return $this->cancel; }
    };
}

function decisionReviewApproval(string $id, bool $staged = false): array
{
    $approval = ['approvalId' => $id, 'title' => 'Continue?', 'options' => [
        ['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once'],
        ['id' => 'no', 'label' => 'No', 'kind' => 'reject-once'],
    ]];
    if ($staged) $approval['stagedWrite'] = 'review-write';
    return $approval;
}

it('records an ended question answer for the existing client without resuming or writing', function (string $store, string $end): void {
    decisionReviewStore($store, ['fancy-chat.typed_approval.enabled' => true,
        'fancy-chat.typed_approval.phrases' => ['en' => ['approve' => ['yes']]]]);
    $calls = 0;
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('review-write', $write)->backend(decisionReviewBackend(function (TurnInput $input) use (&$calls, $end): iterable {
        if (++$calls === 1) {
            chat()->append($input->threadId, ['type' => 'question.asked', 'turnId' => $input->turnId,
                'data' => ['question' => ['questionId' => 'ended-client-question', 'prompt' => 'When?', 'fields' => []]]]);
            chat()->append($input->threadId, ['type' => 'approval.requested', 'turnId' => $input->turnId,
                'data' => ['approval' => decisionReviewApproval('ended-client-approval', true)]]);
            if ($end === 'stop') yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
            return;
        }
        yield ['type' => 'approval.requested', 'data' => ['approval' => decisionReviewApproval('current-client-approval')]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/ended-client/messages', textMessage('first'), 'human:u_1');
    if ($end === 'stop') http('POST', '/fancy-chat/threads/ended-client/cancel', ['mode' => 'stop'], 'human:u_1');
    http('POST', '/fancy-chat/threads/ended-client/messages', textMessage('second'), 'human:u_1');
    Queue::fake();
    $typed = http('POST', '/fancy-chat/threads/ended-client/messages', textMessage('yes'), 'human:u_1');
    expect($typed['status'])->toBe(201)->and($typed['body']['typedDecision']['approvalId'])->toBe('current-client-approval');
    $jobs = Queue::pushed(RunTurn::class)->count();
    $beforeSeq = chat()->store()->lastSeq('ended-client');
    $answered = http('POST', '/fancy-chat/questions/ended-client-question/answer', ['values' => []], 'human:u_1');
    expect($answered['status'])->toBe(200)->and($answered['body']['question']['state'])->toBe('answered')
        ->and(chat()->snapshot('ended-client')['questions'][0]['state'])->toBe('answered')
        ->and(chat()->snapshot('ended-client')['turns'][0]['state'])->toBe('settled')
        ->and(chat()->snapshot('ended-client')['illegal'])->toBe(0)
        ->and(chat()->store()->lastSeq('ended-client'))->toBe($beforeSeq + 1)
        ->and($calls)->toBe(2)->and($write->writes)->toBe(0)
        ->and(Queue::pushed(RunTurn::class))->toHaveCount($jobs);
    expect(http('POST', '/fancy-chat/questions/ended-client-question/answer', ['values' => []], 'human:u_1')['status'])->toBe(409);
    expect(http('POST', '/fancy-chat/approvals/ended-client-approval/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(409);
})->with('stores')->with(['finish', 'stop']);

it('resumes exactly once after a staged decision on sync and queued drivers', function (string $store, string $driver): void {
    decisionReviewStore($store);
    if ($driver === 'queued') Queue::fake();
    $calls = 0;
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('review-write', $write)->backend(decisionReviewBackend(function () use (&$calls): iterable {
        if (++$calls === 1) yield ['type' => 'approval.requested', 'data' => ['approval' => decisionReviewApproval('single-resume', true)]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/single-resume/messages', textMessage('go'), 'human:u_1');
    if ($driver === 'queued') {
        Queue::pushed(RunTurn::class)->first()->handle(chat());
        Queue::fake();
    }
    $decided = http('POST', '/fancy-chat/approvals/single-resume/decision', ['optionId' => 'yes'], 'human:u_1');
    expect($decided['status'])->toBe(200);
    if ($driver === 'queued') {
        expect(Queue::pushed(RunTurn::class))->toHaveCount(1);
        Queue::pushed(RunTurn::class)->first()->handle(chat());
    }
    $resumes = array_filter(chat()->store()->after('single-resume', 0, 100),
        fn (array $event): bool => $event['type'] === 'turn.transition' && ($event['data']['action'] ?? null) === 'resume');
    expect($calls)->toBe(2)->and($write->writes)->toBe(1)->and($resumes)->toHaveCount(1)
        ->and(chat()->snapshot('single-resume')['approvals'][0]['state'])->toBe('applied');
})->with('stores')->with(['sync', 'queued']);

it('keeps a started job cancelling until return when stop or truncate gets no remote confirmation', function (string $store, string $action, string $cancel): void {
    decisionReviewStore($store, ['fancy-chat.edit_resend.policy' => 'truncate']);
    $calls = 0;
    $inside = false;
    $overlap = false;
    $during = null;
    $response = null;
    bindHost()->backend(decisionReviewBackend(function (TurnInput $input) use (&$calls, &$inside, &$overlap, &$during, &$response, $action): iterable {
        $calls++;
        if ($calls === 1) {
            $inside = true;
            if ($action === 'stop') {
                http('POST', '/fancy-chat/threads/started-review/messages', textMessage('next'), 'human:u_1');
                $response = http('POST', '/fancy-chat/threads/started-review/cancel', ['mode' => 'stop'], 'human:u_1');
            } else {
                $response = http('POST', '/fancy-chat/threads/started-review/messages',
                    textMessage('edited') + ['supersedes' => $input->messageId], 'human:u_1');
            }
            $during = chat()->snapshot('started-review')['turns'][0]['state'];
            $inside = false;
        } else {
            $overlap = $overlap || $inside;
        }
        yield ['type' => 'usage', 'data' => []];
    }, $cancel));
    http('POST', '/fancy-chat/threads/started-review/messages', textMessage('first'), 'human:u_1');
    $state = chat()->snapshot('started-review');
    expect($response['status'])->toBe($action === 'stop' ? 200 : 201)
        ->and($during)->toBe('cancelling')->and($overlap)->toBeFalse()->and($calls)->toBe(2)
        ->and($state['turns'][0]['outcome'])->toBe('cancelled')->and($state['turns'][1]['state'])->toBe('settled');
})->with('stores')->with(['stop', 'truncate'])->with(['no-turn', 'not-running']);

it('records an unregistered staged writer failure immediately and resumes once', function (string $store, string $driver): void {
    decisionReviewStore($store);
    if ($driver === 'queued') Queue::fake();
    $calls = 0;
    bindHost()->backend(decisionReviewBackend(function () use (&$calls): iterable {
        if (++$calls === 1) yield ['type' => 'approval.requested', 'data' => ['approval' => decisionReviewApproval('missing-writer', true)]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    http('POST', '/fancy-chat/threads/missing-writer/messages', textMessage('go'), 'human:u_1');
    if ($driver === 'queued') {
        Queue::pushed(RunTurn::class)->first()->handle(chat());
        Queue::fake();
    }
    $decided = http('POST', '/fancy-chat/approvals/missing-writer/decision', ['optionId' => 'yes'], 'human:u_1');
    expect($decided['status'])->toBe(200)->and($decided['body']['approval']['state'])->toBe('apply-failed');
    $failed = array_values(array_filter(chat()->store()->after('missing-writer', 0, 100),
        fn (array $event): bool => $event['type'] === 'approval.applied'));
    expect($failed)->toHaveCount(1)->and($failed[0]['data']['ok'])->toBeFalse()
        ->and($failed[0]['data']['error'])->toBe('apply.unregistered');
    if ($driver === 'queued') {
        expect(Queue::pushed(RunTurn::class))->toHaveCount(1);
        Queue::pushed(RunTurn::class)->first()->handle(chat());
    }
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('review-write', $write);
    expect(fn () => chat()->applyStagedWrite('missing-writer', 'missing-writer'))->toThrow(ChatException::class, 'approval.undecided');
    expect($calls)->toBe(2)->and($write->writes)->toBe(0);
})->with('stores')->with(['sync', 'queued']);

it('treats execution cleanup as best effort without admitting an expired ticket', function (string $store, bool $reportThrows): void {
    $observed = decisionReviewStore($store, ['fancy-chat.queue.ticket_ttl_ms' => 10]);
    Queue::fake();
    $calls = 0;
    bindHost()->backend(decisionReviewBackend(function () use (&$calls): array { $calls++; return []; }));
    $observed->beforeExpire = fn () => throw new RuntimeException('controlled cleanup failure');
    if ($reportThrows) {
        $handler = new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(Throwable $error): void { throw new RuntimeException('controlled reporter failure'); }
            public function shouldReport(Throwable $error): bool { return true; }
            public function render($request, Throwable $error): never { throw $error; }
            public function renderForConsole($output, Throwable $error): never { throw $error; }
        };
        app()->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, $handler);
    }
    $error = null;
    $sent = null;
    try {
        $sent = http('POST', '/fancy-chat/threads/expiry-best-effort/messages', textMessage('go'), 'human:u_1');
    } catch (Throwable $failure) {
        $error = $failure->getMessage();
    }
    expect($error)->toBeNull()->and($sent['status'])->toBe(201)->and(Queue::pushed(RunTurn::class))->toHaveCount(1);
    tick(11);
    $before = chat()->snapshot('expiry-best-effort');
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    expect($calls)->toBe(0)->and(chat()->snapshot('expiry-best-effort'))->toBe($before)
        ->and($before['turns'][0]['state'])->toBe('pending');
})->with('stores')->with([false, true]);
