<?php

declare(strict_types=1);

use FancyChat\Backend\TurnInput;
use FancyChat\Contract\Projection;
use FancyChat\FancyChat;
use FancyChat\Tests\Support\ScriptedBackend;

function backendWithActorLabel(array $actor): ScriptedBackend
{
    return new ScriptedBackend(function (TurnInput $input) use ($actor): iterable {
        yield ['type' => 'message.created', 'actor' => $actor, 'data' => ['message' => ['id' => 'reply', 'role' => 'assistant', 'parts' => textMessage('Hello')['parts']]]];
        yield ['type' => 'approval.requested', 'actor' => $actor, 'data' => ['approval' => [
            'approvalId' => 'ask_'.$input->turnId, 'title' => 'Continue?',
            'options' => [['id' => 'yes', 'kind' => 'allow-once', 'label' => 'Yes']],
        ]]];
        yield ['type' => 'turn.transition', 'actor' => $actor, 'data' => ['action' => 'park']];
    });
}

it('keeps only kind id and a nonempty string backend label through events and replay', function (string $store, mixed $label, ?string $kept): void {
    chatApp(['fancy-chat.store' => $store]);
    $actor = ['kind' => 'agent', 'id' => 'guide', 'label' => $label, 'avatar' => 'discard', 'permissions' => ['decide' => true]];
    $expected = ['kind' => 'agent', 'id' => 'guide'] + ($kept === null ? [] : ['label' => $kept]);
    bindHost()->backend(backendWithActorLabel($actor));
    expect(http('POST', '/fancy-chat/threads/t_1/messages', textMessage('Hi'), 'human:u_1')['status'])->toBe(201);
    $events = pollAll('t_1');
    $agentEvents = array_values(array_filter($events, fn (array $event): bool => ($event['actor']['id'] ?? null) === 'guide'));
    expect($agentEvents)->toHaveCount(3);
    foreach ($agentEvents as $event) {
        expect($event['actor'])->toBe($expected);
    }
    expect(array_filter($events, fn (array $event): bool => $event['type'] === 'x-fancy-chat.refused'))->toBe([])
        ->and(chat()->snapshot('t_1')['messages'][1]['author'])->toBe($expected)
        ->and(Projection::project($events)['state']['messages'][1]['author'])->toBe($expected);
})->with('stores')->with([
    'name' => ['Guide', 'Guide'], 'unicode' => ['Zoë Example', 'Zoë Example'], 'zero text' => ['0', '0'], 'space' => [' ', ' '],
    'empty' => ['', null], 'number' => [42, null], 'false' => [false, null], 'null' => [null, null],
    'list' => [['name'], null], 'object' => [['name' => 'Guide'], null],
]);

it('leaves a backend actor without a label unchanged', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(backendWithActorLabel(['kind' => 'agent', 'id' => 'guide', 'ignored' => true]));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('Hi'), 'human:u_1');
    expect(chat()->snapshot('t_1')['messages'][1]['author'])->toBe(['kind' => 'agent', 'id' => 'guide']);
})->with('stores');

it('keeps the backend label in checkpoints and a fresh manager', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $actor = ['kind' => 'agent', 'id' => 'guide', 'label' => 'Guide'];
    bindHost()->backend(backendWithActorLabel($actor));
    http('POST', '/fancy-chat/threads/t_1/messages', textMessage('Hi'), 'human:u_1');
    $log = chat()->store();
    $log->prune('t_1', 1);
    expect($log->checkpoint('t_1')['state']['messages'][1]['author'])->toBe($actor)
        ->and(Projection::project(pollAll('t_1'))['state']['messages'][1]['author'])->toBe($actor);
    $fresh = new FancyChat(app(), $log, app('config'));
    expect($fresh->snapshot('t_1')['messages'][1]['author'])->toBe($actor);
})->with('stores');

it('uses kind and id rather than label for queued-message ownership and supersede', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(backendWithActorLabel(['kind' => 'agent', 'id' => 'guide', 'label' => 'Guide']));
    $who = ['kind' => 'human', 'id' => 'owner', 'label' => 'Before'];
    chat()->actor(function () use (&$who): array { return $who; });
    $first = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('First'), 'human:u_1')['body']['messageId'];
    $queued = http('POST', '/fancy-chat/threads/t_1/messages', textMessage('Queued'), 'human:u_1')['body']['messageId'];
    $who['id'] = 'other';
    expect(http('DELETE', '/fancy-chat/threads/t_1/queue/'.$queued, null, 'human:u_1')['status'])->toBe(403)
        ->and(http('POST', '/fancy-chat/threads/t_1/messages', textMessage('Edit') + ['supersedes' => $first], 'human:u_1')['status'])->toBe(422);
    $who = ['kind' => 'human', 'id' => 'owner', 'label' => 'After'];
    expect(http('DELETE', '/fancy-chat/threads/t_1/queue/'.$queued, null, 'human:u_1')['status'])->toBe(200)
        ->and(http('POST', '/fancy-chat/threads/t_1/messages', textMessage('Edit') + ['supersedes' => $first], 'human:u_1')['status'])->toBe(201);
})->with('stores');

it('matches approval actors by kind and id even when display labels differ', function (string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $inputs = [];
    [$id] = parkedApproval($inputs);
    chat()->actor(fn (): array => ['kind' => 'human', 'id' => 'u_1', 'label' => 'Current']);
    expect(http('POST', '/fancy-chat/approvals/'.$id.'/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200);
    $events = pollAll('t_1');
    foreach ($events as &$event) {
        if ($event['type'] === 'approval.decided') {
            $event['data']['decidedBy']['label'] = 'Earlier';
        }
    }
    unset($event);
    expect(Projection::project($events)['approvals'][0]['state'])->toBe('applied');
    foreach (['different id', 'agent kind'] as $fault) {
        $bad = $events;
        foreach ($bad as &$event) {
            if ($event['type'] === 'approval.decided') {
                $event['data']['decidedBy'][$fault === 'different id' ? 'id' : 'kind'] = $fault === 'different id' ? 'other' : 'agent';
            }
        }
        unset($event);
        expect(Projection::project($bad)['illegal'])->toBeGreaterThan(0);
    }
})->with('stores');
