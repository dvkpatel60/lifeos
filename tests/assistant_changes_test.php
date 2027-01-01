<?php

declare(strict_types=1);

// Proposals with several changes: previewed first, then applied together or not at all. In-memory SQLite.
require_once dirname(__DIR__) . '/lib/assistant_changes.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec("CREATE TABLE habits (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT, category TEXT DEFAULT '', color TEXT, icon TEXT, archived INTEGER DEFAULT 0, created_at TEXT)");
$db->exec('CREATE TABLE habit_logs (id INTEGER PRIMARY KEY, user_id INTEGER, habit_id INTEGER, log_date TEXT, done INTEGER, created_at TEXT, UNIQUE (habit_id, log_date))');
$db->exec('CREATE TABLE todo_handoffs (user_id INTEGER, todo_id TEXT, state TEXT, purpose TEXT, title TEXT, why TEXT, question TEXT, suggested_answer TEXT, agent_name TEXT, claim_id TEXT, claim_expires_at INTEGER, updated_at INTEGER, PRIMARY KEY (user_id, todo_id))');
$db->exec('CREATE TABLE todo_activity (id INTEGER PRIMARY KEY, user_id INTEGER, todo_id TEXT, author TEXT, agent_name TEXT, kind TEXT, content TEXT, created_at INTEGER)');
$db->exec('CREATE TABLE agent_tokens (id TEXT, user_id INTEGER, name TEXT, expires_at INTEGER, revoked_at INTEGER)');
$db->exec("INSERT INTO habits (id, user_id, name) VALUES (1, 1, 'Read'), (2, 2, 'Theirs')");
$GLOBALS['life_os_request_user_id'] = 1;
$store = new StateStore($db);
$seed = static fn (string $key, mixed $value, int $user = 1) => $db->prepare('REPLACE INTO app_state VALUES (?, ?, ?)')->execute([$user, $key, is_string($value) ? $value : json_encode($value)]);
$seed('edi_timezone_v1', 'UTC');
$seed(ASSISTANT_TODOS, ['tasks' => [['id' => 'tax', 'title' => 'File taxes', 'done' => false, 'subtasks' => [['id' => 's', 'title' => 'Old', 'done' => true]], 'extra' => 'kept'],
    ['id' => 'asked', 'title' => 'Book dentist', 'done' => false], ['id' => 'busy', 'title' => 'Busy one', 'done' => false], ['id' => 'past', 'title' => 'Past', 'done' => true]], 'lists' => []]);
$seed(ASSISTANT_TODOS, ['tasks' => [['id' => 'theirs', 'title' => 'Theirs', 'done' => false]]], 2);
$seed(NOTES_KEY, ['notes' => [['id' => 'h', 'title' => 'Hidden', 'body' => 'x', 'secret' => true]], 'connections' => []]);
$db->exec("INSERT INTO todo_handoffs (user_id, todo_id, state, purpose, question, updated_at) VALUES (1, 'asked', 'needs_input', 'work', 'Which day?', 5), (1, 'busy', 'working', 'work', NULL, 5)");

$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
$dated = static fn (callable $run) => life_os_with_workspace_dates($store, $run);
$prepare = static fn (array ...$intents) => $dated(static fn () => assistant_prepare($db, $store, $intents));
$apply = static fn (array $pending, ?array $seen = null) => $dated(static fn () => assistant_apply($db, $store, $pending, $seen ?? $pending['revisions']));
$all = static fn () => json_encode(array_map(static fn ($table) => $db->query("SELECT * FROM $table")->fetchAll(), ['app_state', 'habit_logs', 'todo_handoffs', 'todo_activity']));
$fails = static function (callable $run, string $code, string $label) use ($all): void {
    $before = $all();
    try { $run(); } catch (ApiException $error) { check($error->errorCode === $code && $all() === $before, "$label: $error->errorCode"); return; }
    throw new RuntimeException('FAIL: accepted ' . $label);
};
$tasks = static fn () => array_column($store->get(ASSISTANT_TODOS, [])['tasks'], null, 'id');

// Every kind of change in one proposal. The preview writes nothing.
$before = $all();
$pending = $prepare(['action' => 'add_task', 'title' => 'Call bank', 'due' => '2027-02-01', 'notes' => ''], ['action' => 'plan_todo', 'title' => 'call  BANK'],
    ['action' => 'add_subtasks', 'id' => 'tax', 'items' => ['Find slips', 'Send form']], ['action' => 'complete_habit', 'title' => 'read'], ['action' => 'create_goal', 'title' => 'Save money'],
    ['action' => 'answer_agent', 'id' => 'asked', 'body' => 'Friday'], ['action' => 'create_note', 'title' => 'Bank', 'body' => 'Ask about fees']);
check($all() === $before, 'The preview writes nothing');
$proposal = assistant_proposal($pending);
check($proposal['keys'] === [ASSISTANT_TODOS, GOALS_KEY, NOTES_KEY] && count($proposal['changes']) === 7, 'One line per change');
check(str_contains($proposal['changes'][1], 'No agent is connected yet'), 'The preview says when nobody can pick it up');
$db->exec("INSERT INTO agent_tokens VALUES ('x', 1, 'Revoked', 99999999999999, 1), ('y', 1, 'Old', 1, NULL), ('z', 2, 'Theirs', 99999999999999, NULL)");
check($dated(static fn () => assistant_agents_connected($db)) === 0, 'Only a working token of this account counts');
$db->exec("INSERT INTO agent_tokens VALUES ('w', 1, 'Mine', 99999999999999, NULL)");
check(!str_contains(assistant_proposal($prepare(['action' => 'plan_todo', 'id' => 'tax']))['changes'][0], 'No agent'), 'With an agent there is no warning');
check(str_contains($proposal['changes'][0], 'Due: 2027-02-01') && str_contains($proposal['changes'][2], "• Find slips\n• Send form") && str_contains($proposal['changes'][5], "Which day?\nAnswer: Friday"), 'The preview shows the details');
$result = $apply(json_decode(json_encode($pending), true));
check($result['reply'] === 'All 7 changes were saved.' && $result['habitsChanged'] && array_column($result['handoffs'], 'title') === ['Call bank', 'Book dentist'], 'Everything is reported');
$added = array_values(array_filter($tasks(), static fn ($task) => $task['title'] === 'Call bank'))[0];
$states = $db->query('SELECT todo_id, state, purpose FROM todo_handoffs WHERE user_id = 1')->fetchAll(PDO::FETCH_UNIQUE);
check($states[$added['id']] === ['state' => 'ready', 'purpose' => 'plan'] && $states['asked']['state'] === 'ready', 'A new to-do is queued, and the question is answered');
check(array_column($tasks()['tax']['subtasks'], 'title') === ['Old', 'Find slips', 'Send form'] && $tasks()['tax']['extra'] === 'kept', 'Subtasks are added to the others');
check((int) $db->query('SELECT COUNT(*) FROM habit_logs')->fetchColumn() === 1 && $store->get(GOALS_KEY, [])['goals'][0]['title'] === 'Save money', 'Habit and goal are saved');
check(count($store->get(NOTES_KEY, [])['notes']) === 2, 'The note is saved beside the secret one');
foreach ((array) $result['updates'] as $key => $update) check($update['revision'] === hash('sha256', $store->raw($key)), "$key has its new revision");

// All or nothing: whichever part is out of date, no part is saved.
$mixed = [['action' => 'add_task', 'title' => 'Never saved'], ['action' => 'create_goal', 'title' => 'Never saved'], ['action' => 'hand_off_todo', 'id' => 'tax'], ['action' => 'uncomplete_habit', 'title' => 'Read']];
$pending = $prepare(...$mixed);
$fails(static fn () => $apply($pending, [ASSISTANT_TODOS => $pending['revisions'][ASSISTANT_TODOS]]), 'proposal_stale', 'A missing revision');
$fails(static fn () => $apply($pending, [GOALS_KEY => null] + $pending['revisions']), 'proposal_stale', 'Another revision in the browser');
$seed(GOALS_KEY, ['goals' => []]);
$fails(static fn () => $apply($pending), 'state_conflict', 'The second document changed');
$pending = $prepare(...$mixed);
$db->exec("INSERT INTO todo_handoffs (user_id, todo_id, state, purpose, updated_at) VALUES (1, 'tax', 'working', 'work', 9)");
$fails(static fn () => $apply($pending), 'proposal_stale', 'An agent took the to-do');
$db->exec("UPDATE todo_handoffs SET state = 'done' WHERE todo_id = 'tax'");
$pending = $prepare(...$mixed);
$db->exec('UPDATE habits SET archived = 1 WHERE id = 1');
$fails(static fn () => $apply($pending), 'proposal_stale', 'The habit was archived');
$db->exec('UPDATE habits SET archived = 0 WHERE id = 1');
check(!$db->inTransaction(), 'No transaction is left open');
check($apply($pending)['reply'] === 'All 4 changes were saved.', 'The same proposal works once nothing is in the way');

// An answer belongs to the question that was shown.
$db->exec("UPDATE todo_handoffs SET state = 'needs_input', question = 'Morning?', updated_at = 20 WHERE todo_id = 'asked'");
$pending = $prepare(['action' => 'answer_agent', 'id' => 'asked', 'body' => 'Yes']);
$db->exec("UPDATE todo_handoffs SET question = 'Pay a deposit?', updated_at = 21 WHERE todo_id = 'asked'");
$fails(static fn () => $apply($pending), 'proposal_stale', 'The question changed');

// One bad change refuses the proposal, before the user sees it.
$good = ['action' => 'add_task', 'title' => 'Good'];
foreach ([['plan_todo', ['id' => 'busy'], 'no_match'], ['hand_off_todo', ['id' => 'asked'], 'no_match'], ['answer_agent', ['id' => 'tax', 'body' => 'x'], 'no_match'], ['complete_todo', ['id' => 'theirs'], 'no_match'],
    ['complete_todo', ['id' => 'past'], 'no_match'], ['update_note', ['title' => 'Hidden', 'body' => 'x'], 'no_match'], ['complete_habit', ['title' => 'Theirs'], 'no_match'], ['complete_habit', ['title' => 'Read', 'date' => '2999-01-01'], 'validation_error'],
    ['add_subtasks', ['id' => 'tax', 'items' => []], 'validation_error'], ['add_subtasks', ['id' => 'tax', 'items' => [['x']]], 'validation_error'], ['add_expense', ['title' => 'x', 'amount' => 1], 'no_match'], ['erase', [], 'validation_error']] as [$action, $fields, $code]) {
    $fails(static fn () => $prepare($good, ['action' => $action] + $fields), $code, $action . json_encode($fields));
}
$fails(static fn () => $prepare(['action' => 'complete_todo', 'id' => 'tax'], ['action' => 'complete_todo', 'id' => 'tax']), 'no_match', 'The same to-do completed twice');
$fails(static fn () => $prepare(...array_fill(0, ASSISTANT_MAX_CHANGES + 1, $good)), 'validation_error', 'Too many changes');
$fails(static fn () => $prepare(), 'validation_error', 'No changes');

echo "Passed $checks assistant change checks\n";
