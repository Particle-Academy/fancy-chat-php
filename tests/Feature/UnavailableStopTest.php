<?php

declare(strict_types=1);

use FancyChat\Backend\AgentBackend;
use FancyChat\Backend\TurnInput;

it('locally stops a parked turn even when backend cancellation is unavailable', function (string $mode, string $store): void {
    chatApp(['fancy-chat.store' => $store]);
    $write = new CountingWrite;
    bindHost()->stagedWrite('private-write', $write)->backend(new class($mode) implements AgentBackend {
        public function __construct(private string $mode) {}
        public function capabilities(): array
        {
            return ['steering' => false, 'cancel' => $this->mode !== 'unsupported-capability', 'approvals' => true];
        }
        public function start(TurnInput $input): iterable
        {
            yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'stop-review', 'title' => 'Apply?', 'stagedWrite' => 'private-write', 'options' => [['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once']]]]];
            yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
        }
        public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
        {
            if ($this->mode === 'throws') {
                throw new RuntimeException('private synthetic transport failure');
            }
            return $this->mode === 'ok' ? 'ok' : 'unsupported';
        }
    });
    expect(http('POST', '/fancy-chat/threads/stop-review/messages', textMessage('go'), 'human:u_1')['status'])->toBe(201);
    $error = null;
    $outcome = null;
    try {
        $outcome = http('POST', '/fancy-chat/threads/stop-review/cancel', ['mode' => 'stop'], 'human:u_1');
    } catch (Throwable $e) {
        $error = $e::class;
    }
    $beforeDecision = chat()->snapshot('stop-review');
    $decision = http('POST', '/fancy-chat/approvals/stop-review/decision', ['optionId' => 'yes'], 'human:u_1');
    expect($beforeDecision['turns'][0]['state'])->toBe('settled')
        ->and($beforeDecision['approvals'][0]['state'])->toBe('withdrawn')
        ->and($decision['status'])->toBe(409)->and($write->applied)->toBe([]);
})->with(['ok', 'unsupported-result', 'unsupported-capability', 'throws'])->with('stores');

it('discards output after local stop intent while a running backend cannot confirm it', function (string $store, bool $throws): void {
    chatApp(['fancy-chat.store' => $store]);
    bindHost()->backend(new class($throws) implements AgentBackend {
        public function __construct(private bool $throws) {}
        public function capabilities(): array
        {
            return ['steering' => false, 'cancel' => $this->throws, 'approvals' => true];
        }
        public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
        {
            throw new RuntimeException('Synthetic transport failure');
        }
        public function start(TurnInput $input): iterable
        {
            $stopped = http('POST', '/fancy-chat/threads/running-stop/cancel', ['mode' => 'interrupt'], 'human:u_1');
            expect($stopped['body']['outcome'])->toBe($this->throws ? 'uncertain' : 'unsupported');
            yield ['type' => 'message.created', 'data' => ['message' => ['id' => 'late', 'role' => 'assistant', 'parts' => textMessage('late')['parts']]]];
        }
    });
    http('POST', '/fancy-chat/threads/running-stop/messages', textMessage('go'), 'human:u_1');
    $state = chat()->snapshot('running-stop');
    expect($state['turns'][0]['outcome'])->toBe('interrupted')->and(array_column($state['messages'], 'id'))->not->toContain('late')
        ->and($state['illegal'])->toBe(0);
})->with('stores')->with([false, true]);
