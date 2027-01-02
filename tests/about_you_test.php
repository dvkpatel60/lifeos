<?php

declare(strict_types=1);

// What the user wrote about themselves, and how little of it the planner gets, against in-memory SQLite.
require_once dirname(__DIR__) . '/lib/about_you.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE todo_plans (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, ' . implode(', ', array_map(static fn ($column) => "$column TEXT", [...TODO_PLAN_COLUMNS, 'updated_at'])) . ', PRIMARY KEY (user_id, todo_id))');
$db->exec('CREATE TABLE todo_dependencies (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, blocked_by TEXT NOT NULL)');
$db->exec('CREATE TABLE dimension_floors (user_id INTEGER NOT NULL, dimension_id TEXT NOT NULL, weekly_minimum INTEGER NOT NULL)');
$db->exec('CREATE TABLE habit_logs (user_id INTEGER NOT NULL, habit_id INTEGER NOT NULL, log_date TEXT NOT NULL, done INTEGER NOT NULL)');
foreach (['todo_steps (user_id, todo_id, id, action, minutes, payoff, watch_out, done_when, route, position)', 'todo_sources (user_id, todo_id, id, url, title, claim, checked_at, position)'] as $table) $db->exec("CREATE TABLE $table");
$store = new StateStore($db);
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, int $status, string $label): void {
    try { $action(); } catch (ApiException $error) { check($error->status === $status, "$label (got $error->status)"); return; }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }
$now = new DateTimeImmutable('2027-01-15T12:00:00Z');
$document = static fn (string $key, array $value) => $db->prepare('REPLACE INTO app_state VALUES (?, ?, ?)')->execute([life_os_user_id(), $key, json_encode($value)]);
$line = static fn (string $text, bool $private = false): array => ['text' => $text, 'private' => $private];
$save = static fn (string $dimension, string $better, array $lines) => about_save($db, $store, ['dimension_id' => $dimension, 'better' => $better, 'lines' => $lines]);

as_user(1);
$document('edi_todos_v1', ['tasks' => [['id' => 'baby', 'title' => 'Start family planning', 'done' => false], ['id' => 'bill', 'title' => 'Pay', 'due' => '2027-01-16', 'done' => false], ['id' => 'later', 'title' => 'Later', 'due' => '2027-03-01', 'done' => false], ['id' => 'plain', 'title' => 'Plain', 'done' => false]]]);
$document('edi_goals_v1', ['goals' => [['id' => 'g1', 'title' => 'Grow our family']]]);
$db->exec("INSERT INTO todo_plans (user_id, todo_id, state, dimension_id, goal_id) VALUES (1, 'baby', 'none', 'relationships', 'g1')");
check(array_keys(about_read($store)) === TODO_DIMENSIONS && about_read($store)['rest'] === ABOUT_EMPTY, 'Starts empty');
$save('relationships', 'Time together', [$line('Both working full time'), $line('A secret', true)]);
$save('health', '', [$line('No family doctor yet')]);
check(about_read($store)['relationships']['lines'][1] === $line('A secret', true) && about_read($store)['health']['lines'] !== [], 'Saving one part keeps the others');
foreach ([['wealth', '', []], ['health', str_repeat('x', 201), []], ['health', '', [$line('')]], ['health', '', [['text' => 'x']]], ['health', '', array_fill(0, 13, $line('x'))]] as $bad) fails(fn () => $save(...$bad), 422, 'Refuses ' . substr(json_encode($bad), 0, 60));

$context = about_context($db, $store, 'baby', 'relationships', $now);
check($context === ['situation' => ['Both working full time'], 'better_means' => 'Time together', 'goal' => 'Grow our family', 'importance' => null, 'neglected' => false, 'other_todos_due_this_week' => 1, 'minutes_they_need' => 30], 'Only the open lines of this part of life, its goal and the week');
check(!str_contains(json_encode([$context, about_context($db, $store, 'baby', 'health', $now)]), 'secret'), 'A private line never leaves');
$document(TODO_ORDER_KEY, ['health', 'relationships', 'finance', 'self-growth', 'rest', 'spirituality']);
$db->exec("INSERT INTO dimension_floors VALUES (1, 'health', 3)");
check(array_intersect_key(about_context($db, $store, 'bill', 'health', $now), ['importance' => 1, 'neglected' => 1, 'goal' => 1]) === ['goal' => null, 'importance' => 1, 'neglected' => true], 'Importance and neglect');
fails(fn () => about_context($db, $store, 'missing', 'health', $now), 404, 'An unknown to-do');
fails(fn () => about_context($db, $store, 'baby', 'wealth', $now), 422, 'An unknown part of life');

about_remember($db, $store, 'baby', "When would you like\nto start?  This summer");
about_remember($db, $store, 'baby', 'When would you like to start? This summer');
check(array_column(about_read($store)['relationships']['lines'], 'text') === ['Both working full time', 'A secret', 'When would you like to start? This summer'], 'An answer is kept once, in the right part of life');
fails(fn () => about_remember($db, $store, 'plain', 'x'), 409, 'A to-do without a part of life');
$save('relationships', '', array_map(static fn ($index) => $line("Line $index"), range(1, 12)));
fails(fn () => about_remember($db, $store, 'baby', 'One more'), 409, 'A full part of life');

as_user(2);
check(about_read($store)['health'] === ABOUT_EMPTY, 'Accounts are separate');
fails(fn () => about_context($db, $store, 'baby', 'health', $now), 404, 'Nobody reads the to-dos of another account');
echo "$checks about you checks passed.\n";
