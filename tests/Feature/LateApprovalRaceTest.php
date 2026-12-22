<?php

declare(strict_types=1);

use FancyChat\Tests\Support\ScriptedBackend;

it('cannot publish an actionable approval after the stop already committed', function (): void {
    chatApp(['fancy-chat.store' => 'database']);
    $armed = false;
    $fired = false;
    $write = new CountingWrite;
    bindHost()->stagedWrite('late-write', $write)->backend(new ScriptedBackend(function () use (&$armed): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'late-approval', 'title' => 'Apply?', 'stagedWrite' => 'late-write', 'options' => [['id' => 'yes', 'kind' => 'allow-once', 'label' => 'Yes']]]]];
        $armed = true;
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    app('db')->listen(function ($query) use (&$armed, &$fired): void {
        if (!$armed || $fired || !str_starts_with($query->sql, 'select') || !str_contains($query->sql, 'fancy_chat_events')) return;
        $armed = false;
        $fired = true;
        expect(http('POST', '/fancy-chat/threads/late-approval-review/cancel', ['mode' => 'stop'], 'human:u_1')['body']['outcome'])->toBe('ok');
    });
    expect(http('POST', '/fancy-chat/threads/late-approval-review/messages', textMessage('go'), 'human:u_1')['status'])->toBe(201);
    $beforeDecision = chat()->snapshot('late-approval-review');
    $decision = http('POST', '/fancy-chat/approvals/late-approval/decision', ['optionId' => 'yes'], 'human:u_1');
    $events = chat()->store()->after('late-approval-review', 0, 100);
    expect($fired)->toBeTrue()->and($beforeDecision['turns'][0]['outcome'])->toBe('cancelled')
        ->and($decision['status'])->toBeIn([404, 409])->and($write->applied)->toBe([]);
});
