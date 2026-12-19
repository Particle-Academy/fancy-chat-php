<?php

declare(strict_types=1);

namespace FancyChat\Tests\Harness;

use FancyChat\Prism\HarnessBackend;
use FancyChat\Tests\Harness\Support\FakeSession;
use Prism\Harness\Subagents\RunContext;

/** The announced Harness0.27 wire shape; no unpublished runtime is installed. */
function malformedToolStep(?RunContext $context): array
{
    return ['contractVersion' => 'g282.4', 'runId' => 'run_1', 'parentRunId' => null, 'rootRunId' => 'run_1',
        'turnId' => $context?->turnId, 'seq' => 1, 'at' => '2026-12-19T05:00:00.000000Z', 'type' => 'tool_call',
        'toolCallId' => 'tc_bad', 'name' => 'lookup', 'args' => null, 'argumentsMalformed' => true,
        'startedAt' => '2026-12-19T05:00:00.000000Z'];
}

it('retains a g282.4 malformed call and its result as unavailable without fabricating a tool row', function (): void {
    host(backendFor(new FakeSession(fn (string $prompt, ?RunContext $context): array => [
        malformedToolStep($context),
        ...runSteps($context, [['tool_result', ['toolCallId' => 'tc_bad', 'ok' => false, 'refused' => true,
            'error' => ['code' => 'invalid_tool_arguments', 'message' => 'Arguments could not be parsed.']]]], from: 2),
        ...runSteps($context, [['text', ['delta' => 'Still here.']]], from: 3),
    ])));
    say('go');

    expect(lastTurn()['outcome'])->toBe('completed');
    $unavailable = only([HarnessBackend::EXTENSION.'.tool-call-arguments-unavailable']);
    expect($unavailable)->toHaveCount(1)
        ->and($unavailable[0]['data']['toolCallId'])->toBe('tc_bad')
        ->and($unavailable[0]['data']['name'])->toBe('lookup')
        ->and($unavailable[0]['data'])->toHaveKey('args', null)
        ->and($unavailable[0]['data']['argumentsMalformed'])->toBeTrue()
        ->and($unavailable[0]['data']['harness']['seq'])->toBe(1);
    expect(only(['tool.called', 'tool.result']))->toBe([])
        ->and(chat()->snapshot('t_1')['tools'])->toBe([]);
    $results = only([HarnessBackend::EXTENSION.'.tool-result']);
    expect($results)->toHaveCount(1)
        ->and($results[0]['data']['toolCallId'])->toBe('tc_bad')
        ->and($results[0]['data']['outcome'])->toBe('refusal');
    $assistant = array_values(array_filter(chat()->snapshot('t_1')['messages'], fn (array $m): bool => $m['role'] === 'assistant'));
    expect($assistant[0]['parts'][0])->toMatchArray(['kind' => 'text', 'format' => 'plain', 'text' => 'Arguments unavailable for tool call lookup.'])
        ->and($assistant[1]['parts'][0]['text'])->toBe('Still here.');
    $poll = http('GET', '/fancy-chat/threads/t_1/events/poll?after=0&wait=0');
    expect($poll['status'])->toBe(200);
    $replayed = array_values(array_filter($poll['body']['events'], fn (array $event): bool => $event['type'] === HarnessBackend::EXTENSION.'.tool-call-arguments-unavailable'));
    expect($replayed)->toHaveCount(1)->and($replayed[0]['data'])->toHaveKey('args', null);
});

it('still refuses g282.4 on every non-tool-call step', function (string $type): void {
    host(backendFor(new FakeSession(fn (string $prompt, ?RunContext $context): array => [
        array_replace(malformedToolStep($context), ['type' => $type, 'delta' => 'DO NOT RENDER']),
        ...runSteps($context, [['text', ['delta' => 'DO NOT CONTINUE']]], from: 2),
    ])));
    say('go');

    expect(lastTurn()['outcome'])->toBe('failed')
        ->and(lastTurn()['reason'])->toBe('harness.contract-version: got "g282.4", this adapter reads "g282.1"')
        ->and(json_encode(events()))->not->toContain('DO NOT RENDER')->not->toContain('DO NOT CONTINUE');
})->with(['text', 'thinking', 'tool_result', 'step_start', 'step_finish', 'approval_request', 'decision_recorded', 'error']);

it('leaves g282.1 tool calls and valid empty arguments unchanged', function (): void {
    host(backendFor(new FakeSession(fn (string $prompt, ?RunContext $context): array => runSteps($context, [
        ['tool_call', ['toolCallId' => 'tc_valid', 'name' => 'list', 'args' => (object) []]],
    ]))));
    say('go');

    expect(lastTurn()['outcome'])->toBe('completed')
        ->and(only(['tool.called']))->toHaveCount(1)
        ->and(chat()->snapshot('t_1')['tools'][0]['args'])->toBe([])
        ->and(only([HarnessBackend::EXTENSION.'.tool-call-arguments-unavailable']))->toBe([]);
});

it('does not turn unavailable arguments into an approvable empty call', function (): void {
    host(backendFor(new FakeSession(fn (string $prompt, ?RunContext $context): array => [
        malformedToolStep($context),
        ...runSteps($context, [['approval_request', ['toolCallId' => 'tc_bad', 'approvalId' => 'ap_bad']]], from: 2),
    ])));
    say('go');

    expect(lastTurn()['outcome'])->toBe('failed')
        ->and(lastTurn()['reason'])->toBe('harness.approval-arguments-unavailable')
        ->and(only(['approval.requested']))->toBe([])
        ->and(chat()->snapshot('t_1')['approvals'])->toBe([])
        ->and(chat()->snapshot('t_1')['tools'])->toBe([]);
});

it('keeps the unavailable status as plain text even when the tool name contains markup', function (): void {
    host(backendFor(new FakeSession(fn (string $prompt, ?RunContext $context): array => [
        array_replace(malformedToolStep($context), ['name' => '<script>no()</script>']),
    ])));
    say('go');

    $assistant = array_values(array_filter(chat()->snapshot('t_1')['messages'], fn (array $m): bool => $m['role'] === 'assistant'));
    expect($assistant[0]['parts'][0])->toMatchArray(['kind' => 'text', 'format' => 'plain', 'text' => 'Arguments unavailable for tool call <script>no()</script>.'])
        ->and(chat()->snapshot('t_1')['tools'])->toBe([]);
});

it('does not fabricate an empty object for an unusable g282.4 argument shape', function (mixed $args): void {
    host(backendFor(new FakeSession(fn (string $prompt, ?RunContext $context): array => [
        array_replace(malformedToolStep($context), ['args' => $args, 'argumentsMalformed' => false]),
    ])));
    say('go');

    expect(lastTurn()['outcome'])->toBe('completed')
        ->and(only([HarnessBackend::EXTENSION.'.tool-call-arguments-unavailable']))->toHaveCount(1)
        ->and(only(['tool.called']))->toBe([])
        ->and(chat()->snapshot('t_1')['tools'])->toBe([]);
})->with([[null], [false], [13], ['not parsed'], [['not', 'an', 'object']]]);
