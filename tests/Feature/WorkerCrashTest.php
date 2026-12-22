<?php

declare(strict_types=1);

use FancyChat\Backend\TurnInput;
use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Support\Facades\Queue;

it('does not repeat a resumed tool after a worker exits mid-turn', function (bool $legacy): void {
    $root = sys_get_temp_dir().'/fancy-chat-crash-'.uniqid(more_entropy: true);
    mkdir($root);
    register_shutdown_function(function () use ($root): void {
        foreach (glob($root.'/*') ?: [] as $file) {
            if (is_file($file)) { unlink($file); }
        }
        rmdir($root);
    });
    $db = $root.'/state.sqlite';
    touch($db);
    chatApp(['fancy-chat.store' => 'database', 'fancy-chat.reaper.timeout_ms' => 1000], $db);
    Queue::fake();
    bindHost()->backend(new ScriptedBackend(function (TurnInput $input): iterable {
        yield ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => 'crash-ap', 'title' => 'Go?', 'options' => [['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once']]]]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    }));
    expect(http('POST', '/fancy-chat/threads/crash-review/messages', textMessage('go'), 'human:u_1')['status'])->toBe(201);
    Queue::pushed(RunTurn::class)->first()->handle(chat());
    expect(http('POST', '/fancy-chat/approvals/crash-ap/decision', ['optionId' => 'yes'], 'human:u_1')['status'])->toBe(200);
    $job = Queue::pushed(RunTurn::class)->last();
    if ($legacy) {
        unset($job->ticket);
    }
    file_put_contents($root.'/job.bin', serialize($job));
    $exits = [];
    foreach (['crash', 'redelivery'] as $mode) {
        $pipes = [];
        $proc = proc_open([PHP_BINARY, dirname(__DIR__).'/Support/crash-worker.php', $db, $root.'/job.bin', $root.'/effects.txt', $mode], [1 => ['file', $root.'/'.$mode.'.out', 'w'], 2 => ['file', $root.'/'.$mode.'.err', 'w']], $pipes);
        $exits[] = proc_close($proc);
    }
    expect($exits)->toBe($legacy ? [0, 0] : [73, 0]);
    $beforeReap = chat()->snapshot('crash-review');
    tick(1001);
    $reaped = chat()->reap();
    $afterReap = chat()->snapshot('crash-review');
    $effects = is_file($root.'/effects.txt') ? count(file($root.'/effects.txt', FILE_IGNORE_NEW_LINES)) : 0;
    expect($effects)->toBe($legacy ? 0 : 1);
    if (!$legacy) {
        expect($reaped)->toBe(1)->and($afterReap['turns'][0])->toMatchArray(['state' => 'settled', 'outcome' => 'failed', 'reason' => 'stalled']);
    }
})->with([false, true]);
