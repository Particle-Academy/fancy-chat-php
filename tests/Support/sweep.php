<?php

declare(strict_types=1);

/*
 * What both sabotage sweeps share: a time limit for each mutation and shards.
 *
 *     php tests/sabotage.php --shard=2/6 --timeout=240
 */

/** The value of `--name=value`, or the default. */
function sweepOption(array $argv, string $name, string $default): string
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, "--{$name}=")) {
            return substr($arg, strlen($name) + 3);
        }
    }

    return $default;
}

/** Every n-th mutation, so each shard gets a mix of quick and slow ones. */
function sweepShard(array $mutations, array $argv): array
{
    $shard = sweepOption($argv, 'shard', '1/1');
    if (preg_match('/^([1-9][0-9]*)\/([1-9][0-9]*)$/D', $shard, $m) !== 1 || (int) $m[1] > (int) $m[2]) {
        fwrite(STDERR, "--shard must be K/N with 1 <= K <= N, got {$shard}\n");
        exit(2);
    }

    return array_values(array_filter($mutations, fn (int $i): bool => $i % (int) $m[2] === (int) $m[1] - 1, ARRAY_FILTER_USE_KEY));
}

/**
 * Runs the suite on the mutated code. Its output goes to a file: a child process
 * the suite leaves behind can hold a pipe open and block the reader for ever.
 *
 * @return int|null the exit code, or null when it was still running at the limit
 */
function sweepRun(string $root, array $env, int $timeoutSeconds): ?int
{
    $log = (string) tempnam(sys_get_temp_dir(), 'sweep');
    $proc = proc_open([PHP_BINARY, $root.'/vendor/bin/pest', '--bail'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $root, $env);
    if ($proc === false) {
        throw new RuntimeException('could not start the test suite');
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + $timeoutSeconds;
    while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
        usleep(50_000);
    }
    $code = $status['running'] ? null : $status['exitcode'];
    if ($code === null) {
        proc_terminate($proc, 9);
    }
    proc_close($proc);
    @unlink($log);

    return $code;
}
