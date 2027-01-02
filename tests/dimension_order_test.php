<?php

declare(strict_types=1);

// The user's order of the parts of life, its preview and the "which first?" check, against in-memory SQLite.
require_once dirname(__DIR__) . '/lib/dimension_order.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE todo_plans (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, ' . implode(', ', array_map(static fn ($column) => "$column TEXT", [...TODO_PLAN_COLUMNS, 'updated_at'])) . ', PRIMARY KEY (user_id, todo_id))');
$db->exec('CREATE TABLE todo_dependencies (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, blocked_by TEXT NOT NULL)');
$db->exec('CREATE TABLE dimension_floors (user_id INTEGER NOT NULL, dimension_id TEXT NOT NULL, weekly_minimum INTEGER NOT NULL)');
$store = new StateStore($db);
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, string $label): void {
    try { $action(); } catch (ApiException $error) { check($error->status === 422, $label); return; }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }
$now = new DateTimeImmutable('2027-01-15T12:00:00Z');
$seed = static function (array $todos) use ($db): void {
    $tasks = [];
    foreach ($todos as $id => $dimension) {
        $tasks[] = ['id' => $id, 'title' => "Title $id", 'due' => $id === 'bill' ? '2027-01-16' : '', 'priority' => 'none', 'done' => false, 'createdAt' => count($tasks)];
        $db->prepare('REPLACE INTO todo_plans (user_id, todo_id, state, dimension_id) VALUES (?, ?, ?, ?)')->execute([life_os_user_id(), $id, 'none', $dimension]);
    }
    $db->prepare('REPLACE INTO app_state VALUES (?, ?, ?)')->execute([life_os_user_id(), 'edi_todos_v1', json_encode(['tasks' => $tasks])]);
};
$ids = static fn (array $rows): string => implode(' ', array_column($rows, 'id'));
$healthFirst = ['health', 'relationships', 'finance', 'self-growth', 'rest', 'spirituality'];
$financeFirst = ['finance', 'relationships', 'health', 'self-growth', 'rest', 'spirituality'];

as_user(1);
check(dimension_order_view($db, $store, $now) === ['order' => [], 'pairs' => []], 'Nothing is asked without todos');
$seed(['bill' => 'finance', 'save' => 'finance', 'run' => 'health', 'mum' => 'relationships', 'nap' => 'rest', 'swim' => 'health', 'fund' => 'finance']);
foreach (['health', ['health'], [...$healthFirst, 'health'], ['health', 'health', 'finance', 'self-growth', 'rest', 'spirituality'], ['a', 'b', 'c', 'd', 'e', 'f']] as $bad) fails(fn () => dimension_order_save($db, $store, $bad), 'Refuses ' . json_encode($bad));

$preview = dimension_order_preview($db, $store, $healthFirst, $now);
check($ids($preview['before']) === 'bill save run' && $ids($preview['after']) === 'bill run swim', 'The preview shows the change, and the bill stays first');
check($preview['after'][1]['title'] === 'Title run' && todo_dimension_order($store) === [], 'A preview saves nothing');
check(dimension_order_save($db, $store, $healthFirst)['order'] === $healthFirst, 'Saved');
check(array_slice(array_column(todo_ranking($db, $store, $now)['tasks'], 'id'), 0, 4) === ['bill', 'run', 'swim', 'mum'], 'Do next and agents follow the order');

$pairs = dimension_order_view($db, $store, $now)['pairs'];
check(count($pairs) >= DIMENSION_MIN_PAIRS && count($pairs) <= DIMENSION_PAIRS, 'Enough pairs to learn something');
check(max(array_count_values(array_column(array_merge(...$pairs), 'id'))) <= DIMENSION_TODO_REPEATS, 'No todo is in every question');
check(array_filter($pairs, static fn ($pair) => strcmp($pair[0]['id'], $pair[1]['id']) >= 0) === [], 'The answer does not show');

$choose = static fn (string ...$pairs): array => array_map(static fn ($pair) => array_combine(['first', 'second'], explode('>', $pair)), $pairs);
$agree = dimension_check($db, $store, $choose('run>save', 'swim>mum', 'mum>fund', 'bill>nap'), $now);
check($agree === ['agreed' => 4, 'total' => 4, 'order' => null, 'better' => null], 'No change is suggested while it agrees');
$once = dimension_check($db, $store, $choose('save>run', 'swim>mum', 'mum>nap', 'bill>nap'), $now);
check($once['agreed'] === 3 && $once['order'] === null, 'One different choice is not enough');
$differ = dimension_check($db, $store, $choose('save>run', 'fund>swim', 'save>mum', 'mum>run', 'bill>swim'), $now);
check($differ['agreed'] === 1 && $differ['better'] === 5 && $differ['order'] === $financeFirst, 'Suggests the order that fits the choices, and keeps the rest');
check(todo_dimension_order($store) === $healthFirst, 'A suggestion is never saved by itself');
check(dimension_check($db, $store, $choose('gone>run', 'run>save'), $now)['total'] === 1, 'Finished todos are left out');
foreach ([[['first' => 'run']], [['first' => 'run', 'second' => 'run']], 'run', ['run']] as $bad) fails(fn () => dimension_check($db, $store, $bad, $now), 'Refuses ' . json_encode($bad));

as_user(2);
check(dimension_order_view($db, $store, $now) === ['order' => [], 'pairs' => []], 'Another account has its own order');
as_user(1);
check(dimension_order_save($db, $store, null)['order'] === [], 'The order can be removed');
echo "$checks dimension order checks passed.\n";
