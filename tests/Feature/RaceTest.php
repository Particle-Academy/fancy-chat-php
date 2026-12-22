<?php

declare(strict_types=1);

use FancyChat\Jobs\RunTurn;
use FancyChat\Tests\Support\ScriptedBackend;
use Illuminate\Support\Facades\Queue;

/*
 * Real processes on one database file, doing the same thing at the same moment.
 */

const RACERS = 4;
const ROUNDS = 12;

/** Prepares a database, then runs the scenario in every process. @return list<list<mixed>> by round, each process's answer */
function race(string $scenario, ?Closure $prepare = null): array
{
    $db = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fancy-chat-race-'.uniqid(more_entropy: true).'.sqlite';
    touch($db);
    $connections = chatApp(['fancy-chat.store' => 'database'], $db)->make('db');
    register_shutdown_function(function () use ($connections, $db): void {
        $connections->disconnect();
        array_map(unlink(...), glob($db.'*') ?: []);
    });
    if ($prepare !== null) {
        $prepare($db);
    }
    $start = (string) (microtime(true) * 1000 + 1500);
    $procs = [];
    foreach (range(1, RACERS) as $worker) {
        $pipes = [];
        $proc = proc_open([PHP_BINARY, dirname(__DIR__).'/Support/race-worker.php', $db, $scenario, (string) $worker, (string) ROUNDS, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[] = [$proc, $pipes];
    }
    $answers = [];
    foreach ($procs as [$proc, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        expect(proc_close($proc))->toBe(0, $out.$errors);
        $answers[] = json_decode($out, true, 8, JSON_THROW_ON_ERROR);
    }

    return array_map(fn (int $n): array => array_column($answers, $n), range(0, ROUNDS - 1));
}

/** How many events of the thread are of this type and, when given, action. */
function countEvents(string $thread, string $type, ?string $action = null): int
{
    return count(array_filter(chat()->store()->after($thread, 0, 1000), fn (array $e): bool => $e['type'] === $type && ($action === null || ($e['data']['action'] ?? null) === $action)));
}

it('starts one turn when several messages arrive at once', function (): void {
    $answers = race('send');
    foreach ($answers as $n => $answer) {
        sort($answer);
        expect($answer)->toBe([...array_fill(0, RACERS - 1, 'queued'), 'sent'])->and(countEvents("t_{$n}", 'turn.started'))->toBe(1);
    }
});

it('starts one queued message when several processes end the turn before it', function (): void {
    race('dequeue', function (): void {
        Queue::fake();
        bindHost()->backend(replyBackend());
        for ($n = 0; $n < ROUNDS; $n++) {
            foreach (['one', 'two', 'three', 'four', 'five', 'six'] as $text) {
                http('POST', "/fancy-chat/threads/t_{$n}/messages", textMessage($text), 'human:u_1');
            }
        }
    });
    for ($n = 0; $n < ROUNDS; $n++) {
        $open = array_filter(chat()->snapshot("t_{$n}")['turns'], fn (array $t): bool => $t['state'] !== 'settled');
        expect(count($open))->toBe(1, "thread {$n}");
    }
});

it('runs a job once however often the queue delivers it', function (string $kind): void {
    $answers = race('job', function (string $db) use ($kind): void {
        Queue::fake();
        for ($n = 0; $n < ROUNDS; $n++) {
            bindHost()->backend(asking([['approvalId' => "ap_{$n}"]]));
            http('POST', "/fancy-chat/threads/t_{$n}/messages", textMessage('go'), 'human:u_1');
            $job = Queue::pushed(RunTurn::class)->last();
            if ($kind === 'resume') {
                $job->handle(chat());
                expect(decide("ap_{$n}", 'yes'))->toBe([200, null]);
                $job = Queue::pushed(RunTurn::class)->last();
            }
            file_put_contents("{$db}.job{$n}", serialize($job));
        }
    });
    foreach ($answers as $n => $answer) {
        expect(array_sum($answer))->toBe(1, "thread {$n}")->and(chat()->snapshot("t_{$n}")['turns'][0]['outcome'])->toBe('completed')
            ->and(chat()->snapshot("t_{$n}")['illegal'])->toBe(0);
    }
})->with(['message', 'resume']);

it('gives an approval id to one thread when several raise it at once', function (): void {
    $answers = race('raise');
    foreach ($answers as $n => $answer) {
        $owner = array_search('raised', $answer, true);
        sort($answer);
        expect($answer)->toBe([...array_fill(0, RACERS - 1, 'approval.duplicate'), 'raised']);
        foreach (range(1, RACERS) as $worker) {
            $mine = $worker === $owner + 1;
            expect(count(chat()->snapshot("t_{$n}_{$worker}")['approvals']))->toBe($mine ? 1 : 0)
                ->and(chat()->store()->lastSeq("t_{$n}_{$worker}"))->toBe($mine ? 1 : 0);
        }
        expect(chat()->store()->locate("ap_{$n}"))->toBe('t_'.$n.'_'.($owner + 1));
    }
});

it('announces a settled turn once when several processes settle it', function (): void {
    $answers = race('settle', function (): void {
        for ($n = 0; $n < ROUNDS; $n++) {
            bindHost()->append("t_{$n}", ['type' => 'turn.started', 'data' => ['turnId' => "u_{$n}"]]);
        }
    });
    foreach ($answers as $n => $answer) {
        expect(array_sum($answer))->toBe(1, "thread {$n}");
    }
});
