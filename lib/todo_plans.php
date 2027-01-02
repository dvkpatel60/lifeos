<?php

declare(strict_types=1);

require_once __DIR__ . '/api_response.php';
require_once __DIR__ . '/user_context.php';
require_once __DIR__ . '/state_store.php';
require_once __DIR__ . '/todo_priority.php';

/** The same IDs as public_html/assets/growth-model.js. */
const TODO_DIMENSIONS = ['spirituality', 'health', 'relationships', 'finance', 'self-growth', 'rest'];
/** Where the user's order of these is saved; see dimension_order.php. */
const TODO_ORDER_KEY = 'dimension_order';
const TODO_ROUTES = ['drop', 'app', 'handoff', 'you'];
const TODO_PLAN_STATES = ['none', 'proposed', 'accepted', 'dismissed'];
const TODO_DATE_CERTAINTY = ['official', 'inferred', 'user'];
const TODO_PLAN_COLUMNS = ['state', 'dimension_id', 'goal_id', 'consequence', 'estimate_minutes', 'lead_days', 'weekly_pace_minutes',
    'opportunity_ends_on', 'route', 'brief', 'proposed_due', 'proposed_due_url', 'proposed_due_certainty'];
const TODO_PLAN_MAX_ITEMS = 20;

/** @return list<array> the records of a saved document, without damaged entries */
function todo_records(StateStore $store, string $key, string $list): array
{
    return array_values(array_filter($store->get($key, [])[$list] ?? [], is_array(...)));
}

/** @return array<string,array> todos by ID. Everything here starts from this list, so rows of deleted todos are never used. */
function todo_documents(StateStore $store): array
{
    $tasks = [];
    foreach (todo_records($store, 'edi_todos_v1', 'tasks') as $task) {
        if (is_string($task['id'] ?? null) && $task['id'] !== '') $tasks[$task['id']] = $task;
    }
    return $tasks;
}

function todo_require(StateStore $store, string $id): void
{
    if (!isset(todo_documents($store)[$id])) throw new ApiException(404, 'not_found', 'To-do not found.');
}

/** Every query here is limited to the signed-in account: its ID is always the first value. */
function todo_select(PDO $db, string $sql, array $values = []): array
{
    $query = $db->prepare($sql);
    $query->execute([life_os_user_id(), ...$values]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** One writer per account at a time, so two requests cannot each add half of a loop. Joins a transaction that is already open. */
function todo_transaction(PDO $db, callable $action): void
{
    if ($db->inTransaction()) {
        $action();
        return;
    }
    $db->beginTransaction();
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') todo_select($db, 'SELECT id FROM app_users WHERE id = ? FOR UPDATE');
        $action();
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** Database drivers may return numbers as text. */
function todo_integers(array $row, array $fields): array
{
    foreach ($fields as $field) if ($row[$field] !== null) $row[$field] = (int) $row[$field];
    return $row;
}

function todo_plan_row(array $row): array
{
    unset($row['user_id']);
    $row = todo_integers($row, ['consequence', 'estimate_minutes', 'lead_days', 'weekly_pace_minutes', 'updated_at']);
    $row['brief'] = $row['brief'] === null ? null : json_decode($row['brief'], true, 64, JSON_THROW_ON_ERROR);
    return $row;
}

/** A todo without a saved plan has an empty one. */
function todo_plan_read(PDO $db, StateStore $store, string $id): array
{
    todo_require($store, $id);
    $row = todo_select($db, 'SELECT * FROM todo_plans WHERE user_id = ? AND todo_id = ?', [$id])[0] ?? null;
    $plan = $row ? todo_plan_row($row) : ['todo_id' => $id, 'state' => 'none'] + array_fill_keys(TODO_PLAN_COLUMNS, null) + ['updated_at' => null];
    $plan['steps'] = array_map(static fn ($step) => todo_integers($step, ['minutes']),
        todo_select($db, 'SELECT id, action, minutes, payoff, watch_out, done_when, route FROM todo_steps WHERE user_id = ? AND todo_id = ? ORDER BY position', [$id]));
    $plan['sources'] = array_map(static fn ($source) => todo_integers($source, ['checked_at']),
        todo_select($db, 'SELECT id, url, title, claim, checked_at FROM todo_sources WHERE user_id = ? AND todo_id = ? ORDER BY position', [$id]));
    $plan['blocked_by'] = todo_blockers($db, todo_documents($store))[$id] ?? [];
    return $plan;
}

function todo_integer(mixed $value, string $field, int $minimum, int $maximum): ?int
{
    if ($value === null) return null;
    if (!is_int($value) || $value < $minimum || $value > $maximum) throw new ApiException(422, 'validation_error', "$field must be a whole number between $minimum and $maximum.");
    return $value;
}

function todo_url(mixed $value, string $field): string
{
    $url = api_text($value, $field, 2000, true);
    if (!preg_match('~^https?://~i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) throw new ApiException(422, 'validation_error', "$field must be a web address.");
    return $url;
}

/** Only the fields present in the request are returned; null clears a field. */
function todo_plan_validate(StateStore $store, array $body): array
{
    api_fields($body, [...TODO_PLAN_COLUMNS, 'steps', 'sources']);
    $plan = [];
    foreach (array_intersect_key($body, array_flip(TODO_PLAN_COLUMNS)) as $field => $value) {
        $plan[$field] = $value === null && $field !== 'state' ? null : match ($field) {
            'state' => api_enum($value, $field, TODO_PLAN_STATES),
            'dimension_id' => api_enum($value, $field, TODO_DIMENSIONS),
            'goal_id' => todo_goal_id($store, $value),
            'consequence' => todo_integer($value, $field, 0, 3),
            'estimate_minutes' => todo_integer($value, $field, 0, 100000),
            'lead_days' => todo_integer($value, $field, 0, 3650),
            'weekly_pace_minutes' => todo_integer($value, $field, 1, 10080),
            'route' => api_enum($value, $field, TODO_ROUTES),
            'brief' => todo_brief($value),
            'opportunity_ends_on', 'proposed_due' => api_date($value, $field),
            'proposed_due_url' => todo_url($value, $field),
            'proposed_due_certainty' => api_enum($value, $field, TODO_DATE_CERTAINTY),
        };
    }
    return $plan;
}

function todo_goal_id(StateStore $store, mixed $value): string
{
    $id = api_text($value, 'goal_id', 100, true);
    foreach (todo_records($store, 'edi_goals_v1', 'goals') as $goal) if ((string) ($goal['id'] ?? '') === $id) return $id;
    throw new ApiException(422, 'validation_error', 'goal_id must be one of your goals.');
}

function todo_brief(mixed $value): string
{
    if (!is_array($value) || ($value && array_is_list($value))) throw new ApiException(422, 'validation_error', 'brief must be an object.');
    $json = json_encode((object) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 20000) throw new ApiException(422, 'validation_error', 'brief is too long.');
    return $json;
}

/** Steps keep their ID when it is sent back, because an accepted step becomes the subtask with the same ID. */
function todo_steps_validate(mixed $value, array $existing): array
{
    $steps = [];
    foreach (api_list($value, 'steps', TODO_PLAN_MAX_ITEMS) as $step) {
        if (!is_array($step)) throw new ApiException(422, 'validation_error', 'Each step must be an object.');
        api_fields($step, ['id', 'action', 'minutes', 'payoff', 'watch_out', 'done_when', 'route']);
        $id = $step['id'] ?? api_uuid();
        $unknown = isset($step['id']) && !in_array($id, $existing, true);
        if ($unknown || isset($steps[$id])) throw new ApiException(422, 'validation_error', 'Unknown or repeated step ID.');
        $steps[$id] = [
            'id' => $id,
            'action' => api_text($step['action'] ?? null, 'action', 300, true),
            'minutes' => todo_integer($step['minutes'] ?? null, 'minutes', 0, 100000),
            'payoff' => api_text($step['payoff'] ?? '', 'payoff', 500),
            'watch_out' => api_text($step['watch_out'] ?? '', 'watch_out', 500),
            'done_when' => api_text($step['done_when'] ?? '', 'done_when', 500),
            'route' => isset($step['route']) ? api_enum($step['route'], 'route', TODO_ROUTES) : null,
        ];
    }
    return array_values($steps);
}

function todo_sources_validate(mixed $value): array
{
    $sources = [];
    foreach (api_list($value, 'sources', TODO_PLAN_MAX_ITEMS) as $source) {
        if (!is_array($source)) throw new ApiException(422, 'validation_error', 'Each source must be an object.');
        api_fields($source, ['url', 'title', 'claim', 'checked_at']);
        $sources[] = [
            'id' => api_uuid(),
            'url' => todo_url($source['url'] ?? null, 'url'),
            'title' => api_text($source['title'] ?? null, 'title', 300, true),
            'claim' => api_text($source['claim'] ?? '', 'claim', 1000),
            'checked_at' => todo_integer($source['checked_at'] ?? api_now(), 'checked_at', 0, api_now() + 60000),
        ];
    }
    return $sources;
}

/** Table and column names come from this file only, never from a request. */
function todo_write_row(PDO $db, string $table, array $row): void
{
    $row = ['user_id' => life_os_user_id()] + $row;
    $columns = implode(', ', array_keys($row));
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $db->prepare("REPLACE INTO $table ($columns) VALUES ($marks)")->execute(array_values($row));
}

function todo_replace_rows(PDO $db, string $table, string $todoId, array $rows): void
{
    $db->prepare("DELETE FROM $table WHERE user_id = ? AND todo_id = ?")->execute([life_os_user_id(), $todoId]);
    foreach ($rows as $position => $row) todo_write_row($db, $table, ['todo_id' => $todoId, 'position' => $position] + $row);
}

/** Changes only the fields that were sent. Steps and sources are replaced as complete lists. */
function todo_plan_save(PDO $db, StateStore $store, string $id, array $body): array
{
    todo_require($store, $id);
    $changes = todo_plan_validate($store, $body);
    $sources = array_key_exists('sources', $body) ? todo_sources_validate($body['sources']) : null;
    todo_transaction($db, function () use ($db, $id, $body, $changes, $sources): void {
        $current = todo_select($db, 'SELECT * FROM todo_plans WHERE user_id = ? AND todo_id = ?', [$id])[0] ?? [];
        if (array_key_exists('steps', $body)) {
            // Accepted steps are already subtasks; replacing them here would leave those without a plan.
            if (($current['state'] ?? 'none') === 'accepted') throw new ApiException(409, 'plan_accepted', 'This plan was already accepted. Edit its subtasks instead.');
            $existing = array_column(todo_select($db, 'SELECT id FROM todo_steps WHERE user_id = ? AND todo_id = ?', [$id]), 'id');
            todo_replace_rows($db, 'todo_steps', $id, todo_steps_validate($body['steps'], $existing));
        }
        if ($sources !== null) todo_replace_rows($db, 'todo_sources', $id, $sources);
        $kept = array_intersect_key($current, array_flip(TODO_PLAN_COLUMNS));
        todo_write_row($db, 'todo_plans', ['todo_id' => $id, 'updated_at' => api_now()] + $changes + $kept + ['state' => 'none']);
    });
    return todo_plan_read($db, $store, $id);
}

/** @return array<string,list<string>> open blockers by todo ID. Links to finished or deleted todos no longer block. */
function todo_blockers(PDO $db, array $tasks): array
{
    $blockers = [];
    foreach (todo_select($db, 'SELECT todo_id, blocked_by FROM todo_dependencies WHERE user_id = ? ORDER BY todo_id, blocked_by') as $link) {
        $blocker = $tasks[$link['blocked_by']] ?? null;
        if (isset($tasks[$link['todo_id']]) && $blocker && ($blocker['done'] ?? false) !== true) $blockers[$link['todo_id']][] = $link['blocked_by'];
    }
    return $blockers;
}

/** True when $from already waits for $target, directly or through other todos. */
function todo_waits_for(array $links, string $from, string $target): bool
{
    $queue = [$from];
    $seen = [];
    while ($queue) {
        $id = array_pop($queue);
        if ($id === $target) return true;
        if (isset($seen[$id])) continue;
        $seen[$id] = true;
        array_push($queue, ...($links[$id] ?? []));
    }
    return false;
}

/** Replaces what a todo waits for. Every stored link counts here, so undoing a deletion cannot bring back a loop. */
function todo_blockers_save(PDO $db, StateStore $store, string $id, mixed $value): array
{
    $tasks = todo_documents($store);
    todo_require($store, $id);
    $blockers = api_list($value, 'blocked_by', TODO_PLAN_MAX_ITEMS);
    foreach ($blockers as $blocker) {
        if (!is_string($blocker) || !isset($tasks[$blocker])) throw new ApiException(422, 'validation_error', 'blocked_by must list your own to-dos.');
    }
    todo_transaction($db, function () use ($db, $id, $blockers): void {
        $links = [];
        foreach (todo_select($db, 'SELECT todo_id, blocked_by FROM todo_dependencies WHERE user_id = ?') as $link) $links[$link['todo_id']][] = $link['blocked_by'];
        unset($links[$id]);
        foreach ($blockers as $blocker) {
            if (todo_waits_for($links, $blocker, $id)) throw new ApiException(422, 'dependency_cycle', 'These to-dos would wait for each other.');
        }
        $db->prepare('DELETE FROM todo_dependencies WHERE user_id = ? AND todo_id = ?')->execute([life_os_user_id(), $id]);
        foreach ($blockers as $blocker) todo_write_row($db, 'todo_dependencies', ['todo_id' => $id, 'blocked_by' => $blocker]);
    });
    return todo_blockers($db, $tasks)[$id] ?? [];
}

/** A minimum counts finished todos plus habit check-ins; zero or null removes it. */
function todo_floor_save(PDO $db, string $dimension, mixed $minimum): void
{
    api_enum($dimension, 'dimension_id', TODO_DIMENSIONS);
    $minimum = todo_integer($minimum, 'weekly_minimum', 0, 200);
    if ($minimum) todo_write_row($db, 'dimension_floors', ['dimension_id' => $dimension, 'weekly_minimum' => $minimum]);
    else $db->prepare('DELETE FROM dimension_floors WHERE user_id = ? AND dimension_id = ?')->execute([life_os_user_id(), $dimension]);
}

/** Todos finished from $start to $today, by the dimension in their plan. */
function todo_finished_counts(array $tasks, array $plans, string $start, string $today): array
{
    $zone = new DateTimeZone(life_os_effective_dates()['timezone']);
    $counts = array_fill_keys(TODO_DIMENSIONS, 0);
    foreach ($tasks as $id => $task) {
        $dimension = $plans[$id]['dimension_id'] ?? '';
        if (!isset($counts[$dimension]) || ($task['done'] ?? false) !== true || !is_numeric($task['completedAt'] ?? null)) continue;
        $day = (new DateTimeImmutable('@' . intdiv((int) $task['completedAt'], 1000)))->setTimezone($zone)->format('Y-m-d');
        if ($day >= $start && $day <= $today) $counts[$dimension]++;
    }
    return $counts;
}

/** Check-ins of the habits that active Growth plans link to each dimension. A habit counts once per dimension and day. */
function todo_habit_counts(PDO $db, StateStore $store, string $start, string $today): array
{
    $logged = array_column(todo_select($db, 'SELECT habit_id, COUNT(*) AS days FROM habit_logs WHERE user_id = ? AND done = 1 AND log_date >= ? AND log_date <= ? GROUP BY habit_id', [$start, $today]), 'days', 'habit_id');
    $habits = array_fill_keys(TODO_DIMENSIONS, []);
    foreach (todo_records($store, 'edi_growth_v1', 'plans') as $plan) {
        $dimension = $plan['dimensionId'] ?? '';
        if (!isset($habits[$dimension]) || ($plan['status'] ?? '') === 'archived') continue;
        foreach ($plan['habitIds'] ?? [] as $habit) $habits[$dimension][(string) $habit] = true;
    }
    return array_map(static fn ($ids) => (int) array_sum(array_intersect_key($logged, $ids)), $habits);
}

/** @return array<string,array{minimum:int,done:int}> progress over the last seven days, for dimensions with a minimum */
function todo_floor_progress(PDO $db, StateStore $store, array $tasks, array $plans, string $today): array
{
    $floors = todo_select($db, 'SELECT dimension_id, weekly_minimum FROM dimension_floors WHERE user_id = ?');
    if (!$floors) return [];
    $start = (new DateTimeImmutable($today, new DateTimeZone('UTC')))->modify('-6 days')->format('Y-m-d');
    $finished = todo_finished_counts($tasks, $plans, $start, $today);
    $habits = todo_habit_counts($db, $store, $start, $today);
    $progress = [];
    foreach ($floors as $floor) {
        $dimension = $floor['dimension_id'];
        if (isset($finished[$dimension])) $progress[$dimension] = ['minimum' => (int) $floor['weekly_minimum'], 'done' => $finished[$dimension] + $habits[$dimension]];
    }
    return $progress;
}

/**
 * One thing to do with freed time: a todo that is ready to start, or else a habit not logged today,
 * from the part of life furthest below its weekly minimum.
 * @return array{dimensionId:string,kind:string,id:string,title:string}|null
 */
function todo_suggestion(PDO $db, StateStore $store, array $tasks, array $progress, array $ranked, string $today): ?array
{
    $below = array_filter($progress, static fn ($floor) => $floor['done'] < $floor['minimum']);
    uasort($below, static fn ($a, $b) => $a['done'] / $a['minimum'] <=> $b['done'] / $b['minimum']);
    foreach (array_keys($below) as $dimension) {
        foreach ($ranked as $row) {
            if ($row['dimensionId'] === $dimension && !$row['blockedBy']) return ['dimensionId' => $dimension, 'kind' => 'todo', 'id' => (string) $row['id'], 'title' => is_string($tasks[$row['id']]['title'] ?? null) ? $tasks[$row['id']]['title'] : ''];
        }
        $linked = [];
        foreach (todo_records($store, 'edi_growth_v1', 'plans') as $plan) {
            if (($plan['dimensionId'] ?? '') === $dimension && ($plan['status'] ?? '') !== 'archived') array_push($linked, ...array_map('strval', $plan['habitIds'] ?? []));
        }
        $open = todo_select($db, 'SELECT id, name FROM habits WHERE user_id = ? AND archived = 0 AND id NOT IN (SELECT habit_id FROM habit_logs WHERE user_id = ? AND log_date = ? AND done = 1) ORDER BY id', [life_os_user_id(), $today]);
        foreach ($open as $habit) if (in_array((string) $habit['id'], $linked, true)) return ['dimensionId' => $dimension, 'kind' => 'habit', 'id' => (string) $habit['id'], 'title' => $habit['name']];
    }
    return null;
}

/** What the formula needs to know about one todo and its plan. */
function todo_rank_input(array $task, array $plan): array
{
    $text = static fn (string $field): string => is_string($task[$field] ?? null) ? $task[$field] : '';
    $inputs = ['dimension_id', 'consequence', 'estimate_minutes', 'lead_days', 'weekly_pace_minutes', 'opportunity_ends_on'];
    return ['id' => $task['id'], 'title' => $text('title'), 'due' => $text('due'), 'priority' => $text('priority'),
        'created_at' => is_numeric($task['createdAt'] ?? null) ? (int) $task['createdAt'] : 0] + array_intersect_key($plan, array_flip($inputs));
}

/** @return list<string> parts of life, most important first; empty while the user has no order */
function todo_dimension_order(StateStore $store): array
{
    return array_values(array_intersect($store->get(TODO_ORDER_KEY, []), TODO_DIMENSIONS));
}

/** Everything the formula needs. Call it inside life_os_with_workspace_dates(). */
function todo_ranking_inputs(PDO $db, StateStore $store, ?DateTimeImmutable $now): array
{
    $today = api_today($now);
    $tasks = todo_documents($store);
    $plans = [];
    foreach (todo_select($db, 'SELECT * FROM todo_plans WHERE user_id = ?') as $row) $plans[$row['todo_id']] = todo_plan_row($row);
    $progress = todo_floor_progress($db, $store, $tasks, $plans, $today);
    $open = [];
    foreach ($tasks as $id => $task) if (($task['done'] ?? false) !== true) $open[] = todo_rank_input($task, $plans[$id] ?? []);
    return ['today' => $today, 'tasks' => $tasks, 'plans' => $plans, 'progress' => $progress, 'open' => $open, 'blockers' => todo_blockers($db, $tasks),
        'below' => array_keys(array_filter($progress, static fn ($floor) => $floor['done'] < $floor['minimum'])), 'order' => todo_dimension_order($store)];
}

/** The account's open todos, most urgent first. "Today" is the account's own day. $order replaces the saved one, to try it out. */
function todo_ranking(PDO $db, StateStore $store, ?DateTimeImmutable $now = null, ?array $order = null): array
{
    return life_os_with_workspace_dates($store, function () use ($db, $store, $now, $order): array {
        ['today' => $today, 'tasks' => $tasks, 'plans' => $plans, 'progress' => $progress] = $inputs = todo_ranking_inputs($db, $store, $now);
        $ranked = array_map(static fn ($row) => $row + ['route' => $plans[$row['id']]['route'] ?? null, 'estimateMinutes' => $plans[$row['id']]['estimate_minutes'] ?? null],
            todo_rank($inputs['open'], $inputs['blockers'], $inputs['below'], $today, $order ?? $inputs['order']));
        return ['today' => $today, 'tasks' => $ranked, 'minimums' => $progress, 'suggestion' => todo_suggestion($db, $store, $tasks, $progress, $ranked, $today)];
    });
}
