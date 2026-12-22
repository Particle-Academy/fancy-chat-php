<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use FancyChat\FancyChat;
use FancyChat\Tests\Support\ScriptedBackend;
use FancyChat\Tests\Support\TestApp;

[, $db, $jobFile, $effects, $mode] = $argv;
$app = TestApp::boot(['fancy-chat.store' => 'database', 'queue.default' => 'null', 'queue.connections.null' => ['driver' => 'null']], $db);
$chat = $app->make(FancyChat::class);
$chat->clock(fn (): int => 1_763_200_000_000)->actor(fn (): array => ['kind' => 'human', 'id' => 'u_1'])->access(fn (): bool => true);
$chat->backend(new ScriptedBackend(function () use ($effects, $mode): iterable {
    file_put_contents($effects, "effect\n", FILE_APPEND | LOCK_EX);
    if ($mode === 'crash') {
        exit(73); // End the worker after a tool-like side effect, before any settlement.
    }
    return [];
}));
unserialize((string) file_get_contents($jobFile))->handle($chat);
