<?php

declare(strict_types=1);

use FancyChat\ChatException;
use FancyChat\FancyChat;
use FancyChat\Tests\Support\ObservedStore;
use FancyChat\Tests\Support\ScriptedBackend;
use FancyChat\Tests\Support\SurvivorWrite;
use Illuminate\Support\Facades\Queue;

function survivorStore(string $store): ObservedStore
{
    chatApp(['fancy-chat.store' => $store]);
    $observed = new ObservedStore(chat()->store());
    app()->instance(FancyChat::class, new FancyChat(app(), $observed, app('config')));
    bindHost();
    return $observed;
}

function survivorApproval(string $id = 'survivor-ap'): array
{
    return ['approvalId' => $id, 'title' => 'Apply once?', 'stagedWrite' => 'survivor-write', 'options' => [
        ['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once'],
        ['id' => 'no', 'label' => 'No', 'kind' => 'reject-once'],
    ]];
}

function survivorTurn(string $thread): string
{
    Queue::fake();
    bindHost()->backend(new ScriptedBackend(fn (): array => []));
    expect(http('POST', '/fancy-chat/threads/'.$thread.'/messages', textMessage('go'), 'human:u_1')['status'])->toBe(201);
    return chat()->snapshot($thread)['turns'][0]['turnId'];
}

it('admits one overlapping public decision and performs one staged write on each store', function (string $store): void {
    $observed = survivorStore($store);
    $write = new SurvivorWrite;
    $write->onApply = function () use ($write, $observed): void {
        expect($observed->depth)->toBe(0);
        if ($write->writes === 1) Fiber::suspend('write-started');
    };
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('overlap', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $first = new Fiber(fn (): array => http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1'));
    expect($first->start())->toBe('write-started');
    $second = http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1');
    $first->resume();
    expect($first->getReturn()['status'])->toBe(200)->and($second['status'])->toBe(409)
        ->and($second['body'])->toBe(['error' => 'approval.state'])->and($write->writes)->toBe(1);
    $types = array_count_values(array_column(chat()->store()->after('overlap', 0, 100), 'type'));
    expect($types['approval.decided'] ?? 0)->toBe(1)->and($types['approval.applied'] ?? 0)->toBe(1);
    $applications = array_values(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'claim' && $row['args'][2] === 'applying'));
    expect($applications)->toHaveCount(1)->and($applications[0]['depth'])->toBeGreaterThan(0);
})->with('stores');

it('the actual atomic claim still refuses when the pending projection precheck is deliberately stale', function (string $store): void {
    $observed = survivorStore($store);
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('claim', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $pending = $observed->after('claim', 0, 100);
    expect(http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200);
    $observed->trace = [];
    $fired = false;
    $observed->afterRead = function (string $thread, int $after, int $limit, array $events) use ($observed, $pending, &$fired): array {
        $fired = true;
        $observed->afterRead = null;
        $pending[array_key_last($pending)]['seq'] = $observed->lastSeq($thread);
        return $pending;
    };
    $second = http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1');
    expect($fired)->toBeTrue()->and($second['body'])->toBe(['error' => 'approval.in-flight'])
        ->and($second['status'])->toBe(409)->and($write->writes)->toBe(1);
    $claims = array_values(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'claim'));
    expect($claims)->toHaveCount(1)->and($claims[0]['depth'])->toBeGreaterThan(0);
    expect(array_filter($observed->after('claim', 0, 100), fn (array $event): bool => $event['type'] === 'approval.decided'))->toHaveCount(1);
})->with('stores');

it('cannot apply the public staged write twice while the first decision callback is suspended', function (string $store): void {
    survivorStore($store);
    $write = new SurvivorWrite;
    $write->onApply = function () use ($write): void { if ($write->writes === 1) Fiber::suspend('applying'); };
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('direct-apply', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $first = new Fiber(fn (): array => http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1'));
    expect($first->start())->toBe('applying');
    $refused = null;
    try { chat()->applyStagedWrite('direct-apply', 'survivor-ap'); } catch (ChatException $error) { $refused = $error->error; }
    $first->resume();
    expect($write->writes)->toBe(1)->and($refused)->toBe('approval.in-flight')->and($first->getReturn()['status'])->toBe(200);
    expect(array_filter(chat()->store()->after('direct-apply', 0, 100), fn (array $event): bool => $event['type'] === 'approval.applied'))->toHaveCount(1);
})->with('stores');

it('refuses a duplicate host approval before repeating its preview callback', function (string $store): void {
    survivorStore($store);
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    $event = ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]];
    chat()->append('duplicate-preview', $event);
    $seq = chat()->store()->lastSeq('duplicate-preview');
    expect(fn () => chat()->append('duplicate-preview', $event))->toThrow(ChatException::class, 'approval.duplicate');
    expect($write->previews)->toBe(1)->and(chat()->store()->lastSeq('duplicate-preview'))->toBe($seq);
})->with('stores');

it('retains duplicate question refusal precedence over a malformed outer envelope', function (string $store): void {
    survivorStore($store);
    $event = ['type' => 'question.asked', 'data' => ['question' => ['questionId' => 'same-question', 'prompt' => 'When?', 'fields' => []]]];
    chat()->append('question-error', $event);
    $seq = chat()->store()->lastSeq('question-error');
    $event['actor'] = 'invalid actor shape';
    $error = null;
    try { chat()->append('question-error', $event); } catch (ChatException $failure) { $error = $failure; }
    expect($error)->toBeInstanceOf(ChatException::class)->and($error->error)->toBe('question.duplicate')->and($error->status)->toBe(409)
        ->and(chat()->store()->lastSeq('question-error'))->toBe($seq)->and(chat()->store()->locate('same-question'))->toBe('question-error');
})->with('stores');

it('the final id owner check alone preserves event and index uniqueness after a stale preparation read', function (string $store, string $kind): void {
    $observed = survivorStore($store);
    $record = $kind === 'approval' ? survivorApproval('same-id') : ['questionId' => 'same-id', 'prompt' => 'When?', 'fields' => []];
    $event = ['type' => $kind === 'approval' ? 'approval.requested' : 'question.asked', 'data' => [$kind => $record]];
    chat()->append('original-owner', $event);
    $original = chat()->snapshot('original-owner');
    $observed->trace = [];
    // Bypass only an unlocked preparation read; the real locked ownership
    // checks stay authoritative even when the preparation guard is absent.
    $observed->locateRead = fn (string $id, ?string $owner): ?string => $observed->depth === 0 ? null : $owner;
    expect(fn () => chat()->append('losing-owner', $event))->toThrow(ChatException::class, $kind.'.duplicate');
    $observed->locateRead = null;
    expect($observed->locate('same-id'))->toBe('original-owner')
        ->and(chat()->store()->lastSeq('losing-owner'))->toBe(0)->and(chat()->snapshot('original-owner'))->toBe($original);
    expect(array_filter($observed->trace, fn (array $row): bool => $row['method'] === 'locate' && $row['depth'] > 0))->not->toBe([]);
})->with('stores')->with(['approval', 'question']);

it('a bound terminal host request cannot call its preview or publish a new approval', function (string $store): void {
    survivorStore($store);
    $turn = survivorTurn('closed-host');
    chat()->append('closed-host', ['type' => 'turn.transition', 'data' => ['turnId' => $turn, 'action' => 'start']]);
    chat()->append('closed-host', ['type' => 'turn.settled', 'data' => ['turnId' => $turn, 'action' => 'finish']]);
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    $seq = chat()->store()->lastSeq('closed-host');
    expect(fn () => chat()->append('closed-host', ['type' => 'approval.requested', 'turnId' => $turn, 'data' => ['approval' => survivorApproval()]]))->toThrow(ChatException::class, 'approval.state');
    expect($write->previews)->toBe(0)->and($write->writes)->toBe(0)->and(chat()->store()->lastSeq('closed-host'))->toBe($seq)
        ->and(chat()->store()->locate('survivor-ap'))->toBeNull();
})->with('stores');

it('still applies a standalone host-recorded human decision once and refuses a replay', function (string $store): void {
    survivorStore($store);
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('host-decision', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $actor = ['kind' => 'human', 'id' => 'u_1'];
    chat()->append('host-decision', ['type' => 'approval.decided', 'actor' => $actor, 'data' => [
        'approvalId' => 'survivor-ap', 'decision' => 'approve', 'optionId' => 'yes', 'decidedBy' => $actor,
    ]]);
    chat()->applyStagedWrite('host-decision', 'survivor-ap');
    expect($write->writes)->toBe(1)->and(chat()->snapshot('host-decision')['approvals'][0]['state'])->toBe('applied');
    expect(fn () => chat()->applyStagedWrite('host-decision', 'survivor-ap'))->toThrow(ChatException::class, 'approval.undecided');
    expect($write->writes)->toBe(1);
})->with('stores');

it('does not consume application admission when the host has not registered the write yet', function (string $store): void {
    survivorStore($store);
    chat()->append('late-registration', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $actor = ['kind' => 'human', 'id' => 'u_1'];
    chat()->append('late-registration', ['type' => 'approval.decided', 'actor' => $actor, 'data' => [
        'approvalId' => 'survivor-ap', 'decision' => 'approve', 'optionId' => 'yes', 'decidedBy' => $actor,
    ]]);
    expect(fn () => chat()->applyStagedWrite('late-registration', 'survivor-ap'))->toThrow(ChatException::class, 'approval.staged-write');
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->applyStagedWrite('late-registration', 'survivor-ap');
    expect($write->writes)->toBe(1)->and(chat()->snapshot('late-registration')['approvals'][0]['state'])->toBe('applied');
})->with('stores');

it('a throwing application is recorded once and cannot be retried as another write', function (string $store): void {
    survivorStore($store);
    $write = new SurvivorWrite;
    $write->onApply = function (): void { throw new RuntimeException('controlled write failure'); };
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('failed-write', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $decision = http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1');
    expect($decision['status'])->toBe(200)->and($decision['body']['approval']['error'])->toBe('apply.exception');
    expect(fn () => chat()->applyStagedWrite('failed-write', 'survivor-ap'))->toThrow(ChatException::class, 'approval.undecided');
    expect($write->writes)->toBe(1);
})->with('stores');

it('keeps an uncertain application reservation closed when publishing its outcome fails', function (string $store): void {
    $observed = survivorStore($store);
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('uncertain-apply', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    $actor = ['kind' => 'human', 'id' => 'u_1'];
    chat()->append('uncertain-apply', ['type' => 'approval.decided', 'actor' => $actor, 'data' => [
        'approvalId' => 'survivor-ap', 'decision' => 'approve', 'optionId' => 'yes', 'decidedBy' => $actor,
    ]]);
    $observed->beforeAppend = function (string $thread, array $event): void {
        if ($event['type'] === 'approval.applied') throw new RuntimeException('controlled outcome publication fault');
    };
    expect(fn () => chat()->applyStagedWrite('uncertain-apply', 'survivor-ap'))->toThrow(RuntimeException::class, 'controlled outcome publication fault');
    $observed->beforeAppend = null;
    expect(chat()->snapshot('uncertain-apply')['approvals'][0]['state'])->toBe('approved');
    expect(fn () => chat()->applyStagedWrite('uncertain-apply', 'survivor-ap'))->toThrow(ChatException::class, 'approval.in-flight');
    expect($write->writes)->toBe(1)->and(array_filter($observed->after('uncertain-apply', 0, 100), fn (array $event): bool => $event['type'] === 'approval.applied'))->toBe([]);
})->with('stores');

it('the final locked admission still rejects when preview itself ends the previously open turn', function (string $store): void {
    survivorStore($store);
    $turn = survivorTurn('preview-close');
    $write = new SurvivorWrite;
    $write->onPreview = fn (): array => http('POST', '/fancy-chat/threads/preview-close/cancel', ['mode' => 'stop'], 'human:u_1');
    bindHost()->stagedWrite('survivor-write', $write);
    expect(fn () => chat()->append('preview-close', ['type' => 'approval.requested', 'turnId' => $turn, 'data' => ['approval' => survivorApproval()]]))->toThrow(ChatException::class, 'approval.state');
    expect($write->previews)->toBe(1)->and($write->writes)->toBe(0)->and(chat()->store()->locate('survivor-ap'))->toBeNull();
    expect(array_filter(chat()->store()->after('preview-close', 0, 100), fn (array $event): bool => $event['type'] === 'approval.requested'))->toBe([]);
})->with('stores');

it('a rejected decision retains the public state refusal rather than becoming an in-flight error', function (string $store): void {
    survivorStore($store);
    $write = new SurvivorWrite;
    bindHost()->stagedWrite('survivor-write', $write);
    chat()->append('rejected', ['type' => 'approval.requested', 'data' => ['approval' => survivorApproval()]]);
    expect(http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'no'], 'human:u_1')['status'])->toBe(200);
    $again = http('POST', '/fancy-chat/approvals/survivor-ap/decision', ['optionId' => 'yes'], 'human:u_1');
    expect($again['body'])->toBe(['error' => 'approval.state'])->and($write->writes)->toBe(0);
})->with('stores');
