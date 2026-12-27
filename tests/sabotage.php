<?php

declare(strict_types=1);

/*
 * Break one clause at a time; the suite must notice every one. A suite written
 * alongside its implementation passes on its first run, and a check never seen
 * to fail cannot be told apart from one that cannot. Each file is restored in a
 * `finally`. Exits 1 if any mutation survives, 2 if a mutation's target text is
 * missing (the mutation list has drifted from the code).
 *
 * The fixture-pin test is skipped during the sweep (FANCY_CHAT_SABOTAGE=1), so
 * a mutation of machines.json has to be caught by BEHAVIOUR, not by its hash.
 *
 *     php tests/sabotage.php [--shard=K/N] [--timeout=seconds] [--check-targets]
 */

$root = dirname(__DIR__);
require __DIR__.'/Support/sweep.php';

/** @var list<array{0: string, 1: string, 2: string, 3: string}> [name, file, search, replace] */
/*
 * Removed as provably equivalent (2026-11-15): FancyChat::typedDecision's own
 * `typed_approval.enabled` check. TypedApproval::match() refuses whenever the
 * config is not enabled (merged over TypedApproval::DEFAULT, which is off), and
 * typedDecision passes it the same config, so dropping the early exit cannot
 * change any outcome. The match-level check is mutated above ('typed approval
 * ignores enabled') and caught.
 */
$mutations = [
    ['backend agent label discarded', 'src/FancyChat.php', "\$eventActor['label'] = \$label;", ';'],
    ['backend nonstring label kept', 'src/FancyChat.php', "if (is_string(\$label) && \$label !== '')", "if (\$label !== '')"],
    ['backend empty label kept', 'src/FancyChat.php', "if (is_string(\$label) && \$label !== '')", 'if (is_string($label))'],
    ['backend actor fields unfiltered', 'src/FancyChat.php', "'actor' => \$eventActor", "'actor' => \$actor"],
    // The contract port.
    ['unknown major accepted', 'src/Contract/Envelope.php', '(int) $e[\'v\'] !== 1', '(int) $e[\'v\'] === 99'],
    ['seq zero accepted', 'src/Contract/Envelope.php', '! Json::isInteger($seq) || $seq < 1', '! Json::isInteger($seq) || $seq < 0'],
    ['data list accepted', 'src/Contract/Envelope.php', "if (! array_key_exists('data', \$e) || ! Json::isObject(\$e['data'])) {", "if (! array_key_exists('data', \$e)) {"],
    ['run ids unchecked', 'src/Contract/Envelope.php', "return ['ok' => false, 'error' => 'event.'.\$key];", ';'],
    ['turn settles from pending', 'contract/machines.json', '{ "from": "running", "action": "finish", "to": "settled", "outcome": "completed" },', "{ \"from\": \"running\", \"action\": \"finish\", \"to\": \"settled\", \"outcome\": \"completed\" },\n      { \"from\": \"pending\", \"action\": \"finish\", \"to\": \"settled\", \"outcome\": \"completed\" },"],
    ['approve without deciding', 'contract/machines.json', '{ "from": "deciding", "action": "approve", "to": "approved" },', "{ \"from\": \"deciding\", \"action\": \"approve\", \"to\": \"approved\" },\n      { \"from\": \"pending\", \"action\": \"approve\", \"to\": \"approved\" },"],
    ['tone from the label', 'src/Contract/Machines.php', "if (! array_key_exists(\$kind, \$kinds)) {", "if (str_starts_with(\$kind, 'approve')) {\n            return ['tone' => 'positive', 'decision' => 'approve'];\n        }\n        if (! array_key_exists(\$kind, \$kinds)) {"],
    ['an agent may decide', 'src/Contract/Hitl.php', "(\$actor['kind'] ?? null) === 'human'", "(\$actor['kind'] ?? null) !== 'system'"],
    ['empty human id decides', 'src/Contract/Hitl.php', "is_string(\$actor['id'] ?? null) && \$actor['id'] !== ''", "is_string(\$actor['id'] ?? null)"],
    ['reserved names case-sensitive', 'src/Contract/Hitl.php', '$lower = mb_strtolower($name);', '$lower = $name;'],
    ['blank note counts', 'src/Contract/Hitl.php', "is_string(\$note) && Json::jsTrim(\$note) !== ''", 'is_string($note)'],
    ['notes ignore allowNote', 'src/Contract/Hitl.php', "if ((\$question['allowNote'] ?? false) && is_string(\$note)", 'if (is_string($note)'],
    ['unoffered option accepted', 'src/Contract/Hitl.php', "return ['ok' => false, 'error' => 'question.option'];", ';'],
    ['in-flight lock ignored', 'src/Contract/Hitl.php', "if ((self::IN_FLIGHT[\$item['kind']] ?? null) === \$item['state']) {\n                return null;", "if (false) {\n                return null;"],
    ['newest actionable wins', 'src/Contract/Hitl.php', "\$item['seq'] < \$best['seq']", "\$item['seq'] > \$best['seq']"],
    ['raw echarts from agents', 'src/Contract/Parts.php', "if (\$origin !== 'server') {\n                        return self::fail('part.chart.raw');", "if (false) {\n                        return self::fail('part.chart.raw');"],
    ['agents place approvals', 'src/Contract/Parts.php', "if (\$origin !== 'server') {\n                    return self::fail('part.hitl.origin');", "if (false) {\n                    return self::fail('part.hitl.origin');"],
    ['javascript links in cards', 'src/Contract/Parts.php', "preg_match('#^https?://#i', \$a['href']) !== 1", "\$a['href'] === ''"],
    ['no depth cap', 'src/Contract/Parts.php', "if (\$depth > \$limits['maxDepth']) {", 'if (false) {'],
    ['size cap off by one', 'src/Contract/Parts.php', "\$bytes > \$limits['maxPartBytes']", "\$bytes > \$limits['maxPartBytes'] + 1"],
    ['unknown core kinds pass', 'src/Contract/Parts.php', "if (preg_match(self::EXTENSION_KIND, \$kind) !== 1) {\n                return self::fail('part.kind');", "if (false) {\n                return self::fail('part.kind');"],
    ['table TSV loses a row', 'src/Contract/Parts.php', "foreach (\$part['rows'] ?? [] as \$row) {", "foreach (array_slice(\$part['rows'] ?? [], 1) as \$row) {"],
    ['broken does not win', 'src/Contract/Status.php', "if (is_string(\$broken) && \$broken !== '') {", 'if (false) {'],
    ['cooling inclusive', 'src/Contract/Status.php', "if (\$idleFor < \$cfg['coolingMs']) {", "if (\$idleFor <= \$cfg['coolingMs']) {"],
    ['pending hitl never parks', 'src/Contract/Status.php', "if (\$turnState === 'awaiting-human' || \$pending > 0) {", "if (\$turnState === 'awaiting-human') {"],
    ['replays re-applied', 'src/Contract/Projection.php', "if (\$seq <= \$state['lastSeq']) {", "if (\$seq < \$state['lastSeq']) {"],
    ['a transition may settle', 'src/Contract/Projection.php', "if (\$i === null || \$settling !== (\$type === 'turn.settled')) {", 'if ($i === null) {'],
    ['agent decisions recorded', 'src/Contract/Projection.php', "if (\$i === null || ! self::decidedByActor(\$event, \$data['decidedBy'] ?? null) || ! is_string(\$data['decision'] ?? null)) {", "if (\$i === null || ! is_string(\$data['decision'] ?? null)) {"],
    ['decider need not be the actor', 'src/Contract/Projection.php', "&& (\$claimed['kind'] ?? null) === \$actor['kind'] && (\$claimed['id'] ?? null) === \$actor['id']", ''],
    ['agent answers recorded', 'src/Contract/Projection.php', "\$state['questions'][\$i]['state'] !== 'open' || ! self::decidedByActor(\$event, \$data['answeredBy'] ?? null)) {", "\$state['questions'][\$i]['state'] !== 'open') {"],
    ['supersede not marked', 'src/Contract/Projection.php', "\$state['messages'][\$t]['superseded'] = true;", ';'],
    ['text deltas replace', 'src/Contract/Projection.php', "(string) (\$current['text'] ?? '').\$data['text']", "\$data['text']"],

    // The server.
    ['seq chosen by the caller', 'src/Store/MemoryThreadEventStore.php', "\$event['seq'] = \$seq;", "\$event['seq'] ??= \$seq;"],
    // NOT listed, as a provably equivalent mutation on the only database the
    // hermetic suite has: replacing the `last_seq + 1` SQL increment with a
    // read-then-write inside the same transaction. SQLite takes a
    // database-level write lock at the transaction's first write (the
    // insertOrIgnore), so the read-then-write is serialised too and no test on
    // SQLite can tell them apart. The atomic increment is what makes Postgres
    // and MySQL safe (a row lock on UPDATE). Dropping the transaction itself is
    // a separate entry below, and the suite catches it.
    ['database append outside a transaction', 'src/Store/DatabaseThreadEventStore.php', "return \$this->conn()->transaction(function (ConnectionInterface \$c) use (\$threadId, \$event, \$nowMs): array {", "return (function (ConnectionInterface \$c) use (\$threadId, \$event, \$nowMs): array {"],
    ['memory claim always wins', 'src/Store/MemoryThreadEventStore.php', "if ((\$this->hitl[\$hitlId]['state'] ?? null) !== \$from) {", 'if (false) {'],
    ['database claim always wins', 'src/Store/DatabaseThreadEventStore.php', "->where('state', \$from)->update(['state' => \$to]) === 1;", "->update(['state' => \$to]) >= 0;"],
    ['prune drops events from the snapshot', 'src/Store/MemoryThreadEventStore.php', "Projection::apply(\$state, \$event);\n        }\n        \$this->checkpoints", "}\n        \$state['lastSeq'] = \$events[\$drop - 1]['seq'];\n        \$this->checkpoints"],
    ['no thread.reset for an old cursor', 'src/FancyChat.php', "if (\$checkpoint['seq'] > 0 && \$after < \$checkpoint['seq']) {", 'if (false) {'],
    ['the caller picks the thread id', 'src/FancyChat.php', "'threadId' => \$threadId,\n            'at' => \$this->iso(\$this->now()),\n            'type' => \$partial['type'] ?? null,", "'threadId' => \$partial['threadId'] ?? \$threadId,\n            'at' => \$this->iso(\$this->now()),\n            'type' => \$partial['type'] ?? null,"],
    ['event size unchecked', 'src/FancyChat.php', "if (\$bytes > (int) \$this->cfg('limits.event_bytes', 262144)) {", 'if (false) {'],
    ['nudge leaks the payload', 'src/FancyChat.php', "['threadId' => \$threadId, 'seq' => \$seq]", "['threadId' => \$threadId, 'seq' => \$seq, 'event' => \$this->store->after(\$threadId, \$seq - 1, 1)[0] ?? null]"],
    ['nudge on by default', 'src/FancyChat.php', "if (! \$this->cfg('nudge.enabled', false)) {", "if (\$this->cfg('nudge.enabled', true) === 'never') {"],
    ['unconfigured host allowed', 'src/FancyChat.php', "if (\$this->actorResolver === null || \$this->accessResolver === null) {\n            throw new ChatException('chat.unconfigured', 403);", "if (\$this->actorResolver === null) {\n            throw new ChatException('chat.unconfigured', 403);"],
    ['truthy access allowed', 'src/FancyChat.php', "(\$this->accessResolver)(\$request, \$threadId, \$ability) !== true", "! (\$this->accessResolver)(\$request, \$threadId, \$ability)"],
    ['agents send as humans', 'src/FancyChat.php', "\$this->authorize(\$request, \$threadId, 'write');\n        \$this->requireHuman(\$actor);\n        if (\$this->backend === null) {", "\$this->authorize(\$request, \$threadId, 'write');\n        if (\$this->backend === null) {"],
    ['human parts trusted', 'src/FancyChat.php', "\$valid = Parts::validateList(\$parts, 'agent', \$this->partLimits());", "\$valid = Parts::validateList(\$parts, 'server', \$this->partLimits());"],
    ['configured part limits ignored', 'src/FancyChat.php', "'maxParts' => (int) \$this->cfg('limits.parts_per_message', 64),", "'maxParts' => 64,"],
    ['no queue cap', 'src/FancyChat.php', "if (\$queued >= (int) \$this->cfg('limits.queue_length', 20)) {", 'if (false) {'],
    ['mid-turn message starts a second turn', 'src/FancyChat.php', "\$busy = \$this->activeTurn(\$state) !== null;", '$busy = false;'],
    ['queue never drains', 'src/FancyChat.php', "if (\$current === 'settled') {\n            \$this->dequeueNext(\$threadId);", "if (false) {\n            \$this->dequeueNext(\$threadId);"],
    ['backend may emit decisions', 'src/FancyChat.php', "'approval.decided', 'approval.applied', 'approval.withdrawn', 'question.answered',", "'approval.applied', 'approval.withdrawn',"],
    ['backend may speak as a human', 'src/FancyChat.php', "(\$actor['kind'] ?? null) !== 'agent'", "(\$actor['kind'] ?? null) === 'system'"],
    ['backend parts trusted', 'src/FancyChat.php', "\$v = Json::isObject(\$message) ? Parts::validateList(\$message['parts'] ?? [], 'agent', \$this->partLimits())", "\$v = Json::isObject(\$message) ? Parts::validateList(\$message['parts'] ?? [], 'server', \$this->partLimits())"],
    ['backend exception stored', 'src/FancyChat.php', "'action' => 'fail', 'reason' => 'backend.error'", "'action' => 'fail', 'reason' => substr(\$e->getMessage(), 0, 120)"],
    ['decision from an agent', 'src/FancyChat.php', "\$actor = \$this->resolveActor(\$request);\n        \$this->requireHuman(\$actor);\n        \$threadId = \$this->store->locate(\$approvalId)", "\$actor = \$this->resolveActor(\$request);\n        \$threadId = \$this->store->locate(\$approvalId)"],
    ['decider taken from the body', 'src/FancyChat.php', '\'decidedBy\' => $actor,', '\'decidedBy\' => $body[\'decidedBy\'] ?? $actor,'],
    ['second decision allowed', 'src/FancyChat.php', '$record[\'state\'] !== \'pending\' || (is_string($record[\'turnId\']', '$record[\'state\'] === \'applied\' || (is_string($record[\'turnId\']'],
    ['unoffered option decides', 'src/FancyChat.php', 'if ($decision === null) {', 'if ($option === null && false) {'],
    ['in-flight claim ignored', 'src/FancyChat.php', "if (! \$this->store->claim(\$approvalId, 'pending', 'deciding')) {", "if (! \$this->store->claim(\$approvalId, 'pending', 'deciding') && false) {"],
    ['reject applies the write', 'src/FancyChat.php', "if (\$decision !== 'reject' && is_string(\$writeName)", "if (is_string(\$writeName)"],
    ['apply without a human decision', 'src/FancyChat.php', "if (\$record === null || ! in_array(\$record['state'], ['approved', 'edited'], true) || ! Hitl::canDecide(\$record['decidedBy'] ?? null)) {", 'if ($record === null) {'],
    ['parked turn never resumes', 'src/FancyChat.php', "\$this->append(\$threadId, ['type' => 'turn.transition', 'turnId' => \$turnId, 'data' => ['turnId' => \$turnId, 'action' => 'resume']]);", ';'],
    ['answerer taken from the body', 'src/FancyChat.php', "'answeredBy' => \$actor,", "'answeredBy' => \$body['answeredBy'] ?? \$actor,"],
    ['incomplete answer accepted', 'src/FancyChat.php', "\$check = Hitl::canSubmitAnswer(\$record, \$draft);\n            if (! \$check['ok']) {", "\$check = Hitl::canSubmitAnswer(\$record, \$draft);\n            if (false) {"],
    ['stop keeps the parked approval', 'src/FancyChat.php', "\$this->append(\$threadId, ['type' => 'approval.withdrawn', 'turnId' => \$turnId, 'data' => ['approvalId' => \$a['approvalId']]]);", ';'],
    ['unsupported cancel attempted', 'src/FancyChat.php', "(\$this->backend->capabilities()['cancel'] ?? false) !== true", 'false'],
    ['confirm wait ignored', 'src/FancyChat.php', "(int) \$this->cfg('cancel.confirm_wait_ms', 2000)", '2000'],
    ['interrupt settles as cancelled', 'src/FancyChat.php', '$this->store->claim(\'cancel:\'.$turnId, \'interrupt\', \'done\') ? \'interrupted\' : \'cancelled\'', '\'cancelled\''],
    ['anyone unsends', 'src/FancyChat.php', "throw new ChatException('message.author', 403);", ';'],
    ['unsend after delivery', 'src/FancyChat.php', "if (\$message['delivery'] !== 'queued') {\n            throw new ChatException('delivery.illegal', 409);", "if (false) {\n            throw new ChatException('delivery.illegal', 409);"],
    ['reaper one ms early', 'src/FancyChat.php', '$cutoff = $this->now() - $timeout;', '$cutoff = $this->now() - $timeout + 1;'],
    ['reaper kills parked turns', 'src/FancyChat.php', "(\$turn['state'] === 'awaiting-human' && ! \$includeParked && ! \$lostApply)", 'false'],
    ['poll wait unclamped', 'src/FancyChat.php', "min(\$waitMs, (int) \$this->cfg('poll.max_wait_ms', 30000))", '$waitMs'],
    ['sse never heartbeats', 'src/FancyChat.php', "\$write(\": heartbeat\\n\\n\");", ';'],
    ['sse ignores Last-Event-ID', 'src/Http/ChatController.php', "\$request->headers->get('Last-Event-ID') ?? \$request->query('after')", "\$request->query('after')"],
    ['typed approval on by default', 'src/Contract/TypedApproval.php', "public const array DEFAULT = ['enabled' => false,", "public const array DEFAULT = ['enabled' => true,"],
    ['typed approval ignores enabled', 'src/Contract/TypedApproval.php', "if (\$cfg['enabled'] !== true || \$approval === null", 'if ($approval === null'],
    ['typed approval matches any state', 'src/Contract/TypedApproval.php', "|| (\$approval['state'] ?? null) !== 'pending') {", ') {'],
    ['typing can grant always', 'src/Contract/TypedApproval.php', "(\$option['kind'] ?? null) === \$once && ", ''],
    ['typed phrase inside a sentence', 'src/Contract/TypedApproval.php', "if (is_string(\$phrase) && self::normalize(\$phrase) === \$typed) {\n                \$decision = 'approve';", "if (is_string(\$phrase) && str_contains(\$typed, self::normalize(\$phrase))) {\n                \$decision = 'approve';"],
    ['no NFKC fold', 'src/Contract/TypedApproval.php', 'Normalizer::normalize($text, Normalizer::FORM_KC)', '$text'],
    ['trailing punctuation kept', 'src/Contract/TypedApproval.php', "while (\$end > 0 && in_array(\$chars[\$end - 1], self::TRAILING_PUNCTUATION, true)) {\n            \$end--;", "while (false) {\n            \$end--;"],
    ['typed decision delivered as a message', 'src/FancyChat.php', "\$match = TypedApproval::match(\$parts[0]['text'], \$approval, \$config);\n        if (\$match === null || \$approval === null) {", "\$match = null;\n        if (\$match === null || \$approval === null) {"],
    ['typed decision failure keeps the message', 'src/FancyChat.php', "\$this->append(\$threadId, ['type' => 'delivery.changed', 'data' => ['messageId' => \$messageId, 'action' => 'drop']]);", ';'],
    ['undo open at the deadline', 'src/Contract/Undo.php', "'canRevert' => \$remaining > 0]", "'canRevert' => \$remaining >= 0]"],
    ['undo accepts any deadline', 'src/Contract/Undo.php', "if (! Envelope::isTimestamp(\$value)) {", "if (! is_string(\$value)) {"],
    ['an agent reverts in the projection', 'src/Contract/Projection.php', "\$type === 'undo.committed' || self::decidedByActor(\$event, \$data['revertedBy'] ?? null)", 'true'],
    ['undo closes twice', 'src/Contract/Projection.php', "\$state['undos'][\$i]['state'] !== 'open' || ! \$allowed", '! $allowed'],
    ['an agent reverts on the server', 'src/FancyChat.php', "\$this->requireHuman(\$actor);\n        \$action = \$this->store->undoAction(\$actionId)", "\$action = \$this->store->undoAction(\$actionId)"],
    ['revert at the deadline', 'src/FancyChat.php', "if (\$this->now() >= \$action['deadlineMs']) {", "if (\$this->now() > \$action['deadlineMs']) {"],
    ['revert without the lock', 'src/FancyChat.php', "if (! \$this->store->claimUndo(\$actionId, 'open', 'reverting')) {", 'if (false) {'],
    ['commit without the lock', 'src/FancyChat.php', "\$undoable === null || ! \$this->store->claimUndo(\$action['actionId'], 'open', 'committing')", '$undoable === null'],
    ['unregistered undo kind opened', 'src/FancyChat.php', "if (! isset(\$this->undoables[\$kind])) {\n            throw new ChatException('undo.kind', 422);", "if (false) {\n            throw new ChatException('undo.kind', 422);"],
    ['undo window unclamped', 'src/FancyChat.php', "min(\$windowMs ?? (int) \$this->cfg('undo.default_ms', 30000), (int) \$this->cfg('undo.max_ms', 600000))", "\$windowMs ?? (int) \$this->cfg('undo.default_ms', 30000)"],
    ['reaper skips undo windows', 'src/FancyChat.php', "\$this->commitExpiredUndos();\n        \$timeout", "\$timeout"],
    ['anyone supersedes', 'src/FancyChat.php', "\n                || (\$target['author']['kind'] ?? null) !== \$actor['kind'] || (\$target['author']['id'] ?? null) !== \$actor['id']", ''],
    ['assistant messages superseded', 'src/FancyChat.php', "(\$target['role'] ?? null) !== 'user'", 'false'],
    ['truncate never runs', 'src/FancyChat.php', "        if (\$supersedes !== null && \$policy === 'truncate') {\n            // Truncate first", "        if (false) {\n            // Truncate first"],
    ['truncate never retracts', 'src/FancyChat.php', "            \$this->truncateBranch(\$threadId, \$messageId);\n", "            ;\n"],
    ['truncate leaves the parked turn', 'src/FancyChat.php', "            \$this->cancelBranchTurns(\$threadId, \$supersededId);\n", "            ;\n"],
    ['a parked branch turn is never settled', 'src/FancyChat.php', "\$turn['idle'] || \$outcome === CancelOutcome::OK", "\$outcome === CancelOutcome::OK"],
    ['truncate queues behind the dead turn', 'src/FancyChat.php', "\$busy = \$this->activeTurn(\$state) !== null;", "\$busy = \$this->activeTurn(\$state) !== null || \$createdSeq !== null;"],
    ['branch turns include settled ones', 'src/Contract/Projection.php', "if (\$t['state'] !== 'settled' && isset(\$referenced[\$t['turnId']])) {", "if (isset(\$referenced[\$t['turnId']])) {"],
    ['branch turns ignore approvals', 'src/Contract/Projection.php', "if (isset(\$ids[\$a['approvalId']]) && is_string(\$a['turnId'] ?? null)) {", 'if (false) {'],
    ['branch turns skip the superseded message', 'src/Contract/Projection.php', "array_merge([\$supersededId], \$branch['rowIds'])", "\$branch['rowIds']"],
    ['backend approvals published at once', 'src/FancyChat.php', "            \$this->heldHitl[\$turnId][] = \$event;\n\n            return;\n", ''],
    ['held approvals never published', 'src/FancyChat.php', '$this->heldHitl[$turnId] ?? [];', '[];'],
    ['parking listeners run after publishing', 'src/FancyChat.php', '$this->app->make(\'events\')->dispatch(new ChatTurnParking($threadId, $turnId, $ids));', ';'],
    ['unparked approvals published', 'src/FancyChat.php', "\$this->heldHitl[\$turnId] ?? [] : [] as \$held) {\n            \$this->append(", "\$this->heldHitl[\$turnId] ?? [] : [] as \$held) {\n            \$this->appendAs(\$threadId, \$held, 'agent');\n            continue;\n            \$this->append("],
    ['an early decision is lost', 'src/FancyChat.php', "            \$this->resumeParkedIfDecided(\$threadId, \$turnId, \$decidedBefore);\n", ''],
    // 'if ($approval !== null || $question !== null)' -> 'if (true)' is no longer listed: the
    // decided-during-the-run guard above it already returns when nothing was decided, so the
    // mutation is equivalent. The guard itself is mutated here (its test throws, never hangs).
    ['a park re-resumes on old decisions', 'src/FancyChat.php', "        if (array_diff(\$this->decidedIds(\$state, \$turnId), \$decidedBefore) === []) {\n            return;\n        }", ''],
    ['decisions before the run count as new', 'src/FancyChat.php', "        \$decidedBefore = \$this->decidedIds(\$state, \$turnId);", '        $decidedBefore = [];'],
    ['settled event never fires', 'src/FancyChat.php', "        if (\$stored['type'] === 'turn.settled' && ! \$settledBefore) {\n            \$this->announceSettled(\$threadId, \$stored);\n        }\n", ''],
    // Not listed, as equivalent: announcing on turn.transition too. announceSettled reads
    // the projected turn and returns unless it is settled with an outcome, so a park
    // (state awaiting-human, outcome null) never fires. That guard is mutated instead:
    ['settled event fires twice', 'src/FancyChat.php', "if (\$stored['type'] === 'turn.settled' && ! \$settledBefore) {", "if (\$stored['type'] === 'turn.settled') {"],
    ['settled event drops the reason', 'src/FancyChat.php', '$turn[\'outcome\'], is_string($turn[\'reason\'] ?? null) ? $turn[\'reason\'] : null);', '$turn[\'outcome\'], null);'],
    ['turn forgets its message', 'src/Contract/Projection.php', "'messageId' => \$origin === null ? null : \$state['messages'][\$origin]['id']];", "'messageId' => null];"],
    ['message never learns its turn', 'src/Contract/Projection.php', "                    \$state['messages'][\$origin]['turnId'] = \$data['turnId'];\n", ''],
    ['turn started without its message', 'src/FancyChat.php', "'data' => ['turnId' => \$turnId, 'messageId' => \$messageId]]);", "'data' => ['turnId' => \$turnId]]);"],
    ['retry of a completed turn', 'src/FancyChat.php', "! in_array(\$turn['outcome'], ['failed', 'interrupted', 'cancelled'], true)", 'false'],
    ['retry by an agent', 'src/FancyChat.php', "        \$this->authorize(\$request, \$threadId, 'write');\n        \$this->requireHuman(\$actor);\n        if (\$this->backend === null) {\n            throw new ChatException('chat.backend', 503);\n        }\n        \$state = \$this->snapshot(\$threadId);\n        \$turn =", "        \$this->authorize(\$request, \$threadId, 'write');\n        if (\$this->backend === null) {\n            throw new ChatException('chat.backend', 503);\n        }\n        \$state = \$this->snapshot(\$threadId);\n        \$turn ="],
    ['resolver drops the label', 'src/FancyChat.php', "        if (is_string(\$actor['label'] ?? null) && \$actor['label'] !== '') {\n            \$out['label'] = \$actor['label'];\n        }\n", ''],
    ['empty label kept', 'src/FancyChat.php', "is_string(\$actor['label'] ?? null) && \$actor['label'] !== ''", "array_key_exists('label', \$actor)"],
    ['capabilities trust a truthy value', 'src/FancyChat.php', "'cancel' => (\$c['cancel'] ?? null) === true,", "'cancel' => (bool) (\$c['cancel'] ?? false),"],
    ['capabilities read unauthorized', 'src/FancyChat.php', "        \$this->resolveActor(\$request);\n        \$this->authorize(\$request, \$threadId, 'read');\n\n        return \$this->backendCapabilities();", "        return \$this->backendCapabilities();"],
    ['host append skips the record checks', 'src/FancyChat.php', "        if (\$hitlType === 'approval.requested' || \$hitlType === 'question.asked') {", '        if (false) {'],
    ['host append keeps no turn', 'src/FancyChat.php', "            if (\$turnId !== null) {\n                \$partial['turnId'] = \$turnId;\n            }\n", ''],
    ['duplicate approval ids allowed', 'src/FancyChat.php', "        if (\$this->store->locate(\$a['approvalId']) !== null) {\n            return [null, 'approval.duplicate'];", "        if (false) {\n            return [null, 'approval.duplicate'];"],
    ['duplicate question ids allowed', 'src/FancyChat.php', "        if (\$this->store->locate(\$q['questionId']) !== null) {\n            return [null, 'question.duplicate'];", "        if (false) {\n            return [null, 'question.duplicate'];"],
    ['host previews trusted as agent', 'src/FancyChat.php', "\$v = Parts::validateList(\$preview, \$origin, \$this->partLimits());", "\$v = Parts::validateList(\$preview, 'server', \$this->partLimits());"],
    ['resume carries only the last approval', 'src/FancyChat.php', "return new TurnInput(\$threadId, \$turnId, 'resume', null, [], \$approval, \$question, \$approvals, \$questions);", "return new TurnInput(\$threadId, \$turnId, 'resume', null, [], \$approval, \$question, \$approval === null ? [] : [\$approval], \$questions);"],
    ['resume carries other turns', 'src/FancyChat.php', "fn (array \$a): bool => (\$a['turnId'] ?? null) === \$turnId && in_array(", 'fn (array $a): bool => in_array('],
    ['queued input loses approvals', 'src/Backend/TurnInput.php', "\$a['approvals'] ?? [], \$a['questions'] ?? []);", '[], []);'],
    ['RunTurn timeout ignores config', 'src/Jobs/RunTurn.php', "\$this->timeout = max(1, (int) config('fancy-chat.queue.timeout', 600));", '$this->timeout = 600;'],
    ['RunTurn tries ignores config', 'src/Jobs/RunTurn.php', "\$this->tries = max(1, (int) config('fancy-chat.queue.tries', 1));", '$this->tries = 1;'],
    ['one thinking block per run', 'src/Contract/Projection.php', "\$i = \$latest !== null && (\$state['thinking'][\$latest]['live'] || \$type === 'thinking.completed') ? \$latest : null;", '$i = $latest;'],
    ['explicit thinking id ignored', 'src/Contract/Projection.php', "\$explicit = is_string(\$data['thinkingId'] ?? null) ? \$data['thinkingId'] : null;", '$explicit = null;'],
    ['non-string thinking id accepted', 'src/Contract/Projection.php', "if (array_key_exists('thinkingId', \$data) && ! is_string(\$data['thinkingId'])) {", 'if (false) {'],
    ['duration always exact', 'src/Contract/Projection.php', "\$state['tools'][\$i]['durationExact'] = (\$data['durationExact'] ?? null) !== false;", "\$state['tools'][\$i]['durationExact'] = true;"],
    ['rows look thinking up by run', 'src/Contract/Projection.php', "\$i = self::indexOf(\$state['thinking'], 'thinkingId', \$id);", "\$i = self::indexOf(\$state['thinking'], 'runId', \$id);"],
    ['tool output unbounded', 'src/FancyChat.php', "                    if (mb_strlen(\$data['output']) > \$max) {", "                    if (false) {"],
    ['tool output bound off by one', 'src/FancyChat.php', "                    if (mb_strlen(\$data['output']) > \$max) {", "                    if (mb_strlen(\$data['output']) >= \$max) {"],
    ['tool output cut by bytes', 'src/FancyChat.php', "\$data['output'] = mb_substr(\$data['output'], 0, \$max);", "\$data['output'] = substr(\$data['output'], 0, \$max);"],
    ['a cut output not marked truncated', 'src/FancyChat.php', "                        \$data['truncated'] = true;\n", ''],
    ['projection drops tool output', 'src/Contract/Projection.php', "\$state['tools'][\$i]['output'] = is_string(\$data['output'] ?? null) ? \$data['output'] : null;", "\$state['tools'][\$i]['output'] = null;"],
    ['projection keeps non-text output', 'src/Contract/Projection.php', "\$state['tools'][\$i]['output'] = is_string(\$data['output'] ?? null) ? \$data['output'] : null;", "\$state['tools'][\$i]['output'] = \$data['output'] ?? null;"],
    ['typed decision reported as sent', 'src/FancyChat.php', "            'delivery' => 'decided',", "            'delivery' => 'sent',"],
    ['typed message never marked decided', 'src/FancyChat.php', "        \$this->append(\$threadId, ['type' => 'delivery.changed', 'data' => ['messageId' => \$messageId, 'action' => 'decide']]);\n", ''],
    ['truncate keeps pending approvals', 'src/FancyChat.php', "if (in_array(\$a['approvalId'], \$rowIds, true) && \$a['state'] === 'pending'", 'if (false'],
    ['any edit-resend policy accepted', 'src/FancyChat.php', "if (! in_array(\$policy, ['branch', 'truncate'], true)) {", 'if (false) {'],
    ['server lets a held step go', 'src/FancyChat.php', "\$error = \$check['ok'] ? null : \$check['error'];", '$error = null;'],
    ['held step released while pending', 'src/Contract/Plan.php', "if (in_array(\$approval['state'] ?? null, self::RELEASED_BY, true)) {", "if ((\$approval['state'] ?? null) !== 'deciding') {"],
    ['dropping a held step releases it', 'src/Contract/Plan.php', "if (\$after === null) {\n                return ['ok' => false, 'error' => 'plan.held'];", "if (\$after === null) {\n                continue;"],
    ['rejected step may run', 'src/Contract/Plan.php', "in_array(\$approval['state'] ?? null, self::REFUSED_BY, true) && in_array(\$after['status'], ['skipped', 'failed'], true)", "in_array(\$approval['state'] ?? null, self::REFUSED_BY, true)"],
    ['projection skips the plan guard', 'src/Contract/Projection.php', "if (! Plan::check(\$i === null ? [] : \$state['plans'][\$i]['steps'], \$data['steps'], \$state['approvals'])['ok']) {", 'if (false) {'],
    ['branch rows not recorded', 'src/Contract/Projection.php', "\$state['branches'][] = [", '$unused[] = ['],
    ['wire sends [] for an empty map', 'src/Contract/Json.php', "if ((\$key !== null && in_array(\$key, self::MAP_KEYS, true)) || \$inMapList) {", 'if (false) {'],
    // Quick replies (CC-fancy-0065): the projection and the contract port.
    ['qr: not a core event type', 'src/Contract/Envelope.php', "        'suggestions.updated',\n", ''],
    ['qr: a human sets suggestions', 'src/Contract/Projection.php', "(\$event['actor']['kind'] ?? null) === 'human'\n                    || ", ''],
    ['qr: suggestions for an older turn', 'src/Contract/Projection.php', "|| \$last['turnId'] !== \$data['turnId']", '|| false'],
    ['qr: suggestions after a failed turn', 'src/Contract/Projection.php', "|| \$last['outcome'] !== 'completed'\n", "|| false\n"],
    ['qr: an empty list is kept', 'src/Contract/Projection.php', "\$state['suggestions'] = \$checked['items'] === [] ? null :", "\$state['suggestions'] = false ? null :"],
    ['qr: a new turn keeps old suggestions', 'src/Contract/Projection.php', "                \$state['suggestions'] = null;\n                break;", '                break;'],
    ['qr: duplicate ids', 'src/Contract/Suggestions.php', " || isset(\$ids[\$item['id']])", ''],
    ['qr: control characters in an item', 'src/Contract/Suggestions.php', "&& preg_match('/[\\p{Cc}\\p{Cf}]/u', \$text) === 0", ''],
    ['qr: sanitize keeps control characters', 'src/Contract/Suggestions.php', "preg_replace('/\\p{Cc}/u', ' ', \$text)", '($text)'],
    ['qr: sanitize keeps format characters', 'src/Contract/Suggestions.php', "preg_replace('/\\p{Cf}/u', '', \$text)", '($text)'],
    ['qr: sanitize keeps a long one', 'src/Contract/Suggestions.php', " || mb_strlen(\$text, 'UTF-8') > \$maxChars", ''],
    ['qr: sanitize counts bytes', 'src/Contract/Suggestions.php', "mb_strlen(\$text, 'UTF-8') > \$maxChars", 'strlen($text) > $maxChars'],
    ['qr: sanitize ignores the count', 'src/Contract/Suggestions.php', "if (count(\$out) >= \$maxCount) {", 'if (false) {'],
    ['qr: sanitize keeps duplicates', 'src/Contract/Suggestions.php', " || isset(\$seen[\$text])", ''],
    ['qr: sanitize keeps a typed-approval phrase', 'src/Contract/Suggestions.php', "isset(\$refused[TypedApproval::normalize(\$text)])", 'isset($refused[$text])'],
    ['qr: sanitize takes non-strings', 'src/Contract/Suggestions.php', "if (! is_string(\$item) || ! mb_check_encoding(\$item, 'UTF-8')) {", "if (\$item === null) {"],
    // Quick replies: the server.
    ['qr: on by default', 'config/fancy-chat.php', "    'suggestions' => [\n        'enabled' => false,", "    'suggestions' => [\n        'enabled' => true,"],
    ['qr: a backend may emit suggestions', 'src/FancyChat.php', "        'suggestions.updated',\n        // The", '        // The'],
    ['qr: offered while switched off', 'src/FancyChat.php', "        if (\$this->cfg('suggestions.enabled', false) !== true || ! \$this->backend instanceof SuggestsReplies) {", "        if (! \$this->backend instanceof SuggestsReplies) {"],
    ['qr: generated while switched off', 'src/FancyChat.php', "            if (\$this->cfg('suggestions.enabled', false) !== true || ! \$backend instanceof SuggestsReplies) {", "            if (! \$backend instanceof SuggestsReplies) {"],
    ['qr: every mode gets them', 'src/FancyChat.php', ' || ! in_array($mode, $modes, true)', ''],
    ['qr: a zero count still calls the model', 'src/FancyChat.php', "            if (\$maxCount === 0) {\n                return;\n            }\n", ''],
    ['qr: inputs not cut', 'src/FancyChat.php', "mb_substr(\$target['user'], 0, \$maxInput, 'UTF-8'),", "\$target['user'],"],
    ['qr: output not sanitized', 'src/FancyChat.php', "\$items = Suggestions::sanitize(\$raw, ['maxCount' => \$maxCount, 'maxChars' => \$maxChars], \$this->refusedPhrases());", "\$items = Suggestions::sanitize(\$raw, ['maxCount' => 99, 'maxChars' => 999], \$this->refusedPhrases());"],
    ['qr: stale replies appended', 'src/FancyChat.php', "if (\$items === [] || \$this->suggestionTarget(\$this->snapshot(\$threadId), \$turnId) === null) {", "if (\$items === []) {"],
    ['qr: a generation error is not logged', 'src/FancyChat.php', "            \$this->append(\$threadId, ['type' => 'suggestions.updated', 'turnId' => \$turnId, 'data' => ['turnId' => \$turnId, 'items' => \$items]]);\n        } catch (Throwable \$e) {\n            \$this->report(\$e);", "            \$this->append(\$threadId, ['type' => 'suggestions.updated', 'turnId' => \$turnId, 'data' => ['turnId' => \$turnId, 'items' => \$items]]);\n        } catch (Throwable \$e) {"],
    ['qr: an older turn is a target', 'src/FancyChat.php', "\$last['turnId'] !== \$turnId || ", ''],
    ['qr: a failed turn is a target', 'src/FancyChat.php', " || \$last['outcome'] !== 'completed') {", ') {'],
    ['qr: English phrases not refused', 'src/FancyChat.php', "\$out = [...TypedApproval::ENGLISH['approve'], ...TypedApproval::ENGLISH['reject']];", '$out = [];'],
    ['qr: host phrases not refused', 'src/FancyChat.php', "                    if (is_string(\$phrase)) {\n                        \$out[] = \$phrase;", "                    if (false) {\n                        \$out[] = \$phrase;"],
    ['qr: offered before the next turn is dequeued', 'src/FancyChat.php', "            \$this->dequeueNext(\$threadId);\n            // After the settle", "            \$this->offerSuggestions(\$threadId, \$turnId);\n            \$this->dequeueNext(\$threadId);\n            // After the settle"],
    ['deep parts stored', 'src/Contract/Parts.php', "if (\$bytes === null) {", 'if (false) {'],
    ['deep events stored', 'src/FancyChat.php', "if (\$bytes === null) {", 'if (false) {'],
    ['a stored event as deep as before unreadable', 'src/Contract/Json.php', 'READ_DEPTH = 1024', 'READ_DEPTH = 512'],
    ['write depth leaves no room for the snapshot', 'src/Contract/Json.php', 'MAX_DEPTH = 500', 'MAX_DEPTH = 512'],
    ['a decision after the deadline', 'src/FancyChat.php', "if (\$this->isPastDeadline(\$record)) {", 'if (false) {'],
    ['the deadline itself is still in time', 'src/FancyChat.php', "\$deadline !== null && \$this->now() >= \$deadline", "\$deadline !== null && \$this->now() > \$deadline"],
    ['a deadline that is no timestamp accepted', 'src/FancyChat.php', "if ((\$a['expiresAt'] ?? null) !== null && self::timestampMs(\$a['expiresAt']) === null) {", 'if (false) {'],
    ['a message queues behind an expired approval', 'src/FancyChat.php', "        \$this->expireApprovals(\$threadId);\n\n        \$messageId", '        $messageId'],
    ['the reaper leaves expired approvals', 'src/FancyChat.php', '$ended = $this->expireApprovalsLocked($threadId);', '$ended = 0;'],
    ['an expired turn keeps its other approvals', 'src/FancyChat.php', "            \$this->withdrawApprovals(\$threadId, \$turn['turnId'], \$state);\n            \$this->append(\$threadId, ['type' => 'turn.settled', 'turnId' => \$turn['turnId'], 'data' => ['turnId' => \$turn['turnId'], 'action' => 'reap', 'reason' => 'approval.expired']]);", "            \$this->append(\$threadId, ['type' => 'turn.settled', 'turnId' => \$turn['turnId'], 'data' => ['turnId' => \$turn['turnId'], 'action' => 'reap', 'reason' => 'approval.expired']]);"],
    ['nothing starts after an approval expired', 'src/FancyChat.php', "        if (\$count > 0) {\n            \$this->dequeueNext(\$threadId);", "        if (false) {\n            \$this->dequeueNext(\$threadId);"],
    ['a backend writes as a person', 'src/FancyChat.php', "if (\$v['ok'] && ! self::isAgentMessage(\$message)) {", 'if (false) {'],
    ['a backend names any author', 'src/FancyChat.php', "        return (\$author === null || (is_array(\$author) && (\$author['kind'] ?? null) === 'agent'))\n", "        return true\n"],
    ['a backend takes the user role', 'src/FancyChat.php', "            && (\$message['role'] ?? null) !== 'user'\n", ''],
    ['a backend queues a message', 'src/FancyChat.php', "            && (\$message['delivery'] ?? null) !== 'queued'\n", ''],
    ['a backend replaces a message', 'src/FancyChat.php', "            && (\$message['supersedes'] ?? null) === null;", ';'],
    ["a backend edits a person's message", 'src/FancyChat.php', "if ((\$message['author']['kind'] ?? null) === 'human') {", 'if (false) {'],
    ['a replaced message still delivered', 'src/FancyChat.php', "\$m['superseded'] || \$m['retracted'] ||", "\$m['retracted'] ||"],
    ['a retracted message still delivered', 'src/FancyChat.php', "\$m['superseded'] || \$m['retracted'] ||", "\$m['superseded'] ||"],
    ['a replaced message keeps its place in the queue', 'src/FancyChat.php', "            \$this->dropWithdrawn(\$threadId);\n            \$this->append(\$threadId, ['type' => 'delivery.changed'", "            \$this->append(\$threadId, ['type' => 'delivery.changed'"],
    ['the queue delivers what was withdrawn meanwhile', 'src/FancyChat.php', "            \$this->dropWithdrawn(\$threadId);\n            \$state", "            \$state"],
    ['two options with one id', 'src/FancyChat.php', "if (count(array_unique(\$optionIds)) !== count(\$optionIds)) {", 'if (false) {'],
    ['an ambiguous option decides', 'src/FancyChat.php', "count(\$matches) === 1 ? \$matches[0] : null", "\$matches === [] ? null : \$matches[count(\$matches) - 1]"],
    ['a reaped turn keeps its approvals', 'src/FancyChat.php', '                    $this->withdrawApprovals($threadId, $turn[\'turnId\'], $state);
                    $this->append', '                    $this->append'],
    ['a decision for a turn reaped before', 'src/FancyChat.php', ' || (is_string($record[\'turnId\'] ?? null) && ($turn === null || in_array($turn[\'state\'], [\'settled\', \'cancelling\'], true)))', ''],
    ['what JSON cannot hold weighs nothing', 'src/Contract/Json.php', "return \$json === false ? null : strlen(\$json);", "return \$json === false && json_last_error() === JSON_ERROR_DEPTH ? null : strlen((string) \$json);"],
    ['a backend commits an undo', 'src/FancyChat.php', "        'undo.opened', 'undo.committed', 'undo.reverted',\n", ''],
    ["a backend writes the server's extension events", 'src/FancyChat.php', " || str_starts_with(\$type, 'x-fancy-chat.')", ''],
    ['an unconfirmed stop never ends', 'src/FancyChat.php', "        if (\$current === 'cancelling') {\n            // A stop", "        if (false) {\n            // A stop"],
    ['a run does not notice its stop', 'src/FancyChat.php', "                    \$current = 'cancelling';\n", ''],
    ['late events after a stop are kept', 'src/FancyChat.php', "                if (\$ended !== null) {\n", "                if (false) {\n"],
    ['a reaped run goes on', 'src/FancyChat.php', "if (\$ended === 'reap') {", 'if (false) {'],
    ['an interrupt ends as a stop', 'src/FancyChat.php', "\$this->store->claim('cancel:'.\$turnId, 'interrupt', 'done') ? 'interrupted' : 'cancelled'", "'cancelled'"],
    ['a parked turn waits for the backend to confirm', 'src/FancyChat.php', "in_array(\$turn['state'], ['pending', 'awaiting-human'], true)", 'false'],
    ['a turn stopped before its job stays open', 'src/FancyChat.php', '[\'pending\', \'awaiting-human\']', '[\'awaiting-human\']'],
    ['a turn is settled twice', 'src/FancyChat.php', "if (! \$this->turnIsSettled(\$threadId, \$turnId)) {", 'if (true) {'],
    ['a stopped turn still reports what it held', 'src/FancyChat.php', "foreach (\$ended === null ? \$this->heldHitl[\$turnId] ?? [] : [] as \$held) {", "foreach (\$this->heldHitl[\$turnId] ?? [] as \$held) {"],
    ['a line break ends a thread id', 'src/FancyChat.php', "{1,128}\$/D'", "{1,128}\$/'"],
    ['a line break ends an event type', 'src/Contract/Envelope.php', "[a-z0-9._-]*\$/D'", "[a-z0-9._-]*\$/'"],
    ['a line break ends a timestamp', 'src/Contract/Envelope.php', "\\d{2}:\\d{2})\$/D'", "\\d{2}:\\d{2})\$/'"],
    ['a line break ends a part kind', 'src/Contract/Parts.php', "[a-z0-9._-]*\$/D'", "[a-z0-9._-]*\$/'"],
    ['two messages at once start two turns', 'src/FancyChat.php', "if (! \$this->store instanceof LocksThreads || \$this->heldNudges !== null) {", 'if (true) {'],
    ['a nudge before the commit', 'src/FancyChat.php', "        if (\$this->heldNudges !== null) {\n            \$this->heldNudges[] = \$seq;\n\n            return;\n        }\n", ''],
    ['a job runs as often as it is delivered', 'src/FancyChat.php', 'if (! $taken) {', 'if (false) {'],
    ['a job forgets its ticket', 'src/Jobs/RunTurn.php', "        \$this->ticket = \$ticket;\n", ''],
    ['two threads share an approval id', 'src/FancyChat.php', "if (\$this->store->locate(\$id) !== \$threadId) {", 'if (false) {'],
    ['nothing starts after the reaper', 'src/FancyChat.php', 'if ($ended > 0) {', 'if (false) {'],
    ['the reaper starts what an idle thread left queued', 'src/FancyChat.php', 'if ($ended > 0) {', 'if (true) {'],
    ['a message comes round again after its turn ended', 'src/FancyChat.php', " || (\$turn['state'] ?? null) === 'settled')", ')'],
    ['late backend publication bypasses locked state', 'src/FancyChat.php', 'if (($turn[\'state\'] ?? null) !== \'running\') {', 'if (false) {'],
    ['terminal host approvals may publish', 'src/FancyChat.php', 'is_string($turnId) && ! $this->acceptsTurnEvents($threadId, $turnId)', 'false'],
    ['ticketless jobs enter the backend', 'src/FancyChat.php', 'if ($ticket === null) {', 'if (false) {'],
    ['ticket deadline allows its exact expiry', 'src/Store/MemoryThreadEventStore.php', '($row[\'expires\'] ?? 0) <= $nowMs', '($row[\'expires\'] ?? 0) < $nowMs'],
    ['database ticket deadline allows its exact expiry', 'src/Store/DatabaseThreadEventStore.php', '->where(\'expires_at_ms\', \'>\', $nowMs)', '->where(\'expires_at_ms\', \'>=\', $nowMs)'],
    ['memory tickets are never retired', 'src/Store/MemoryThreadEventStore.php', 'unset($this->hitl[$ticket]);', ';'],
    ['memory run cleanup deletes approvals', 'src/Store/MemoryThreadEventStore.php', '$row[\'kind\'] === \'run\' && ($row[\'expires\'] ?? 0) <= $nowMs', '($row[\'expires\'] ?? 0) <= $nowMs'],
    ['database run cleanup deletes approvals', 'src/Store/DatabaseThreadEventStore.php', '->where(\'kind\', \'run\')->where(fn ($q) =>', '->where(fn ($q) =>'],
    ['settlement callbacks run under the lock', 'src/FancyChat.php', '        if ($this->heldNudges !== null) {
            $this->heldSettled[] = $event;

            return;
        }', ''],
    ['parking id conflict leaves an orphan event', 'src/FancyChat.php', '$this->heldNudges !== null && $this->store instanceof LocksThreads', 'false'],
    ['review: public-application-resume', 'src/FancyChat.php', '        $this->resumeIfReady($threadId, $final[\'turnId\'] ?? null, $final, null);', ''],
    ['review: configured-migration', 'database/migrations/2026_12_22_000000_bound_fancy_chat_execution_tickets.php', 'Schema::connection(config(\'fancy-chat.connection\'))->table', 'Schema::table'],
    ['review: queued-resume-idle', 'src/FancyChat.php', '($this->store instanceof PendingExecutions && $this->store->executionIsWaiting($threadId, $turn[\'turnId\']))', 'false'],
    ['review: cancelling-job-arrival', 'src/FancyChat.php', 'if ($turn[\'state\'] === \'cancelling\') {
                // No start()', 'if (false) {
                // No start()'],
    ['review: terminal-hitl-cleanup', 'src/FancyChat.php', '                    $this->withdrawApprovals($threadId, $event[\'data\'][\'turnId\'], $this->snapshot($threadId));', ''],
    ['review: question-index-cleanup', 'src/FancyChat.php', '                $this->store->claim($question[\'questionId\'], \'open\', \'withdrawn\');', ''],
    ['review: ended-hitl-selection', 'src/FancyChat.php', 'if ($turn === null || in_array($turn[\'state\'], [\'settled\', \'cancelling\'], true)) {
                    continue;', 'if (false) {
                    continue;'],
    ['review: applying-resume-barrier', 'src/FancyChat.php', ' || $this->awaitsApplication($a)', ''],
    ['review: lost-apply-reaper', 'src/FancyChat.php', ' && ! $lostApply)', ')'],
    ['review: ended-apply-admission', 'src/FancyChat.php', 'if (is_string($record[\'turnId\'] ?? null) && ! $this->acceptsTurnEvents($threadId, $record[\'turnId\'])) {', 'if (false) {'],
    ['review: publish-held-running', 'src/FancyChat.php', '            if (($turn[\'state\'] ?? null) !== \'running\') {
                return null;
            }
            foreach ($prepared as $event)', '            if (false) {
                return null;
            }
            foreach ($prepared as $event)'],
    ['rereview: ended-answer-compatibility', 'src/FancyChat.php', 'if ($record[\'state\'] !== \'open\') {
                throw new ChatException(\'question.state\', 409);', 'if ($record[\'state\'] !== \'open\' || (is_string($record[\'turnId\'] ?? null) && ! $this->acceptsTurnEvents($threadId, $record[\'turnId\']))) {
                throw new ChatException(\'question.state\', 409);'],
    ['rereview: retired-question-answer-claim', 'src/FancyChat.php', '$ended && $this->store->claim($questionId, \'withdrawn\', \'answering\')', 'false'],
    ['rereview: single-decision-resume', 'src/FancyChat.php', '$this->applyStagedWriteOnce($threadId, $approvalId, $body[\'edited\'] ?? null, true);', '$this->applyStagedWrite($threadId, $approvalId, $body[\'edited\'] ?? null);'],
    ['rereview: running-stop-confirmation', 'src/FancyChat.php', 'if ($turn[\'idle\'] || $outcome === CancelOutcome::OK) {
            $this->settleCancelled', 'if ($turn[\'idle\'] || in_array($outcome, [CancelOutcome::OK, CancelOutcome::NO_TURN, CancelOutcome::NOT_RUNNING], true)) {
            $this->settleCancelled'],
    ['rereview: running-truncate-confirmation', 'src/FancyChat.php', 'if ($turn[\'idle\'] || $outcome === CancelOutcome::OK) {
                $this->settleIfOpen', 'if ($turn[\'idle\'] || in_array($outcome, [CancelOutcome::OK, CancelOutcome::NO_TURN, CancelOutcome::NOT_RUNNING], true)) {
                $this->settleIfOpen'],
    ['rereview: missing-writer-completion', 'src/FancyChat.php', 'if ($decision !== \'reject\' && is_string($writeName)) {', 'if ($decision !== \'reject\' && is_string($writeName) && isset($this->stagedWrites[$writeName])) {'],
    ['rereview: missing-writer-failure', 'src/FancyChat.php', '[\'ok\' => false, \'error\' => \'apply.unregistered\']', '[\'ok\' => true, \'error\' => \'apply.unregistered\']'],
    ['rereview: best-effort-expiry', 'src/FancyChat.php', '            try {
                $this->store->expireExecutions($this->now());
            } catch (Throwable $error) {
                // Collection is best effort. Ticket admission still enforces
                // expiry independently, even if the host\'s reporter fails.
                try {
                    $this->report($error);
                } catch (Throwable) {
                }
            }', '            $this->store->expireExecutions($this->now());'],
    ['rereview: best-effort-reporter', 'src/FancyChat.php', '                } catch (Throwable) {
                }
            }
        }
        $issued', '                } catch (Throwable) {
                    throw $error;
                }
            }
        }
        $issued'],
    ['rereview: ended-answer-no-resume', 'src/FancyChat.php', 'if ($turn === null || $turn[\'state\'] !== \'awaiting-human\') {', 'if ($turn === null) {'],
    ['rereview: direct-application-registration', 'src/FancyChat.php', 'if ($write === null && ! $failUnregistered) {', 'if (false) {'],
];

$failed = [];
$missing = [];
$checkOnly = in_array('--check-targets', $argv, true);
$timeout = max(1, (int) sweepOption($argv, 'timeout', '240'));
$mutations = sweepShard($mutations, $argv);
foreach ($mutations as [$name, $file, $search, $replace]) {
    $path = $root.'/'.$file;
    $original = (string) file_get_contents($path);
    $candidate = str_replace("\r\n", "\n", $original);
    if (! str_contains($candidate, $search)) {
        echo "MISSING  {$name}: pattern not found in {$file}\n";
        $missing[] = $name;

        continue;
    }
    if ($checkOnly) {
        continue;
    }
    try {
        file_put_contents($path, str_replace($search, $replace, $candidate));
        $code = sweepRun($root, ['FANCY_CHAT_SABOTAGE' => '1'] + getenv(), $timeout);
        if ($code === 0) {
            echo "SURVIVED {$name}\n";
            $failed[] = $name;
        } else {
            // A mutation that never finishes cannot pass unnoticed either.
            echo $code === null ? "caught   {$name} (no end within {$timeout} s)\n" : "caught   {$name}\n";
        }
    } finally {
        file_put_contents($path, $original);
    }
}

$total = count($mutations);
$caught = $total - count($failed) - count($missing);
if ($checkOnly) {
    echo "sabotage targets: {$total} checked, ".count($missing)." missing; no mutations executed\n";
    exit($missing !== [] ? 2 : 0);
}
echo "sabotage: {$total} mutations, {$caught} caught, ".count($failed).' survived, '.count($missing)." missing\n";
exit($missing !== [] ? 2 : ($failed !== [] ? 1 : 0));
