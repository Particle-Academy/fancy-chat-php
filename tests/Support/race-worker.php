<?php

declare(strict_types=1);

/*
 * One of several processes that do the same thing to the same thread at the same
 * moment, against a shared SQLite file. Round N of every process begins at the
 * same instant. Prints one JSON list: what each round answered.
 *
 *     php race-worker.php <sqlite-file> <scenario> <worker> <rounds> <start-ms>
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use FancyChat\Backend\TurnInput;
use FancyChat\ChatException;
use FancyChat\Events\ChatTurnSettled;
use FancyChat\FancyChat;
use FancyChat\Tests\Support\ScriptedBackend;
use FancyChat\Tests\Support\TestApp;
use Illuminate\Http\Request;

[, $db, $scenario, $worker, $rounds, $start] = $argv;

// The queue takes jobs and runs none: what was dispatched stays to be counted in the log.
$app = TestApp::boot(['fancy-chat.store' => 'database', 'queue.default' => 'null', 'queue.connections.null' => ['driver' => 'null']], $db);
$chat = $app->make(FancyChat::class);
$chat->actor(fn (): array => ['kind' => 'human', 'id' => 'u_1'])->access(fn (): bool => true);
$ran = 0;
$chat->backend(new ScriptedBackend(function (TurnInput $input) use (&$ran): iterable {
    $ran++;
    usleep(30000);

    return [];
}));
$announced = 0;
$app['events']->listen(ChatTurnSettled::class, function () use (&$announced): void {
    $announced++;
});

$options = [['id' => 'yes', 'kind' => 'allow-once', 'label' => 'Yes'], ['id' => 'no', 'kind' => 'reject-once', 'label' => 'No']];
$do = [
    'send' => fn (int $n): string => $chat->send(new Request, "t_{$n}", ['parts' => [['id' => 'p', 'kind' => 'text', 'format' => 'plain', 'text' => 'hi']]])['delivery'],
    'dequeue' => function (int $n) use ($chat): string {
        return $chat->cancel(new Request, "t_{$n}", ['mode' => 'stop']);
    },
    'decide' => fn (int $n): string => $chat->decide(new Request, "ap_{$n}_{$worker}", ['optionId' => 'yes'])['approval']['state'],
    'raise' => function (int $n) use ($chat, $worker, $options): string {
        $chat->append("t_{$n}_{$worker}", ['type' => 'approval.requested', 'data' => ['approval' => ['approvalId' => "ap_{$n}", 'title' => 'x', 'options' => $options]]]);

        return 'raised';
    },
    'settle' => function (int $n) use ($chat, &$announced): int {
        $announced = 0;
        $chat->append("t_{$n}", ['type' => 'turn.settled', 'data' => ['turnId' => "u_{$n}", 'action' => 'fail']]);

        return $announced;
    },
    'job' => function (int $n) use ($chat, $db, &$ran): int {
        $ran = 0;
        unserialize((string) file_get_contents("{$db}.job{$n}"))->handle($chat);

        return $ran;
    },
][$scenario];

$answers = [];
for ($n = 0; $n < (int) $rounds; $n++) {
    while (microtime(true) * 1000 < (float) $start + $n * 150) {
        usleep(200);
    }
    try {
        $answers[] = $do($n);
    } catch (ChatException $e) {
        $answers[] = $e->error;
    }
}
echo json_encode($answers, JSON_THROW_ON_ERROR);
