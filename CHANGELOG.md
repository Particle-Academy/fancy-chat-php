# Changelog

All notable changes to this project are documented here, in
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format.

**This package is pre-1.0, so breaking changes land in MINOR releases.** The
version number is not a stability promise until 1.0; read the entry.

## [Unreleased]

## [0.6.1] - 2026-12-27

### Fixed

- Keep a backend agent's non-empty string actor label in events and message
  snapshots, including replay and checkpoints. Empty/non-string labels and
  unknown actor fields remain omitted. Ownership and approvals still use kind
  and id, and actors without labels keep the same shape.

### Added

- Native client-boundary controls for message roles, display parts, nested
  metadata, imported text, edits of pending-approval owners and stored decisions. These use real
  chat routes and Harness sessions with scripted provider HTTP streams.

## [0.6.0] - 2026-12-22

### Upgrading from 0.5

This release fixes security problems in approvals, stops and queued turns, so
upgrade soon. In this order:

1. Pause incoming chat requests and stop the queue workers.
2. Update the package and run `php artisan migrate`. No job may be dispatched
   before the migration has run.
3. Check that every staged write your agent can propose has its writer registered.
   Approving one without a writer now fails that write at once
   (`apply.unregistered`).
4. Schedule `fancy-chat:reap` if you have not. It ends abandoned turns and removes
   expired tickets.
5. Restart the workers and take requests again. Do not replay jobs queued before
   the upgrade: they refuse with `queue.ticket-missing`, the reaper ends their
   turns, and a person can retry them.
6. An approval that 0.5 left pending on a turn that has ended answers
   `approval.state` (409), and clients keep offering it before later ones. Clear it
   by appending an `approval.withdrawn` event to its thread.
7. Only with a thread store of your own: it keeps working. Implement the optional
   `LocksThreads`, `ExecutionTickets` and `PendingExecutions` to get the same
   guarantees as the built-in stores.

### Added

- Support the announced Prism Harness 0.27 `g282.4` contract for `tool_call`
  steps only. Other steps still require `g282.1`; unknown versions still fail
  the turn before rendering anything from that step.
- Preserve a tool call with unavailable arguments as
  `x-fancy-chat-prism.tool-call-arguments-unavailable`, with its call id, name,
  `args: null` and `argumentsMalformed: true`. Its result stays in the same
  extension namespace. A plain-text message says that arguments are unavailable,
  so existing clients show the status without needing a new core wire shape.

### Fixed

- A cancelled resume that is still queued, and a truncated message whose job
  has not started, settle without waiting for a backend run that does not
  exist. Unsupported or throwing cancellation cannot strand the edited
  message. A job arriving after a stop settles the cancellation and advances
  the queue without entering the backend.
- Settlement withdraws pending approvals and retires bound questions from
  server action selection in the same thread transaction. A valid human answer
  to an ended question returns 200 and records the answer without a resume or
  write, so existing clients can clear it. Ended approvals still refuse, and
  ended questions cannot block typed approval of later work.
- A staged decision resumes once on synchronous and queued drivers. Missing
  registered writers immediately record apply-failed (apply.unregistered) and
  release the turn rather than waiting on the reaper.
- A running job is not settled by a remote no-turn/not-running response.
  Unstarted jobs still settle immediately; active jobs wait for confirmed
  cancellation, return or reaping, preventing overlap with the next turn.
- A turn waits for its approved staged writes to finish before resuming.
  Success and failure release the wait; an uncertain or lost application stays
  closed against repeated writes and is bounded by `reaper.timeout_ms` when
  the reaper is scheduled, even with `reaper.include_parked` off.
- The execution-ticket migration uses `fancy-chat.connection` in both
  directions. Global execution expiry runs outside the dispatch thread lock,
  avoiding cross-thread expiry locking while holding that thread on MySQL.
  Collection and exception-reporting failures no longer fail a send; each
  ticket still enforces its expiry when claimed.

- **0.6.0: reserve staged-write application before calling the host.** Overlapping
  public application calls cannot repeat a write already being applied by a
  decision. The reservation and fresh approval read share the thread lock;
  callbacks run after it is released. An uncertain outcome publication keeps
  the reservation closed for explicit reconciliation. Requests already bound
  to a terminal turn refuse before calling a preview, while the final locked
  check still rejects a turn that ends during preview.

- **0.6.0: terminal turns cannot publish or authorize late approvals.** Backend
  event publication, a held approval batch and its park, and human decision
  admission now recheck the turn under the same thread lock as their write.
  Parking and preview callbacks run before that check. Settlement listeners run
  after the lock is released. A host approval bound to a completed, stopped or
  reaped turn answers `approval.state` (409); an unbound host approval remains
  usable. **What to do:** create a new approval for new work instead of deciding
  an ended turn's old approval.
- **0.6.0: local stop intent is authoritative when remote cancellation is
  unavailable or throws.** Pending and parked turns settle, and their approvals
  are withdrawn. A running turn discards later output immediately and settles
  when the backend returns or the reaper ends it. The cancellation response still
  reports the remote outcome (`unsupported` or `uncertain` where appropriate).
- **0.6.0: a queued message survives expiry of the approval ahead of it.** Expiry
  and stale-turn settlement complete as one locked batch, before the next queued
  message is opened or dispatched.
- **BREAKING in 0.6.0: pre-upgrade jobs without an execution ticket refuse.** They
  record `queue.ticket-missing` and never enter the backend, including resume
  jobs redelivered after a worker crash. **What to do:** stop and restart queue
  workers when upgrading, run the new migration before dispatching jobs, and
  schedule `fancy-chat:reap` to settle abandoned turns. Do not replay old jobs by
  inventing new tickets; a person may retry the resulting failed turn.
- **0.6.0: execution tickets have a bounded lifetime in both built-in stores.**
  A successful claim deletes its row atomically, so redelivery still refuses
  without permanent tombstones. Settlement retires that turn's remaining run
  and cancellation rows. Waiting tickets expire after configurable
  `queue.ticket_ttl_ms` (default 86,400,000 ms); dispatch and the reaper collect
  expired tickets and pre-upgrade run rows. Approval and question routing rows
  are retained. **Custom stores:** implement the optional `ExecutionTickets`
  interface for this lifecycle; the existing `ThreadEventStore` interface is
  unchanged and its fallback keeps the prior one-use claim semantics.
- **A thread that could no longer be read is readable again.** An event could be stored
  that nested deeper than the server could send back, and every read of its thread then
  failed. Such threads read normally once you upgrade; nothing is lost and there is
  nothing to run. New events and parts may nest at most 500 levels: a message is refused
  with `part.shape` or `event.data` (422), and a backend's event is refused like any other
  invalid one. **What to do:** nothing.
- **BREAKING: an approval's `expiresAt` is enforced.** It was stored and shown, and a
  decision after it was still taken. Now `approval.expired` (409) is the answer, the
  approval becomes `expired`, and a turn parked on it ends as failed with the reason
  `approval.expired` so the next message can start. The next message, or
  `fancy-chat:reap`, does the same when nobody clicks. A deadline that is not an ISO 8601
  timestamp with a zone is refused (`approval.record`). **What to do:** nothing, unless you
  set `expiresAt` and count on late decisions: then set a later one, or leave it out.
- **BREAKING for some custom backends: a backend can no longer write as a person.** Its
  `message.created` is refused with `message.author` when it names an author that is not an
  agent, the role `user`, the delivery `queued`, or a message to supersede; so is any
  change to a message a person wrote. The refusal is recorded in the thread and the turn
  goes on. **What to do:** nothing with `HarnessBackend`. If your own backend wrote such
  messages, append them from the host with `FancyChat::append()`, which is unchanged.
- **A queued message its author replaced, or that was retracted, is no longer sent to the
  agent.** It becomes `dropped` and gives up its place in the queue, under both
  `edit_resend` policies. Messages an older version left queued are dropped when their
  turn comes. **What to do:** nothing.
- **BREAKING: an approval may not use one option id twice.** A decision names an option by
  its id alone, so a repeated id did not say what the person chose. Such an approval is
  refused with `approval.record` (422), and one already waiting takes no decision by that id
  (`approval.option`). **What to do:** nothing, unless you build `options` yourself with a
  repeated id: give each its own.
- **An approval can no longer be decided once the reaper ended its turn.** With
  `reaper.include_parked` on, the reaper now withdraws the turn's pending approvals, and
  one an older version left pending answers `approval.state` (409). **What to do:** clear
  leftovers as in step 6 of "Upgrading from 0.5".
- **A value JSON cannot hold no longer passes the size limits.** A number too large to
  represent, or text that is not UTF-8, is refused: `part.shape` or `event.data` (422) for
  a request, a recorded refusal for a backend's event, whose turn now goes on where it
  used to fail. **What to do:** nothing.
- **BREAKING for some custom backends: `undo.*` and `x-fancy-chat.*` events are the
  server's.** From a backend they are refused with `backend.type`; an undo window could
  otherwise look closed while it was open. **What to do:** nothing with `HarnessBackend`.
  Open an undo with `FancyChat::openUndo()`, and give your own events your own prefix,
  such as `x-acme.`.
- **A stopped turn always ends, and nothing it says afterwards is shown.** When the
  backend could not confirm a stop, the turn stayed `cancelling`; now it settles as
  `cancelled` or `interrupted` when its run ends, and the next queued message starts. A
  parked turn has nothing running, so a stop ends it at once, whatever `outcome` reports. Once a
  stop is confirmed, what the run still emits is discarded; a run whose turn was reaped is
  let go. A thread already stuck in `cancelling` is ended by `fancy-chat:reap`. **What to
  do:** nothing.
- **A line break at the end of a thread id is refused** (`thread.id`, 422), as any other
  character outside the allowed set. Event types, part kinds and timestamps are read the
  same way, as fancy-chat-js reads them. **What to do:** nothing.
- **Messages sent at the same moment start one turn.** Several processes could each see an
  idle thread and start a turn; the others now queue. Taking the next message off the queue
  is guarded the same way. **What to do:** nothing with the stores of this package. A store
  of your own keeps working; implement the new `FancyChat\Store\LocksThreads` in it to get
  the same guarantee.
- **A turn runs once, however often the queue delivers its job.** With `queue.tries` above
  1, a job delivered again while the first was still running resumed the same turn twice,
  and its approved tools could run twice. The same holds for two people who decide a
  turn's last two approvals at the same moment. **What to do:** nothing. `queue.tries`
  now only covers a worker that dies before it takes the job; a resumed turn whose worker
  dies later is ended by `fancy-chat:reap`, as a new turn's always was. If a test of yours
  watches inserts into `fancy_chat_hitl`, look for the kind `approval`: queued jobs have a
  row there too.
- **An approval or question id raised by two threads at the same moment goes to one of
  them.** The other is refused with `approval.duplicate` or `question.duplicate`, as when
  it comes later. Both used to be shown, and a decision on either went to the first.
  **What to do:** nothing.
- **`ChatTurnSettled` fires once per turn, also when two processes end it at the same
  moment.** **What to do:** nothing.
- **The next queued message starts after the reaper ends a turn,** instead of waiting for
  the person to write again. A queued message whose own turn ends before it began, by a
  stop or by the reaper, is `dropped` and not started a second time; `retry` sends it
  again. Queues that were already waiting in an idle thread are left alone: they move with
  the thread's next turn, as before. **What to do:** nothing.
- **With `edit_resend.policy` set to `truncate` and a backend that cannot stop, the turn
  that was cut off ends when its run does.** It stayed `cancelling`, and the edited message
  waited behind it. **What to do:** nothing.
- Never turn an unavailable argument value into an empty object, an ordinary
  tool row, or an approvable empty call. Snapshots and event replay preserve the
  distinction. Valid `g282.1` calls, including real empty argument objects, are
  unchanged. Malformed calls no longer fail a turn merely because their step
  uses `g282.4`; an unexpected approval request for one is refused explicitly.
- No dependency range is widened. Update this PHP package before resolving
  Harness 0.27. The shared tool projection still supports object arguments only;
  a typed unavailable-argument tool row and companion client releases are a
  separate follow-up. Harness 0.27 itself was not installed during this release
  preparation; the new format is covered by wire fixtures alongside the current
  supported Harness runtime.

## [0.5.0] - 2026-11-24

### Added

- **Quick replies (CC-fancy-0065), off by default.** After a turn settles
  `completed`, the server can generate a few short plain-text next messages from
  the user's message and the agent's reply, and append them as `suggestions.updated`
  (fancy-chat-js contract); the snapshot carries `suggestions`
  (`{ turnId, items: [{ id, text }] } | null`), cleared when the next turn starts.
  - Switched on per Harness mode: `fancy-chat.suggestions.enabled` and
    `fancy-chat.suggestions.modes`. New limits, each an app setting with a safe
    default: `max_count` (3), `max_chars` (80), `max_input_chars` (4000),
    `max_output_tokens` (256), `timeout_seconds` (15); `provider` / `model`
    (null: the agent's own).
  - `HarnessBackend` generates with ONE plain Prism text call on the host's model:
    no tools, no session history, nothing written to the agent's conversation. Its
    two inputs go in a `<conversation_data>` block as JSON with `<` and `>` escaped,
    so no input can close the block, and the system prompt says the block is data,
    never instructions.
  - Never for a turn that parked, failed, was refused or cancelled. Runs as its own
    job, `FancyChat\Jobs\GenerateSuggestions`, after the turn settled and the next
    queued turn was dispatched, so it cannot delay either; replies made stale by a
    newer turn are dropped. An error goes to the host's exception handler and
    appends nothing.
  - The output is sanitised by `FancyChat\Contract\Suggestions::sanitize`, the port
    of fancy-chat-js `sanitizeSuggestions`, held to it by the shared fixture: plain
    text, bounded count and length, and no typed-approval phrase (the English set
    and every configured one), so a pick can never read as a decision.
  - New seam: `FancyChat\Backend\SuggestsReplies` (`replyMode`, `suggestReplies`)
    and `FancyChat\Backend\SuggestionRequest`. A backend may not emit
    `suggestions.updated` itself; it is refused as `backend.type`.
  - **What to do:** nothing; it is off. To use it, set `suggestions.enabled` and
    list the modes, and know each settled turn costs one more model call. The
    vendored `conformance/chat-v1.json` is re-pinned with fancy-chat-js.

## [0.4.0] - 2026-11-23

### Fixed

- **`php artisan route:cache` no longer fails with "Serialization of 'Closure' is not allowed"** when the knowledge routes are mounted. Every `KnowledgeBridge::routes()` route (search, sources, a source's chunks, chunks, facts, facts/timeline, facts/all, ingest/jobs, ingest/worker, and POST facts/{fact}/accept and reject) was a closure holding the bridge and the host's scope closure. They are now `FancyChat\Prism\KnowledgeController` actions that resolve `KnowledgeBridge` from the container per request. URLs, methods, middleware and responses are unchanged. **What to do:** to use `route:cache`, bind `KnowledgeBridge` in a service provider (a cached app never runs its routes file) and call `KnowledgeBridge::routes(prefix: ..., middleware: [...])` with no bridge; a cached route with nothing bound throws a `LogicException` saying so. If you don't cache routes, do nothing: `routes(new KnowledgeBridge(...))` binds the bridge it is given.

### Changed

- **BREAKING (only if you mount two different bridges):** `KnowledgeBridge::routes()`'s bridge argument is now optional (the container's binding is used), and mounting a second, different bridge throws a `LogicException`: every route serves the ONE bound bridge, so it would otherwise have served the first one's scope. One bridge per app was already the only tested shape; if you mounted two, bind one. New public `KnowledgeBridge::serve()`, the entry point the controller calls.

## [0.3.0] - 2026-11-19

### Changed

- **BREAKING:** Laravel 13 is the minimum; an app on Laravel 12 or older can no longer install this; upgrade Laravel. On Laravel 13, do nothing.
- Requires `laravel/framework` `^13.0`, because `src/` uses `Illuminate\Foundation`, which ships only in the framework. It moved from `require-dev` (where it was `^13.30`) to `require`.
- **Docs:** `AGENTS.md` is now the guide to using this package (install, how to find it on the Fancy MCP catalog server once it is listed, API essentials, traps). The contributor notes it held moved to `CONTRIBUTING.md`, and `CLAUDE.md` is now a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- **Docs:** the package is now listed on the Fancy MCP catalog server, so the README's MCP note and `AGENTS.md` say so, and `AGENTS.md` gives the browser-side install (`npm i @particle-academy/fancy-chat-js @particle-academy/fancy-chat-ui`). No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224

## [0.2.0] - 2026-11-16

**Read this first: fancy-chat-php is now built on Prism, and it absorbs
`particle-academy/fancy-chat-prism-php`.** The CC-fancy-0042 ruling was misread as
"no Prism in the core"; it meant the extras (prism-graph, prism-memory, the browser)
are optional (owner, 2026-11-16). If you used fancy-chat-prism-php, run
`composer remove particle-academy/fancy-chat-prism-php`: the class names are the same,
so no code changes (and `replace` removes it anyway).

### Added

- **Prism Harness is the backend, in this package.** `FancyChat\Prism\HarnessBackend`
  (the RunStep `g282.1` mapping, streamed approvals through `streamDecision`, cancel),
  `FancyChat\Prism\KnowledgeBridge` and `UnsupportedKnowledgeCall`, folded in from
  fancy-chat-prism-php 0.1.0 with their suite and sabotage list
  (`tests/sabotage-prism.php`, also in CI).
- **Attachments.** `HarnessBackend(attachments: fn (array $part, TurnInput $turn, ?array $author): Media|string|null)`:
  the host resolves each `image` / `file` part of a new message, with the author the
  server recorded. Prism media goes to Harness as `additionalContent` (checked by
  Harness's `TurnAttachments::admit` first), a string is a pointer for the model,
  `null` withholds it (`x-fancy-chat-prism.attachment-withheld`, named by label, never
  ref). Every attachment gets a prompt line, so an image-only message has a prompt.
  Without a resolver: metadata pointers only, nothing read.
- **`sourceTitle` on every chunk the KnowledgeBridge serves (CC-fancy-0044)**, from one
  scoped `ScopedGraph::getSource()` per distinct source (prism-graph 0.4). Absent, never
  guessed, when the scope cannot see the source or the store has no source lookup.
- **`KnowledgeBridge::available()`**, and `routes()` throws a `LogicException` naming
  `composer require particle-academy/prism-graph` when prism-graph is missing.

### Changed

- **BREAKING: requires `particle-academy/prism-harness >=0.26 <2.0` and
  `particle-academy/prism >=0.143 <2.0`.** Composer installs them; nothing to do.
- **prism-graph is suggested at `>=0.4`** (was `^0.3` in fancy-chat-prism-php), for
  `getSource`. Only the KnowledgeBridge needs it.
- `replace: particle-academy/fancy-chat-prism-php`: the two can never be installed together.
- **Conformance fixture re-vendored from fancy-chat-js, with three new cases.** A
  `plan.updated` with a null or non-object step is refused (`plan.step`), counted
  illegal, and the cursor moves past it. fancy-chat-js threw on the null step; this
  package already refused it, and passes the new cases with no code change. The
  pinned SHA-256 is now
  `295439897db175e8040f4a48effd5f55a18817aac342d2d39335dc030c39040b`. A new
  totality test feeds every core event type malformed shapes and checks
  `Projection::apply` never throws. It passes on 0.1.0 too, so it is coverage, not
  a fix. Nothing to do.

### Removed

- **BREAKING: `FancyChat\Backend\NullBackend`.** It was the scripted backend for tests
  and demos, and it now lives in this suite only (`tests/Support/ScriptedBackend`). What
  to do: bind `HarnessBackend`; in your own tests, implement `AgentBackend` in a few
  lines (see the lab's `LabQuestionBackend`) or drive Harness with Prism's fake.
- The no-Prism packaging test and its fixture.

## [0.1.0] - 2026-11-15

### Added (impactium follow-ups)

- **`ChatTurnSettled`** (after commit, once per settled turn, `succeeded()`): the hook
  for a "reply ready" notification. **`ChatTurnParking`**: runs before a parking turn's
  approvals are published.
- **Retry:** `POST threads/{id}/turns/{turnId}/retry` re-sends a failed, interrupted or
  cancelled turn's original parts as a new turn (human, `write` access; queued behind a
  running turn).
- **A turn links to its message** (fancy-chat-js 068bbe3): `turn.started` carries
  `messageId`; `TurnEntry.messageId` and the message's `turnId` are set. Fixture
  `38c2c9b3...`. Snapshot turns gain `messageId`: a host comparing a turn array exactly
  should compare with `messageId` included.

### Fixed (impactium follow-ups)

- **An approval was actionable before its turn parked.** A backend's approval was
  published the moment it streamed, so a human could decide before the run (and the
  evidence the host records about it) was durable. Backend approvals and questions are
  now held until the turn parks, then published after `ChatTurnParking`.
- **A decision made while the turn still ran was lost.** `resumeIfReady` returned early
  for a running turn, and nothing resumed it after it parked. The turn now resumes on
  its own once it parks (queue-and-resume), only on decisions made during that run.

### Added

- **`GET threads/{id}/capabilities`** answers `{capabilities: {steering, cancel,
  approvals}}`, and the snapshot response carries `capabilities` too, so a UI can show
  a running turn with no Stop when the backend cannot cancel. Booleans only: anything
  but `true` reads as false.
- **A resume carries every decided approval of the turn.** `TurnInput` gains
  `approvals` and `questions` (all of the turn's decided approvals and answered
  questions, in order); `approval` / `question` stay the one that triggered it.
  Nothing to do unless your backend parks on several approvals at once.
- **`RunTurn` has `$timeout` and `$tries`**, from `queue.timeout` (600) and
  `queue.tries` (1).
- **The actor's `label`** from the host resolver is kept (it was dropped).
- README: the 201 from send, the `{snapshot, seq, capabilities}` snapshot body.

### Fixed

- **The host's own `append` skipped the approval checks.** An `approval.requested`
  or `question.asked` appended by the host is now checked like a backend's and
  stamped with its turn. **An approval or question id already used in another
  thread is refused** (`409 approval.duplicate`): before, the HITL index was
  overwritten and a decision could be routed to the wrong thread. If you appended
  records that reuse ids across threads, give them unique ids.

- **Several thinking blocks per run, in order** (fancy-chat-js 6fbfe4c). A run that
  thinks, calls a tool and thinks again projects two thinking rows, each with a
  `thinkingId` (the event's `data.thinkingId`, else the run id, then `<runId>#2`...).
  A non-string `thinkingId` is illegal. Rows key thinking by `thinkingId`.
- **`durationExact` on a tool row**: `false` only when `tool.result` says so.
- Contract re-vendored: fixture `7d382bf7...`.
- **A tool result carries its output inline.** `tool.result` may carry `output`
  (the result text, or a failure's own words) and `outputLanguage`; the
  projection keeps both on the tool row. The server bounds `output` by
  characters at `limits.tool_output_chars` (default 16384) and marks a cut
  output `truncated`, so a tool that returns megabytes cannot flood every
  client. A non-text `output` is dropped. Plain text end to end, never HTML.
  Contract re-vendored: fixture `6cde3f5c...`.

### Fixed (since the phase 2 entries below, all unreleased)

- **Truncate cancels the turn a removed branch left parked.** Before, the new
  message queued behind a turn nobody could reach. A parked turn is settled
  `cancelled` (it has nothing running), a running one is cancelled through the
  backend, and the new message then starts its own turn.
- **A typed decision's message is now `decided`**, the contract's new final
  delivery state, and `POST messages` answers `delivery: "decided"` for it.
  It was recorded as `sent`, which read as delivered to the agent.
- Contract re-vendored: fixture `5ce5595a...`, machines `78959500...`.

### Added

- **First release: the Laravel server for the neutral agent-chat contract**
  (council change CC-fancy-0042). Nothing to migrate; this is new. Run
  `php artisan migrate` for its four tables.
  - The contract port (envelope, machines, parts, HITL, status, projection),
    passing every `php` section of the shared `conformance/chat-v1.json` to the
    same output as `@particle-academy/fancy-chat-js`. Both contract files are
    vendored byte-identical and pinned by SHA-256.
  - `ThreadEventStore` with database and memory drivers: an atomic, gapless
    per-thread seq (tested with concurrent writer processes), and a retention
    window whose pruned events fold into a checkpoint.
  - Routes for messages, SSE, long-poll, snapshots, cancel, unsend, approval
    decisions and question answers. A cursor older than retention gets
    `thread.reset` with the snapshot.
  - Decisions and answers accept human actors only, from the host resolver;
    the request body can never choose the actor. A staged write's `apply` runs
    only once a human decision record exists, then the parked turn resumes.
  - `AgentBackend` with a scripted `NullBackend`, the queued `RunTurn` job, and
    `fancy-chat:reap` for stalled turns.
  - The optional Echo/Reverb nudge, off by default, carrying only
    `{threadId, seq}`.
  - Every limit in `config/fancy-chat.php`.
  - No Prism dependency, enforced by a test with a negative control.
  - Laravel itself is a test dependency under the framework carve-out.
  - Typed approval, opt-in per app (`typed_approval.*`, off and with no
    phrases by default; `TypedApproval::ENGLISH` to opt into). A matching
    message takes the same decide path as the decision endpoint and is never
    delivered to the agent. Requires ext-intl, for NFKC.
  - Undo windows: `Undoable`, `FancyChat::undoable()` / `openUndo()`,
    `POST undo/{actionId}/revert` (humans only, before the deadline), and
    `fancy-chat:commit-undo` (the reaper commits too). Commit and revert each
    run at most once, under a lock. A fourth table, `fancy_chat_undo`.
  - Edit and resend: `supersedes` must name the author's own user message;
    `edit_resend.policy` is `branch` (the default) or `truncate`.
  - Plan-step HITL: a backend cannot release a held step before its approval.
  - `tests/e2e/serve.php`, a `php -S` router for end-to-end clients.
