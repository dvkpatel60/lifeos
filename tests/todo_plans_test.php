<?php

declare(strict_types=1);

// Plans, blockers and weekly minimums against in-memory SQLite; no config.php or real data is used.
require_once dirname(__DIR__) . '/lib/todo_plans.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE habits (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL, archived INTEGER NOT NULL)');
$db->exec('CREATE TABLE habit_logs (user_id INTEGER NOT NULL, habit_id INTEGER NOT NULL, log_date TEXT NOT NULL, done INTEGER NOT NULL)');
$db->exec("CREATE TABLE todo_plans (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'none', dimension_id TEXT, goal_id TEXT, consequence INTEGER, estimate_minutes INTEGER, lead_days INTEGER, weekly_pace_minutes INTEGER, opportunity_ends_on TEXT, route TEXT, brief TEXT, proposed_due TEXT, proposed_due_url TEXT, proposed_due_certainty TEXT, updated_at INTEGER NOT NULL, PRIMARY KEY (user_id, todo_id))");
$db->exec('CREATE TABLE todo_steps (user_id INTEGER NOT NULL, id TEXT NOT NULL, todo_id TEXT NOT NULL, position INTEGER NOT NULL, action TEXT NOT NULL, minutes INTEGER, payoff TEXT NOT NULL, watch_out TEXT NOT NULL, done_when TEXT NOT NULL, route TEXT, PRIMARY KEY (user_id, id))');
$db->exec('CREATE TABLE todo_sources (user_id INTEGER NOT NULL, id TEXT NOT NULL, todo_id TEXT NOT NULL, position INTEGER NOT NULL, url TEXT NOT NULL, title TEXT NOT NULL, claim TEXT NOT NULL, checked_at INTEGER NOT NULL, PRIMARY KEY (user_id, id))');
$db->exec('CREATE TABLE todo_dependencies (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, blocked_by TEXT NOT NULL, PRIMARY KEY (user_id, todo_id, blocked_by))');
$db->exec('CREATE TABLE dimension_floors (user_id INTEGER NOT NULL, dimension_id TEXT NOT NULL, weekly_minimum INTEGER NOT NULL, PRIMARY KEY (user_id, dimension_id))');
$store = new StateStore($db);

$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, int $status, string $label): void {
    try { $action(); } catch (ApiException $error) {
        check($error->status === $status, $label . ' (got ' . $error->status . ': ' . $error->getMessage() . ')');
        return;
    }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }
$seed = static function (string $key, array $document) use ($db): void {
    $db->prepare('REPLACE INTO app_state VALUES (?, ?, ?)')->execute([life_os_user_id(), $key, json_encode($document)]);
};
$count = static fn (string $table): int => (int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
$now = new DateTimeImmutable('2027-01-15T12:00:00Z');
$ranking = static fn () => array_column(todo_ranking($db, $store, $now)['tasks'], null, 'id');
$save = static fn (string $id, array $body) => todo_plan_save($db, $store, $id, $body);
$block = static fn (string $id, mixed $ids) => todo_blockers_save($db, $store, $id, $ids);

as_user(1);
$db->exec("INSERT INTO app_state VALUES (1, 'edi_timezone_v1', 'UTC'), (2, 'edi_timezone_v1', 'UTC')");
$tasks = [['id' => 'tax', 'title' => 'File taxes', 'due' => '2027-02-26'], ['id' => 'papers', 'title' => 'Collect papers'], ['id' => 'call', 'title' => 'Call']];
$seed('edi_todos_v1', ['tasks' => $tasks]);
$seed('edi_goals_v1', ['goals' => [['id' => 'goal-1', 'title' => 'Finances']]]);

// Plans.
$empty = todo_plan_read($db, $store, 'tax');
check($empty['state'] === 'none' && $empty['estimate_minutes'] === null && $empty['steps'] === [] && $count('todo_plans') === 0, 'Reading a todo without a plan stores nothing');
$plan = $save('tax', ['estimate_minutes' => 240, 'lead_days' => 21, 'weekly_pace_minutes' => 120, 'consequence' => 3, 'dimension_id' => 'finance', 'goal_id' => 'goal-1', 'brief' => ['goal' => 'File on time']]);
check($plan['estimate_minutes'] === 240 && $plan['brief'] === ['goal' => 'File on time'] && $plan['state'] === 'none', 'Inputs are saved without a proposal');
check($ranking()['tax']['needDays'] === 42 && $ranking()['tax']['band'] === 'start_now', 'The plan feeds the ranking');
check($ranking()['tax']['estimateMinutes'] === 240 && $ranking()['call']['estimateMinutes'] === null && $ranking()['call']['route'] === null, 'Only saved estimates and routes are shown, never assumed ones');
$plan = $save('tax', ['state' => 'proposed', 'consequence' => null, 'steps' => [['action' => 'Find slips', 'minutes' => 20], ['action' => 'File', 'route' => 'app', 'done_when' => 'Confirmed']],
    'sources' => [['url' => 'https://example.org/dates', 'title' => 'Dates', 'claim' => 'Due in spring', 'checked_at' => 1_700_000_000_000]]]);
check($plan['estimate_minutes'] === 240 && $plan['consequence'] === null && $plan['goal_id'] === 'goal-1', 'Only the fields that were sent change, and null clears');
check(array_column($plan['steps'], 'action') === ['Find slips', 'File'] && $plan['steps'][0]['minutes'] === 20 && $plan['sources'][0]['checked_at'] === 1_700_000_000_000, 'Steps and sources keep their order and types');
[$first, $second] = array_column($plan['steps'], 'id');
$plan = $save('tax', ['steps' => [['id' => $second, 'action' => 'File online'], ['action' => 'Archive']]]);
check($plan['steps'][0]['id'] === $second && !in_array($first, array_column($plan['steps'], 'id'), true) && count($plan['sources']) === 1, 'Steps that are sent back keep their ID');
fails(fn () => $save('tax', ['steps' => [['id' => $first, 'action' => 'Old']]]), 422, 'A removed step ID cannot return');
fails(fn () => $save('tax', ['steps' => [['id' => $second, 'action' => 'One'], ['id' => $second, 'action' => 'Two']]]), 422, 'Repeated step ID');
check(count(todo_plan_read($db, $store, 'tax')['steps']) === 2, 'A rejected change leaves the steps alone');
$save('tax', ['state' => 'accepted']);
fails(fn () => $save('tax', ['steps' => []]), 409, 'Accepted steps cannot be replaced');
check($save('tax', ['estimate_minutes' => 300])['state'] === 'accepted', 'Estimates can still change after accepting');

// Validation.
fails(fn () => $save('missing', ['estimate_minutes' => 1]), 404, 'Unknown todo');
foreach ([['estimate_minutes' => -1], ['estimate_minutes' => 1.5], ['estimate_minutes' => '30'], ['weekly_pace_minutes' => 0], ['consequence' => 4], ['dimension_id' => 'wealth'],
    ['goal_id' => 'nope'], ['state' => null], ['route' => 'agent'], ['opportunity_ends_on' => '2027-02-30'], ['proposed_due_url' => 'javascript:alert(1)'], ['brief' => ['a', 'b']],
    ['user_id' => 2], ['steps' => [['action' => '']]], ['steps' => array_fill(0, 21, ['action' => 'x'])], ['steps' => [['id' => ['x'], 'action' => 'x']]], ['sources' => [['url' => 'file:///etc/passwd', 'title' => 'x']]]] as $invalid) {
    fails(fn () => $save('call', $invalid), 422, 'Rejected: ' . json_encode($invalid));
}
check($count('todo_plans') === 1, 'Rejected plans store nothing');

// Blockers, loops and deleted todos.
check($block('tax', ['papers']) === ['papers'] && $ranking()['papers']['band'] === 'start_now', 'A blocker inherits urgency');
check($block('papers', ['call']) === ['call'] && $ranking()['call']['band'] === 'start_now', 'Urgency passes along a chain');
fails(fn () => $block('call', ['tax']), 422, 'A loop through other todos');
fails(fn () => $block('call', ['call']), 422, 'A todo that waits for itself');
fails(fn () => $block('call', ['missing']), 422, 'An unknown blocker');
check($count('todo_dependencies') === 2, 'Rejected links store nothing');
$seed('edi_todos_v1', ['tasks' => [$tasks[0], $tasks[2]]]);
check($ranking()['tax']['blockedBy'] === [] && !isset($ranking()['papers']), 'Links of a deleted todo are ignored');
check(todo_plan_read($db, $store, 'tax')['blocked_by'] === [], 'A plan does not list deleted blockers');
fails(fn () => $block('call', ['tax']), 422, 'A loop through a deleted todo is refused, because deleting can be undone');
$seed('edi_todos_v1', ['tasks' => $tasks]);
check($ranking()['tax']['blockedBy'] === ['papers'], 'Undoing the deletion restores the link');
$seed('edi_todos_v1', ['tasks' => [$tasks[0], ['done' => true] + $tasks[1], $tasks[2]]]);
check($ranking()['tax']['blockedBy'] === [] && !isset($ranking()['papers']), 'A finished todo no longer blocks or ranks');
check($block('tax', []) === [] && $block('papers', []) === [] && $count('todo_dependencies') === 0, 'An empty list removes the links');

// Weekly minimums: finished todos plus habits linked in Growth, over the last seven days.
$done = static fn (string $id, string $time): array => ['id' => $id, 'done' => true, 'completedAt' => strtotime($time) * 1000];
$seed('edi_todos_v1', ['tasks' => [['id' => 'run', 'title' => 'Plan a run'], ['id' => 'read', 'title' => 'Read'], $done('in', '2027-01-09T00:00:00Z'), $done('out', '2027-01-08T23:59:59Z'), $done('none', '2027-01-15T01:00:00Z')]]);
foreach (['run', 'in', 'out'] as $id) $save($id, ['dimension_id' => 'health']);
$growth = ['version' => 1, 'plans' => [['id' => 'p1', 'dimensionId' => 'health', 'habitIds' => ['5', '6']], ['id' => 'p2', 'dimensionId' => 'health', 'habitIds' => ['5']],
    ['id' => 'p3', 'dimensionId' => 'health', 'status' => 'archived', 'habitIds' => ['7']], new stdClass()], 'reviews' => []];
$seed('edi_growth_v1', $growth);
$db->exec("INSERT INTO habit_logs VALUES (1, 5, '2027-01-15', 1), (1, 5, '2027-01-09', 1), (1, 5, '2027-01-08', 1), (1, 6, '2027-01-14', 0), (1, 7, '2027-01-14', 1), (1, 8, '2027-01-14', 1), (2, 5, '2027-01-14', 1)");
todo_floor_save($db, 'health', 4);
check(todo_ranking($db, $store, $now)['minimums'] === ['health' => ['minimum' => 4, 'done' => 3]], 'Counts one todo and two check-ins inside the seven days');
check(array_key_first($ranking()) === 'run' && $ranking()['run']['reason']['code'] === 'below_minimum', 'A part of life below its minimum wins a tie');
$suggest = static fn (): ?array => todo_ranking($db, $store, $now)['suggestion'];
check($suggest() === ['dimensionId' => 'health', 'kind' => 'todo', 'id' => 'run', 'title' => 'Plan a run'], 'Freed time goes to the part of life below its minimum');
todo_floor_save($db, 'rest', 2);
check($suggest()['dimensionId'] === 'health', 'Furthest below, but nothing to suggest: the next one');
$db->exec("INSERT INTO habits VALUES (9, 1, 'Nap', 0), (10, 1, 'Old', 1), (11, 2, 'Other account', 0)");
$seed('edi_growth_v1', ['version' => 1, 'plans' => [['id' => 'r', 'dimensionId' => 'rest', 'habitIds' => [10, 11, 9]]], 'reviews' => []]);
check($suggest() === ['dimensionId' => 'rest', 'kind' => 'habit', 'id' => '9', 'title' => 'Nap'], 'A linked habit when there is no todo');
$db->exec("INSERT INTO habit_logs VALUES (1, 9, '2027-01-15', 1)");
check(($suggest()['kind'] ?? '') === 'todo', 'Not a habit that is already done today');
$db->exec("DELETE FROM habit_logs WHERE habit_id = 9");
$seed('edi_growth_v1', $growth);
todo_floor_save($db, 'rest', 0);
todo_floor_save($db, 'health', 3);
check($suggest() === null, 'Nothing to suggest when every minimum is reached');
check($ranking()['run']['reason']['code'] === 'open', 'A reached minimum no longer raises todos');
todo_floor_save($db, 'health', 0);
check($count('dimension_floors') === 0 && todo_ranking($db, $store, $now)['minimums'] === [], 'Zero removes a minimum');
fails(fn () => todo_floor_save($db, 'wealth', 1), 422, 'Unknown dimension');
fails(fn () => todo_floor_save($db, 'health', -1), 422, 'Negative minimum');

// "Today" is the account's day.
$seed('edi_todos_v1', ['tasks' => [['id' => 'bill', 'title' => 'Bill', 'due' => '2027-01-15']]]);
$midnight = new DateTimeImmutable('2027-01-16T03:00:00Z');
check(todo_ranking($db, $store, $midnight)['tasks'][0]['band'] === 'overdue', 'In UTC the bill is overdue');
$db->exec("UPDATE app_state SET state_value = 'America/Toronto' WHERE user_id = 1 AND state_key = 'edi_timezone_v1'");
$local = todo_ranking($db, $store, $midnight);
check($local['today'] === '2027-01-15' && $local['tasks'][0]['reason']['text'] === 'Due today', 'In Toronto it is still due today');

// Accounts never see or change each other's rows, even with the same todo IDs.
$seed('edi_todos_v1', ['tasks' => $tasks]);
$block('tax', ['papers']);
todo_floor_save($db, 'rest', 2);
$mine = todo_plan_read($db, $store, 'tax');
as_user(2);
fails(fn () => todo_plan_read($db, $store, 'tax'), 404, 'Another account has no such todo');
$seed('edi_todos_v1', ['tasks' => $tasks]);
$other = todo_plan_read($db, $store, 'tax');
check($other['state'] === 'none' && $other['steps'] === [] && $other['sources'] === [] && $other['blocked_by'] === [], 'The same ID in another account starts empty');
fails(fn () => $save('tax', ['goal_id' => 'goal-1']), 422, "Another account's goal");
fails(fn () => $save('tax', ['steps' => [['id' => $mine['steps'][0]['id'], 'action' => 'Take over']]]), 422, "Another account's step");
$save('tax', ['estimate_minutes' => 5, 'steps' => [['action' => 'Mine']], 'sources' => []]);
$block('papers', ['tax']);
check(todo_ranking($db, $store, $now)['minimums'] === [], 'Minimums are separate');
todo_floor_save($db, 'rest', 0);
as_user(1);
check(todo_plan_read($db, $store, 'tax') === $mine && $count('dimension_floors') === 1, 'The first account is unchanged');

// Damaged entries never break the list.
$seed('edi_todos_v1', ['tasks' => [new stdClass(), ['title' => 'No ID'], ['id' => 'ok', 'title' => ['x'], 'due' => 5, 'priority' => 'urgent']]]);
check(array_keys($ranking()) === ['ok'] && $ranking()['ok']['band'] === 'open', 'Damaged records are skipped or ranked without the bad value');

echo "todo plan checks passed: $checks\n";
