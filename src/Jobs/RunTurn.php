<?php

declare(strict_types=1);

namespace FancyChat\Jobs;

use FancyChat\Backend\TurnInput;
use FancyChat\FancyChat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Runs one turn (or resumes one) on the host's backend. Queued, so a request
 * returns as soon as the message is in the log; the client watches the turn
 * arrive over SSE or long-poll. The host binds its backend in a service
 * provider, so a queue worker has it too.
 */
final class RunTurn implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** Seconds a worker may spend on one turn (`fancy-chat.queue.timeout`, default 600). */
    public int $timeout;

    /**
     * Attempts (`fancy-chat.queue.tries`, default 1). They cover a worker that dies
     * before it takes the job. A turn that began is never run again, whatever this
     * says: it may already have run tools. The reaper ends it.
     */
    public int $tries;

    /** Lets the job run once. Null on a job an older version queued. */
    public ?string $ticket = null;

    /** @param  array<string, mixed>  $input  a TurnInput as an array */
    public function __construct(public array $input, ?string $ticket = null)
    {
        $this->ticket = $ticket;
        $this->timeout = max(1, (int) config('fancy-chat.queue.timeout', 600));
        $this->tries = max(1, (int) config('fancy-chat.queue.tries', 1));
    }

    public function handle(FancyChat $chat): void
    {
        $chat->runTurn(TurnInput::fromArray($this->input), $this->ticket);
    }
}
