<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_plans.php';

/**
 * The handoff between the user and agents. State rules ported from agentic-todo
 * (https://github.com/g7xu/agentic-todo, src/lib/data/agent-tasks.ts, MIT, Copyright (c) Guoxuan Xu).
 *
 * Agents never write the todo document: a suggested todo waits here until the browser adds it, and only the user completes one.
 * Rows of a todo that was deleted or completed are ignored, so closing a todo ends its handoff.
 */
const HANDOFF_PURPOSES = ['work', 'plan'];
const HANDOFF_LEASE_MINUTES = 30;
const HANDOFF_LEASE_MAXIMUM = 240;
const HANDOFF_LOG_LIMIT = 20;
const HANDOFF_SUGGESTION_LIMIT = 20;
/** What an agent may propose. The state, goal and deadline stay the user's. */
const HANDOFF_PROPOSAL_INPUTS = ['dimension_id', 'consequence', 'estimate_minutes', 'lead_days', 'weekly_pace_minutes', 'opportunity_ends_on'];
const HANDOFF_PROPOSAL_FIELDS = [...HANDOFF_PROPOSAL_INPUTS, 'route', 'brief', 'proposed_due', 'proposed_due_url', 'proposed_due_certainty', 'steps', 'sources'];

function handoff_error(string $code): ApiException
{
    return new ApiException(409, $code, match ($code) {
        'todo_closed' => 'This to-do is already completed.',
        'not_ready' => 'This to-do is not waiting for an agent.',
        'already_claimed' => 'Another agent is working on this to-do.',
        'blocked' => 'This to-do is waiting for another one.',
        'claim_lost' => 'This claim is no longer valid. Claim the to-do again before writing.',
        'nothing_to_answer' => 'No agent is waiting for an answer.',
    });
}

/** The to-do, which must exist and still be open. */
function handoff_todo(StateStore $store, string $id): array
{
    $task = todo_documents($store)[$id] ?? throw new ApiException(404, 'not_found', 'To-do not found.');
    if (($task['done'] ?? false) === true) throw handoff_error('todo_closed');
    return $task;
}

/** Inside a transaction this also keeps other writers out until it ends. */
function handoff_row(PDO $db, string $id): ?array
{
    $lock = $db->inTransaction() && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    return todo_select($db, 'SELECT * FROM todo_handoffs WHERE user_id = ? AND todo_id = ?' . $lock, [$id])[0] ?? null;
}

/** Safe to show anywhere: the claim ID is a secret of the agent that holds it. */
function handoff_view(array $row, int $now): array
{
    $row = todo_integers($row, ['claim_expires_at', 'updated_at']);
    return ['todo_id' => $row['todo_id'], 'state' => $row['state'], 'purpose' => $row['purpose'], 'title' => $row['title'], 'why' => $row['why'],
        'question' => $row['question'], 'suggested_answer' => $row['suggested_answer'], 'agent' => $row['agent_name'], 'claim_expires_at' => $row['claim_expires_at'],
        'stalled' => $row['state'] === 'working' && $row['claim_expires_at'] < $now, 'updated_at' => $row['updated_at']];
}

function handoff_update(PDO $db, string $id, array $changes, int $now): void
{
    $changes['updated_at'] = $now;
    $set = implode(', ', array_map(static fn ($column) => "$column = ?", array_keys($changes)));
    $db->prepare("UPDATE todo_handoffs SET $set WHERE user_id = ? AND todo_id = ?")->execute([...array_values($changes), life_os_user_id(), $id]);
}

function handoff_log(PDO $db, string $id, string $author, string $kind, string $content, int $now, ?string $agent = null): void
{
    $db->prepare('INSERT INTO todo_activity (user_id, todo_id, author, agent_name, kind, content, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([life_os_user_id(), $id, $author, $agent, $kind, $content, $now]);
}

/** The newest entries, oldest first. */
function handoff_activity(PDO $db, string $id, int $limit = HANDOFF_LOG_LIMIT): array
{
    $rows = todo_select($db, 'SELECT author, agent_name, kind, content, created_at FROM todo_activity WHERE user_id = ? AND todo_id = ? ORDER BY id DESC LIMIT ' . $limit, [$id]);
    return array_map(static fn ($row) => todo_integers($row, ['created_at']), array_reverse($rows));
}

/** Handoffs that still matter, by to-do ID: open to-dos, and suggestions that are not to-dos yet. */
function handoff_all(PDO $db, StateStore $store, ?int $now = null): array
{
    $tasks = todo_documents($store);
    $active = [];
    foreach (todo_select($db, 'SELECT * FROM todo_handoffs WHERE user_id = ? ORDER BY updated_at, todo_id') as $row) {
        $task = $tasks[$row['todo_id']] ?? null;
        $open = $task ? ($task['done'] ?? false) !== true : $row['state'] === 'suggested';
        if ($open) $active[$row['todo_id']] = ['title' => $task ? (string) ($task['title'] ?? '') : $row['title']] + handoff_view($row, $now ?? api_now());
    }
    return $active;
}

/** What needs the user: questions first, then finished work, then suggestions. */
function handoff_waiting(PDO $db, StateStore $store): array
{
    $order = ['needs_input' => 0, 'done' => 1, 'suggested' => 2];
    $waiting = array_values(array_filter(handoff_all($db, $store), static fn ($row) => isset($order[$row['state']])));
    usort($waiting, static fn ($a, $b) => $order[$a['state']] <=> $order[$b['state']]);
    return $waiting;
}

// --- The user's side -------------------------------------------------------

function handoff_read(PDO $db, StateStore $store, string $id): array
{
    todo_require($store, $id);
    $row = handoff_row($db, $id);
    return ['handoff' => $row ? handoff_view($row, api_now()) : null, 'activity' => handoff_activity($db, $id, 100)];
}

/** Queues a to-do. One an agent is working on, or has a question about, stays as it is. */
function handoff_give(PDO $db, StateStore $store, string $id, string $purpose = 'work', ?int $now = null): array
{
    handoff_todo($store, $id);
    $now ??= api_now();
    todo_transaction($db, function () use ($db, $id, $purpose, $now): void {
        $row = handoff_row($db, $id);
        if (!$row) todo_write_row($db, 'todo_handoffs', ['todo_id' => $id, 'state' => 'ready', 'purpose' => $purpose, 'updated_at' => $now]);
        elseif (in_array($row['state'], ['suggested', 'ready', 'done'], true)) handoff_update($db, $id, ['state' => 'ready', 'purpose' => $purpose], $now);
    });
    return handoff_read($db, $store, $id);
}

/** Ends the handoff in any state; a working agent's next write fails. Also dismisses a suggestion. The activity stays. */
function handoff_take_back(PDO $db, string $id): void
{
    $db->prepare('DELETE FROM todo_handoffs WHERE user_id = ? AND todo_id = ?')->execute([life_os_user_id(), $id]);
}

/** Answers a question, or sends finished work back with a remark. Either way the to-do is queued again. */
function handoff_answer(PDO $db, StateStore $store, string $id, string $answer, ?int $now = null): array
{
    handoff_todo($store, $id);
    $now ??= api_now();
    todo_transaction($db, function () use ($db, $id, $answer, $now): void {
        if (!in_array(handoff_row($db, $id)['state'] ?? null, ['needs_input', 'done'], true)) throw handoff_error('nothing_to_answer');
        handoff_update($db, $id, ['state' => 'ready', 'question' => null, 'suggested_answer' => null], $now);
        handoff_log($db, $id, 'user', 'answer', $answer, $now);
    });
    return handoff_read($db, $store, $id);
}

// --- The agent's side ------------------------------------------------------

function handoff_lease(mixed $minutes): int
{
    return ($minutes === null ? HANDOFF_LEASE_MINUTES : todo_integer($minutes, 'lease_minutes', 1, HANDOFF_LEASE_MAXIMUM)) * 60000;
}

/** One to-do as an agent sees it. */
function handoff_detail(PDO $db, StateStore $store, string $id): array
{
    $task = handoff_todo($store, $id);
    $row = handoff_row($db, $id);
    $subtasks = array_map(static fn ($sub) => ['id' => $sub['id'] ?? null, 'title' => $sub['title'] ?? '', 'done' => ($sub['done'] ?? false) === true], is_array($task['subtasks'] ?? null) ? $task['subtasks'] : []);
    return ['todo' => ['id' => $id, 'title' => (string) ($task['title'] ?? ''), 'notes' => (string) ($task['notes'] ?? ''), 'due' => $task['due'] ?? '', 'subtasks' => $subtasks],
        'plan' => todo_plan_read($db, $store, $id), 'handoff' => $row ? handoff_view($row, api_now()) : null, 'activity' => handoff_activity($db, $id)];
}

/** One conditional write decides the winner: the to-do is ready, or its last claim ran out. */
function handoff_try_claim(PDO $db, string $id, string $agent, int $lease, int $now): ?string
{
    $claim = api_uuid();
    $update = $db->prepare("UPDATE todo_handoffs SET state = 'working', claim_id = ?, claim_expires_at = ?, agent_name = ?, updated_at = ?
        WHERE user_id = ? AND todo_id = ? AND (state = 'ready' OR (state = 'working' AND claim_expires_at < ?))");
    $update->execute([$claim, $now + $lease, $agent, $now, life_os_user_id(), $id, $now]);
    return $update->rowCount() === 1 ? $claim : null;
}

function handoff_claimed(PDO $db, StateStore $store, string $id, string $claim, int $expires): array
{
    return ['claim_id' => $claim, 'claim_expires_at' => $expires] + handoff_detail($db, $store, $id);
}

function handoff_claim(PDO $db, StateStore $store, string $id, string $agent, mixed $lease = null, ?int $now = null): array
{
    handoff_todo($store, $id);
    $now ??= api_now();
    $lease = handoff_lease($lease);
    if (isset(todo_blockers($db, todo_documents($store))[$id])) throw handoff_error('blocked');
    $claim = handoff_try_claim($db, $id, $agent, $lease, $now);
    if ($claim === null) throw handoff_error((handoff_row($db, $id)['state'] ?? null) === 'working' ? 'already_claimed' : 'not_ready');
    return handoff_claimed($db, $store, $id, $claim, $now + $lease);
}

/** The most urgent to-do that is waiting, in the order Now shows, or null. An agent that loses a race takes the next one. */
function handoff_claim_next(PDO $db, StateStore $store, string $agent, ?string $purpose = null, mixed $lease = null, ?int $now = null): ?array
{
    $now ??= api_now();
    $lease = handoff_lease($lease);
    $waiting = array_filter(handoff_all($db, $store, $now), static fn ($row) => ($row['state'] === 'ready' || $row['stalled']) && ($purpose === null || $row['purpose'] === $purpose));
    if (!$waiting) return null;
    foreach (todo_ranking($db, $store)['tasks'] as $ranked) {
        if (!isset($waiting[$ranked['id']]) || $ranked['blockedBy']) continue;
        $claim = handoff_try_claim($db, $ranked['id'], $agent, $lease, $now);
        if ($claim !== null) return handoff_claimed($db, $store, $ranked['id'], $claim, $now + $lease);
    }
    return null;
}

/**
 * Runs a write for the agent that holds the claim. An expired lease alone does not end a claim:
 * only another agent taking over does, and that replaces the claim ID.
 */
function handoff_held(PDO $db, StateStore $store, string $id, string $claim, callable $write): void
{
    handoff_todo($store, $id);
    todo_transaction($db, function () use ($db, $id, $claim, $write): void {
        $row = handoff_row($db, $id);
        if (!$row || $row['state'] !== 'working' || !hash_equals((string) $row['claim_id'], $claim)) throw handoff_error('claim_lost');
        $write($row);
    });
}

/** Ends the claim with a new state and one entry in the log. */
function handoff_leave(PDO $db, StateStore $store, string $id, string $claim, array $changes, string $kind, string $content, ?int $now): array
{
    $now ??= api_now();
    handoff_held($db, $store, $id, $claim, function (array $row) use ($db, $id, $changes, $kind, $content, $now): void {
        handoff_update($db, $id, $changes + ['claim_id' => null, 'claim_expires_at' => null], $now);
        if ($content !== '') handoff_log($db, $id, 'agent', $kind, $content, $now, $row['agent_name']);
    });
    return ['todo_id' => $id, 'state' => $changes['state']];
}

/** A note for the user. It also renews the lease. */
function handoff_progress(PDO $db, StateStore $store, string $id, string $claim, string $note, mixed $lease = null, ?int $now = null): array
{
    $now ??= api_now();
    $expires = $now + handoff_lease($lease);
    handoff_held($db, $store, $id, $claim, function (array $row) use ($db, $id, $note, $expires, $now): void {
        handoff_update($db, $id, ['claim_expires_at' => $expires], $now);
        handoff_log($db, $id, 'agent', 'progress', $note, $now, $row['agent_name']);
    });
    return ['todo_id' => $id, 'state' => 'working', 'claim_expires_at' => $expires];
}

function handoff_ask(PDO $db, StateStore $store, string $id, string $claim, string $question, string $suggested, ?int $now = null): array
{
    return handoff_leave($db, $store, $id, $claim, ['state' => 'needs_input', 'question' => $question, 'suggested_answer' => $suggested], 'question', $question, $now);
}

function handoff_release(PDO $db, StateStore $store, string $id, string $claim, string $note = '', ?int $now = null): array
{
    return handoff_leave($db, $store, $id, $claim, ['state' => 'ready'], 'released', $note, $now);
}

/** The agent is finished; the to-do stays open until the user completes it. */
function handoff_finish(PDO $db, StateStore $store, string $id, string $claim, string $report, ?int $now = null): array
{
    return handoff_leave($db, $store, $id, $claim, ['state' => 'done'], 'report', $report, $now);
}

/** Saves a plan as a proposal. Values that are already filled in win, and a proposed date needs its source. */
function handoff_propose(PDO $db, StateStore $store, string $id, string $claim, array $proposal): array
{
    api_fields($proposal, HANDOFF_PROPOSAL_FIELDS);
    if (!$proposal) throw new ApiException(422, 'validation_error', 'A proposal needs at least one field.');
    if (isset($proposal['proposed_due']) && (!isset($proposal['proposed_due_url']) || !in_array($proposal['proposed_due_certainty'] ?? null, ['official', 'inferred'], true))) {
        throw new ApiException(422, 'validation_error', 'A proposed date needs proposed_due_url, and proposed_due_certainty official or inferred.');
    }
    $kept = [];
    handoff_held($db, $store, $id, $claim, function () use ($db, $store, $id, $proposal, &$kept): void {
        $current = todo_plan_read($db, $store, $id);
        if ($current['state'] === 'accepted') throw new ApiException(409, 'plan_accepted', 'The user already accepted a plan for this to-do.');
        $kept = array_values(array_filter(HANDOFF_PROPOSAL_INPUTS, static fn ($field) => array_key_exists($field, $proposal) && $current[$field] !== null && $current[$field] !== $proposal[$field]));
        todo_plan_save($db, $store, $id, ['state' => 'proposed'] + array_diff_key($proposal, array_flip($kept)));
    });
    return ['plan' => todo_plan_read($db, $store, $id), 'kept' => $kept];
}

/** Proposes a new to-do. Nothing happens with it until the user accepts. */
function handoff_suggest(PDO $db, StateStore $store, string $agent, string $title, string $why, ?int $now = null): array
{
    $pending = array_filter(handoff_all($db, $store), static fn ($row) => $row['state'] === 'suggested');
    if (count($pending) >= HANDOFF_SUGGESTION_LIMIT) throw new ApiException(409, 'too_many_suggestions', 'The user has not looked at the earlier suggestions yet.');
    $now ??= api_now();
    $id = api_uuid();
    todo_write_row($db, 'todo_handoffs', ['todo_id' => $id, 'state' => 'suggested', 'purpose' => 'work', 'title' => $title, 'why' => $why, 'agent_name' => $agent, 'updated_at' => $now]);
    return handoff_view(handoff_row($db, $id), $now);
}
