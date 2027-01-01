<?php

declare(strict_types=1);

require_once __DIR__ . '/state_store.php';
require_once __DIR__ . '/goals.php';
require_once __DIR__ . '/notes.php';
require_once __DIR__ . '/notepad.php';
require_once __DIR__ . '/habits.php';
require_once __DIR__ . '/chat_finance.php';
require_once __DIR__ . '/todo_handoff.php';

const ASSISTANT_TODOS = 'edi_todos_v1';
const ASSISTANT_MAX_CHANGES = 10;
const ASSISTANT_PROPOSAL_SECONDS = 300;
const ASSISTANT_CHANGES = ['add_task', 'complete_todo', 'add_subtasks', 'plan_todo', 'hand_off_todo', 'answer_agent', 'complete_habit', 'uncomplete_habit',
    'create_goal', 'set_goal', 'create_note', 'update_note', 'create_notepad', 'update_notepad', 'add_expense', 'add_income', 'add_category'];
/** The saved documents a change can touch, as they are when nothing is saved yet. */
const ASSISTANT_DOCUMENTS = [ASSISTANT_TODOS => ['tasks' => [], 'lists' => []], GOALS_KEY => ['goals' => []], NOTES_KEY => ['notes' => [], 'connections' => []],
    NOTEPAD_KEY => ['notes' => []], FINANCE_KEY => []];

/**
 * A change is described first and applied only after the user confirms it:
 * ['type' => …, 'key' => saved document or null, 'input' => …, 'label' => what the user sees, 'saved' => what the user sees afterwards].
 */
function assistant_no_match(string $message): ApiException
{
    return new ApiException(404, 'no_match', $message);
}

function assistant_stale(string $message = 'The workspace changed. Ask again.'): ApiException
{
    return new ApiException(409, 'proposal_stale', $message);
}

function assistant_normalize(string $text): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
}

function assistant_document(string $key, ?string $raw): array
{
    if ($raw === null) return ASSISTANT_DOCUMENTS[$key];
    $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new ApiException(409, 'invalid_workspace_state', 'The workspace document could not be read safely.');
    return $key === NOTEPAD_KEY ? notepad_document($value) : $value;
}

/**
 * Checks every change against the current data, each one seeing the ones before it. Writes nothing.
 * Returns what has to be kept until the user decides.
 */
function assistant_prepare(PDO $db, StateStore $store, mixed $intents): array
{
    if (!is_array($intents) || !array_is_list($intents) || !$intents || count($intents) > ASSISTANT_MAX_CHANGES) {
        throw new ApiException(422, 'validation_error', 'Send a list of 1 to ' . ASSISTANT_MAX_CHANGES . ' changes.');
    }
    $documents = [];
    $revisions = [];
    $changes = [];
    foreach ($intents as $intent) {
        $action = is_array($intent) ? $intent['action'] ?? null : null;
        if (!in_array($action, ASSISTANT_CHANGES, true)) throw new ApiException(422, 'validation_error', 'Choose one of the listed actions.');
        $key = assistant_change_key($action);
        if ($key !== null && !isset($documents[$key])) {
            $raw = $store->raw($key);
            $documents[$key] = assistant_document($key, $raw);
            $revisions[$key] = $raw === null ? null : hash('sha256', $raw);
        }
        // Models often send empty optional fields.
        $change = assistant_describe($db, $store, $documents, array_filter($intent, static fn ($value) => $value !== null && $value !== '')) + compact('key');
        // Handoffs look the to-do up in a document they do not write.
        if ($key !== null) assistant_write($documents, $change);
        $changes[] = $change;
    }
    return ['id' => api_uuid(), 'account' => life_os_user_id(), 'changes' => $changes, 'revisions' => $revisions, 'expires' => time() + ASSISTANT_PROPOSAL_SECONDS];
}

/** The part of a prepared proposal that the browser shows. */
function assistant_proposal(array $pending): array
{
    return ['id' => $pending['id'], 'keys' => array_keys($pending['revisions']), 'changes' => array_column($pending['changes'], 'label')];
}

function assistant_change_key(string $action): ?string
{
    return match ($action) {
        'add_task', 'complete_todo', 'add_subtasks' => ASSISTANT_TODOS,
        'create_goal', 'set_goal' => GOALS_KEY,
        'create_note', 'update_note' => NOTES_KEY,
        'create_notepad', 'update_notepad' => NOTEPAD_KEY,
        'add_expense', 'add_income', 'add_category' => FINANCE_KEY,
        default => null,
    };
}

function assistant_describe(PDO $db, StateStore $store, array $documents, array $intent): array
{
    return match ($intent['action']) {
        'add_task' => assistant_describe_task($intent),
        'complete_todo', 'add_subtasks' => assistant_describe_todo_edit($documents[ASSISTANT_TODOS], $intent),
        'plan_todo', 'hand_off_todo', 'answer_agent' => assistant_describe_handoff($db, $documents[ASSISTANT_TODOS] ?? assistant_document(ASSISTANT_TODOS, $store->raw(ASSISTANT_TODOS)), $intent),
        'complete_habit', 'uncomplete_habit' => assistant_describe_habit($db, $intent),
        'create_goal' => assistant_describe_goal($intent),
        'set_goal' => assistant_describe_progress($documents[GOALS_KEY], $intent),
        'create_note', 'update_note' => assistant_describe_note($documents[NOTES_KEY], $intent, false),
        'create_notepad', 'update_notepad' => assistant_describe_note($documents[NOTEPAD_KEY], $intent, true),
        'add_expense', 'add_income', 'add_category' => assistant_describe_finance($store, $documents[FINANCE_KEY], $intent),
    };
}

function assistant_title(array $intent): string
{
    return api_text($intent['title'] ?? '', 'title', 200, true);
}

function assistant_describe_task(array $intent): array
{
    $title = assistant_title($intent);
    $notes = api_text($intent['notes'] ?? '', 'notes', 500);
    $due = api_date($intent['due'] ?? null, 'due');
    $priority = api_enum($intent['priority'] ?? 'none', 'priority', ['none', 'low', 'medium', 'high']);
    $details = ($due ? "\nDue: $due" : '') . ($priority !== 'none' ? "\nPriority: $priority" : '') . ($notes !== '' ? "\n$notes" : '');
    return ['type' => 'add_task', 'input' => ['id' => api_uuid()] + compact('title', 'notes', 'due', 'priority'),
        'label' => "Add to Todo inbox: “{$title}”$details", 'saved' => 'Added to your Todo inbox.'];
}

/** An open to-do, by its ID or else by its exact title. */
function assistant_open_todo(array $document, array $intent): array
{
    $open = array_filter($document['tasks'] ?? [], static fn ($task) => empty($task['done']));
    $id = $intent['id'] ?? null;
    $title = $id === null ? assistant_normalize(assistant_title($intent)) : null;
    $matches = array_values(array_filter($open, static fn ($task) => $id !== null ? ($task['id'] ?? null) === $id : assistant_normalize($task['title'] ?? '') === $title));
    if (count($matches) !== 1) throw assistant_no_match('Use the exact unique title of an open Todo task.');
    return $matches[0];
}

function assistant_describe_todo_edit(array $document, array $intent): array
{
    $task = assistant_open_todo($document, $intent);
    if ($intent['action'] === 'complete_todo') {
        return ['type' => 'complete_todo', 'input' => ['id' => $task['id']], 'label' => 'Complete task: ' . $task['title'], 'saved' => 'Task completed.'];
    }
    $titles = $intent['items'] ?? null;
    if (!is_array($titles) || !array_is_list($titles) || !$titles || count($titles) > 20) throw new ApiException(422, 'validation_error', 'Give 1 to 20 subtasks in items.');
    $items = array_map(static fn ($title) => ['id' => api_uuid(), 'title' => api_text($title, 'items', 300, true), 'done' => false], $titles);
    return ['type' => 'add_subtasks', 'input' => ['id' => $task['id'], 'items' => $items],
        'label' => "Add subtasks to “{$task['title']}”:\n• " . implode("\n• ", array_column($items, 'title')), 'saved' => 'Subtasks added.'];
}

function assistant_describe_handoff(PDO $db, array $document, array $intent): array
{
    $task = assistant_open_todo($document, $intent);
    $row = handoff_row($db, $task['id']);
    $state = $row['state'] ?? null;
    // Confirming applies to exactly the state, and the question, shown in the preview.
    $seen = ['id' => $task['id'], 'title' => $task['title'], 'state' => $state, 'updated_at' => $row === null ? null : (int) $row['updated_at']];
    if ($intent['action'] === 'answer_agent') {
        if (!in_array($state, ['needs_input', 'done'], true)) throw assistant_no_match('No agent is waiting for an answer about this to-do.');
        $answer = api_text($intent['body'] ?? '', 'body', 2000, true);
        $about = $state === 'needs_input' ? "Answer the agent about “{$task['title']}”\nQuestion: {$row['question']}\nAnswer: " : "Send “{$task['title']}” back to the agent\nRemark: ";
        return ['type' => 'answer_agent', 'input' => $seen + compact('answer'), 'label' => $about . $answer, 'saved' => 'Answer sent. The to-do is queued for an agent again.'];
    }
    if ($state === 'working') throw assistant_no_match('An agent is already working on this to-do.');
    if ($state === 'needs_input') throw assistant_no_match('An agent is waiting for an answer about this to-do. Use answer_agent.');
    $plan = $intent['action'] === 'plan_todo';
    return ['type' => 'hand_off', 'input' => $seen + ['purpose' => $plan ? 'plan' : 'work'],
        'label' => ($plan ? "Ask an agent to plan “{$task['title']}”" : "Hand “{$task['title']}” to an agent") . (assistant_agents_connected($db) ? '' : "\nNo agent is connected yet, so it will wait. Connect one in Settings, Agents."), 'saved' => 'Queued for an agent.'];
}

function assistant_agents_connected(PDO $db): int
{
    return (int) todo_select($db, 'SELECT COUNT(*) AS total FROM agent_tokens WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ?', [api_now()])[0]['total'];
}

function assistant_describe_habit(PDO $db, array $intent): array
{
    $name = assistant_normalize(assistant_title($intent));
    $matches = array_values(array_filter(habits_active($db), static fn ($habit) => assistant_normalize($habit['name']) === $name));
    if (count($matches) !== 1) throw assistant_no_match('Use the exact unique name of an active habit.');
    $date = api_date($intent['date'] ?? api_today(), 'date');
    if (!$date || $date > api_today()) throw new ApiException(422, 'validation_error', 'Select today or a past date.');
    $done = $intent['action'] === 'complete_habit';
    return ['type' => 'habit', 'input' => ['id' => (int) $matches[0]['id'], 'name' => $matches[0]['name'], 'date' => $date, 'done' => $done],
        'label' => ($done ? 'Complete habit: ' : 'Undo habit completion: ') . $matches[0]['name'] . " ($date)", 'saved' => 'Habit completion saved.'];
}

function assistant_describe_goal(array $intent): array
{
    $goal = goals_validate(['title' => assistant_title($intent)] + (isset($intent['deadline']) ? ['deadline' => api_date($intent['deadline'], 'deadline')] : []), [], true);
    return ['type' => 'create_goal', 'input' => ['goal' => $goal], 'label' => 'Create goal: ' . $goal['title'] . ($goal['deadline'] ? " ({$goal['deadline']})" : ''), 'saved' => 'Goal created.'];
}

function assistant_describe_progress(array $document, array $intent): array
{
    $percent = is_numeric($intent['percent'] ?? null) ? (float) $intent['percent'] : -1.0;
    if ($percent < 0 || $percent > 100) throw assistant_no_match('Enter a percentage from 0 to 100.');
    $name = assistant_normalize(preg_replace('/^[\s"\'«»“”]+|[\s"\'«»“”]+$/u', '', assistant_title($intent)));
    $matches = array_values(array_filter($document['goals'] ?? [], static fn (array $goal): bool => ($goal['status'] ?? '') !== 'archived' && assistant_normalize((string) $goal['title']) === $name));
    if (count($matches) !== 1) throw assistant_no_match('I could not find one unambiguous goal. Use its exact unique title.');
    $measures = goals_measures($matches[0]);
    if (goals_progress_source($matches[0]) !== 'measure' || count($measures) !== 1 || ($measures[0]['target'] ?? 0) <= 0) {
        throw assistant_no_match('You can set a percentage directly only for a goal with one numeric measure.');
    }
    if (($measures[0]['current'] ?? 0) == $measures[0]['target'] * ($percent / 100)) throw assistant_no_match('The goal was already at that progress.');
    return ['type' => 'set_goal', 'input' => ['id' => (string) $matches[0]['id'], 'percent' => $percent], 'label' => "Set “{$matches[0]['title']}” to $percent%", 'saved' => 'Goal progress updated.'];
}

function assistant_describe_note(array $document, array $intent, bool $notepad): array
{
    $title = assistant_title($intent);
    $body = api_text($intent['body'] ?? '', 'body', 1500, true);
    $create = str_starts_with($intent['action'], 'create');
    $target = [];
    if (!$create) {
        $matches = array_values(array_filter($document['notes'], static fn ($note) =>
            ($notepad || notes_visible($note, false, false)) && assistant_normalize($note['title'] ?? '') === assistant_normalize($title)));
        if (count($matches) !== 1) throw assistant_no_match('Use the exact unique title of a visible note.');
        $target = $matches[0];
    }
    $fields = $create ? compact('title', 'body') : compact('body');
    $record = $notepad ? notepad_validate($fields, $target) : notes_validate($fields, $target, $create);
    return ['type' => 'save_note', 'input' => compact('record', 'create'), 'label' => ($create ? 'Create: ' : 'Replace body: ') . $record['title'] . "\n$body", 'saved' => 'Note saved.'];
}

function assistant_currency(StateStore $store): string
{
    return $store->raw('edi_currency_v1') ?: LIFE_OS_CURRENCY;
}

function assistant_describe_finance(StateStore $store, array $periods, array $intent): array
{
    $period = finance_active($store, $periods);
    $ledger = $periods[$period] ?? null;
    foreach (['categories', 'expenses', 'incomes'] as $field) {
        if (!is_array($ledger[$field] ?? null) || !array_is_list($ledger[$field])) throw assistant_no_match('Open an active period in Finance first.');
    }
    $unit = assistant_currency($store);
    $edit = chat_finance_item($ledger, $intent, $unit);
    return ['type' => 'finance', 'input' => compact('period', 'unit') + ['collection' => $edit['collection'], 'item' => $edit['item']], 'label' => $edit['label'] . ' · ' . $period, 'saved' => 'Saved in Finance.'];
}

/** Applies one described change to documents in memory. */
function assistant_write(array &$documents, array $change): void
{
    $document = &$documents[$change['key']];
    $input = $change['input'];
    match ($change['type']) {
        'add_task' => $document['tasks'][] = ['id' => $input['id'], 'title' => $input['title'], 'notes' => $input['notes'], 'due' => $input['due'], 'priority' => $input['priority'],
            'listId' => null, 'done' => false, 'subtasks' => [], 'createdAt' => api_now(), 'updatedAt' => api_now(), 'completedAt' => null],
        'complete_todo' => assistant_edit($document['tasks'], $input['id'], static fn ($task) => ['done' => true, 'completedAt' => api_now(), 'updatedAt' => api_now()] + $task),
        'add_subtasks' => assistant_edit($document['tasks'], $input['id'], static fn ($task) => ['subtasks' => [...($task['subtasks'] ?? []), ...$input['items']], 'updatedAt' => api_now()] + $task),
        'create_goal' => $document['goals'][] = $input['goal'],
        'set_goal' => assistant_edit($document['goals'], $input['id'], static fn ($goal) => assistant_goal_at($goal, $input['percent'])),
        'finance' => $document[$input['period']][$input['collection']][] = $input['item'],
        'save_note' => assistant_write_note($document, $change['key'] === NOTEPAD_KEY, $input),
    };
}

/** Replaces one record of a list with an edited copy. */
function assistant_edit(array &$records, string $id, callable $edit): void
{
    foreach ($records as $index => $record) {
        if ((string) ($record['id'] ?? '') !== $id) continue;
        $records[$index] = $edit($record);
        return;
    }
    throw assistant_stale();
}

function assistant_goal_at(array $goal, float $percent): array
{
    $measure = goals_measures($goal)[0];
    // Validate canonical numeric data without dropping opaque measure metadata.
    $fields = array_intersect_key($measure, array_flip(['id', 'metric', 'target', 'unit']));
    $fields['metric'] ??= ($goal['metric'] ?? '') ?: 'Progress';
    $fields['unit'] ??= $goal['unit'] ?? '';
    $fields['current'] = $measure['target'] * ($percent / 100);
    $valid = goals_validate(['measures' => [$fields]], $goal);
    $valid['measures'][0] += $measure;
    return $valid;
}

function assistant_write_note(array &$document, bool $notepad, array $input): void
{
    $record = $input['record'];
    if (!$input['create']) {
        assistant_edit($document['notes'], (string) $record['id'], static fn ($note) => !$notepad && !empty($note['secret']) ? throw assistant_stale() : $record);
    } elseif ($notepad) {
        if (count($document['notes']) >= 1000) throw new ApiException(422, 'limit_reached', 'Notepad supports at most 1000 documents.');
        $document['activeId'] ??= $record['id'];
        $document['notes'][] = $record;
    } else {
        $document['connections'] ??= [];
        $document['notes'][] = ['z' => max([0, ...array_column($document['notes'], 'z')]) + 1] + $record;
    }
    if ($notepad && strlen(json_encode($document, JSON_THROW_ON_ERROR)) > 1900000) throw new ApiException(422, 'limit_reached', 'Notepad storage limit reached.');
}

/**
 * Applies a prepared proposal: every change, or none. $seen holds the document revisions the browser has.
 */
function assistant_apply(PDO $db, StateStore $store, array $pending, array $seen): array
{
    // Sessions and JSON do not keep the order of keys.
    ksort($seen);
    $expected = $pending['revisions'];
    ksort($expected);
    if ($seen !== $expected) throw assistant_stale();
    todo_transaction($db, static function () use ($db, $store, $pending, $expected): void {
        foreach ($pending['changes'] as $change) {
            if ($change['type'] === 'finance' && (assistant_currency($store) !== $change['input']['unit'] || finance_active($store, assistant_document(FINANCE_KEY, $store->raw(FINANCE_KEY))) !== $change['input']['period'])) {
                throw assistant_stale('The period or currency changed. Ask again.');
            }
        }
        if ($expected) {
            $store->mutate(array_intersect_key(ASSISTANT_DOCUMENTS, $expected), static function (array &$documents) use ($pending): void {
                if (isset($documents[NOTEPAD_KEY])) $documents[NOTEPAD_KEY] = notepad_document($documents[NOTEPAD_KEY]);
                foreach ($pending['changes'] as $change) if ($change['key'] !== null) assistant_write($documents, $change);
            }, $expected);
        }
        // To-dos added above exist by now, so they can be handed off in the same proposal.
        foreach ($pending['changes'] as $change) if ($change['key'] === null) assistant_act($db, $store, $change);
    });
    $updates = [];
    foreach (array_keys($expected) as $key) {
        $raw = (string) $store->raw($key);
        $updates[$key] = ['value' => $raw, 'revision' => hash('sha256', $raw)];
    }
    $types = array_column($pending['changes'], 'type');
    $handoffs = array_filter($pending['changes'], static fn ($change) => in_array($change['type'], ['hand_off', 'answer_agent'], true));
    return ['reply' => count($types) === 1 ? $pending['changes'][0]['saved'] : 'All ' . count($types) . ' changes were saved.', 'updates' => (object) $updates,
        'habitsChanged' => in_array('habit', $types, true), 'handoffs' => array_values(array_map(static fn ($change) => ['id' => $change['input']['id'], 'title' => $change['input']['title']], $handoffs))];
}

/** The changes that are not part of a saved document. */
function assistant_act(PDO $db, StateStore $store, array $change): void
{
    $input = $change['input'];
    if ($change['type'] === 'habit') {
        $matches = array_filter(habits_active($db), static fn ($habit) => (int) $habit['id'] === $input['id'] && $habit['name'] === $input['name']);
        if (count($matches) !== 1) throw assistant_stale('Habit changed. Ask again.');
        habits_set_completion($db, $input['id'], $input['date'], $input['done']);
        return;
    }
    $row = handoff_row($db, $input['id']);
    if (($row['state'] ?? null) !== $input['state'] || ($row === null ? null : (int) $row['updated_at']) !== $input['updated_at']) throw assistant_stale('The agent changed this to-do. Ask again.');
    if ($change['type'] === 'answer_agent') handoff_answer($db, $store, $input['id'], $input['answer']);
    else handoff_give($db, $store, $input['id'], $input['purpose']);
}
