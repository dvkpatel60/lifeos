<?php

declare(strict_types=1);

// Handoff rules against in-memory SQLite; no config.php or real data is used. Races are tested on MySQL in todo_handoff_race_test.php.
require_once dirname(__DIR__) . '/lib/api_router.php';
require_once dirname(__DIR__) . '/lib/todo_handoff.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE habit_logs (user_id INTEGER NOT NULL, habit_id INTEGER NOT NULL, log_date TEXT NOT NULL, done INTEGER NOT NULL)');
$db->exec("CREATE TABLE todo_plans (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'none', dimension_id TEXT, goal_id TEXT, consequence INTEGER, estimate_minutes INTEGER, lead_days INTEGER, weekly_pace_minutes INTEGER, opportunity_ends_on TEXT, route TEXT, brief TEXT, proposed_due TEXT, proposed_due_url TEXT, proposed_due_certainty TEXT, updated_at INTEGER NOT NULL, PRIMARY KEY (user_id, todo_id))");
$db->exec('CREATE TABLE todo_steps (user_id INTEGER NOT NULL, id TEXT NOT NULL, todo_id TEXT NOT NULL, position INTEGER NOT NULL, action TEXT NOT NULL, minutes INTEGER, payoff TEXT NOT NULL, watch_out TEXT NOT NULL, done_when TEXT NOT NULL, route TEXT, PRIMARY KEY (user_id, id))');
$db->exec('CREATE TABLE todo_sources (user_id INTEGER NOT NULL, id TEXT NOT NULL, todo_id TEXT NOT NULL, position INTEGER NOT NULL, url TEXT NOT NULL, title TEXT NOT NULL, claim TEXT NOT NULL, checked_at INTEGER NOT NULL, PRIMARY KEY (user_id, id))');
$db->exec('CREATE TABLE todo_dependencies (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, blocked_by TEXT NOT NULL, PRIMARY KEY (user_id, todo_id, blocked_by))');
$db->exec('CREATE TABLE dimension_floors (user_id INTEGER NOT NULL, dimension_id TEXT NOT NULL, weekly_minimum INTEGER NOT NULL, PRIMARY KEY (user_id, dimension_id))');
$db->exec('CREATE TABLE todo_handoffs (user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, state TEXT NOT NULL, purpose TEXT NOT NULL, title TEXT, why TEXT, question TEXT, suggested_answer TEXT, agent_name TEXT, claim_id TEXT, claim_expires_at INTEGER, updated_at INTEGER NOT NULL, PRIMARY KEY (user_id, todo_id))');
$db->exec('CREATE TABLE todo_activity (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, todo_id TEXT NOT NULL, author TEXT NOT NULL, agent_name TEXT, kind TEXT NOT NULL, content TEXT NOT NULL, created_at INTEGER NOT NULL)');
$store = new StateStore($db);

$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, int $status, string $code, string $label): void {
    try { $action(); } catch (ApiException $error) {
        check($error->status === $status && $error->errorCode === $code, $label . ' (got ' . $error->status . ' ' . $error->errorCode . ': ' . $error->getMessage() . ')');
        return;
    }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }
$seed = static function (array $tasks) use ($db): void {
    $db->prepare('REPLACE INTO app_state VALUES (?, ?, ?)')->execute([life_os_user_id(), 'edi_todos_v1', json_encode(['tasks' => $tasks])]);
};
$agent = ['id' => 'a', 'user_id' => 1, 'name' => 'Planner', 'scopes' => ['todos:read', 'todos:agent']];
$api = static fn (string $method, string $path, array $body = [], ?array $as = null) => api_dispatch($db, $method, 'todo-agent' . $path, $body, [], [], $as ?? $agent)[0];
$state = static fn (string $id) => handoff_read($db, $store, $id)['handoff']['state'] ?? null;
$document = static fn () => $db->query("SELECT state_value FROM app_state WHERE user_id = 1 AND state_key = 'edi_todos_v1'")->fetchColumn();
$minute = 60000;
$now = api_now();

as_user(1);
$db->exec("INSERT INTO app_state VALUES (1, 'edi_timezone_v1', 'UTC'), (2, 'edi_timezone_v1', 'UTC')");
$day = static fn (int $days) => gmdate('Y-m-d', time() + $days * 86400);
$tasks = [['id' => 'later', 'title' => 'Later', 'due' => $day(90)], ['id' => 'soon', 'title' => 'Soon', 'due' => $day(1), 'notes' => 'Mine'], ['id' => 'mine', 'title' => 'Not handed over', 'due' => $day(-1)],
    ['id' => 'stuck', 'title' => 'Blocked', 'due' => $day(-2)], ['id' => 'closed', 'title' => 'Closed', 'done' => true]];
$seed($tasks);
$before = $document();

// Only what the user hands over can be claimed.
fails(static fn () => $api('POST', '/soon/claim'), 409, 'not_ready', 'An ordinary to-do cannot be claimed');
check($api('POST', '/next/claim') === null, 'Nothing is waiting at first');
fails(static fn () => handoff_give($db, $store, 'closed'), 409, 'todo_closed', 'A completed to-do cannot be handed over');
fails(static fn () => handoff_give($db, $store, 'missing'), 404, 'not_found', 'A missing to-do cannot be handed over');
foreach (['later', 'soon', 'stuck'] as $id) handoff_give($db, $store, $id);
todo_blockers_save($db, $store, 'stuck', ['mine']);
fails(static fn () => $api('POST', '/stuck/claim'), 409, 'blocked', 'A blocked to-do cannot be claimed');

// The priority engine picks, not the order of handing over.
$claim = $api('POST', '/next/claim');
check($claim['todo']['id'] === 'soon' && $claim['todo']['notes'] === 'Mine' && $claim['handoff']['agent'] === 'Planner', 'The most urgent waiting to-do comes first');
check($claim['claim_expires_at'] >= $now + 30 * $minute && $claim['claim_expires_at'] < $now + 31 * $minute, 'A claim lasts 30 minutes');
check(!str_contains(json_encode([$api('GET', ''), $api('GET', '/soon'), handoff_read($db, $store, 'soon'), handoff_waiting($db, $store)]), $claim['claim_id']), 'The claim ID is never shown to others');
fails(static fn () => $api('POST', '/soon/claim'), 409, 'already_claimed', 'A claimed to-do cannot be claimed again');
check($api('POST', '/next/claim')['todo']['id'] === 'later' && $api('POST', '/next/claim') === null, 'The next claim takes the next one; the blocked one never comes up');
handoff_give($db, $store, 'soon');
check($state('soon') === 'working', 'Handing over twice does not disturb an agent');

// Progress, one question, the answer, and a second run that sees both.
$held = ['claim_id' => $claim['claim_id']];
check($api('POST', '/soon/progress', $held + ['note' => 'Halfway', 'lease_minutes' => 60])['claim_expires_at'] >= $now + 60 * $minute, 'Progress renews the lease');
fails(static fn () => $api('POST', '/soon/ask', $held + ['question' => 'Which one?']), 422, 'validation_error', 'A question needs a suggested answer');
$api('POST', '/soon/ask', $held + ['question' => 'Which one?', 'suggested_answer' => 'The blue one']);
$waiting = handoff_waiting($db, $store);
check(count($waiting) === 1 && $waiting[0]['question'] === 'Which one?' && $waiting[0]['suggested_answer'] === 'The blue one' && $waiting[0]['title'] === 'Soon', 'The question waits for the user');
fails(static fn () => $api('POST', '/soon/ask', $held + ['question' => 'And?', 'suggested_answer' => 'x']), 409, 'claim_lost', 'Only one question at a time');
fails(static fn () => $api('POST', '/soon/claim'), 409, 'not_ready', 'An unanswered to-do cannot be claimed');
handoff_answer($db, $store, 'soon', 'The green one');
fails(static fn () => handoff_answer($db, $store, 'soon', 'Again'), 409, 'nothing_to_answer', 'One answer per question');
$second = $api('POST', '/next/claim');
check($second['todo']['id'] === 'soon' && array_column($second['activity'], 'kind') === ['progress', 'question', 'answer'] && end($second['activity'])['content'] === 'The green one', 'The next run sees the answer');
foreach (['progress' => ['note' => 'x'], 'finish' => ['report' => 'x'], 'release' => [], 'propose' => ['plan' => ['lead_days' => 1]]] as $action => $body) {
    fails(static fn () => $api('POST', "/soon/$action", $held + $body), 409, 'claim_lost', "The old claim cannot $action");
}

// Finishing is not completing.
$held = ['claim_id' => $second['claim_id']];
$api('POST', '/soon/finish', $held + ['report' => 'Done, see notes.']);
check($state('soon') === 'done' && handoff_waiting($db, $store)[0]['state'] === 'done' && $document() === $before, 'Finished work waits for approval and the to-do is untouched');
foreach (['complete', 'approve', 'give', 'answer', 'take_back', 'delete'] as $action) fails(static fn () => $api('POST', "/soon/$action", $held), 404, 'not_found', "Agents have no way to $action");
foreach (['PATCH', 'PUT', 'DELETE'] as $method) fails(static fn () => $api($method, '/soon'), 405, 'method_not_allowed', "Agents cannot $method a to-do");
handoff_answer($db, $store, 'soon', 'Not quite');
check($state('soon') === 'ready', 'Finished work can be sent back');

// An expired lease can be taken over; until then the first agent may still write.
$first = handoff_claim($db, $store, 'soon', 'One', 5, $now);
fails(static fn () => handoff_claim($db, $store, 'soon', 'Two', null, $now + 5 * $minute), 409, 'already_claimed', 'A lease holds to its last moment');
handoff_progress($db, $store, 'soon', $first['claim_id'], 'Late but still mine', 5, $now + 6 * $minute);
check(handoff_all($db, $store, $now + 12 * $minute)['soon']['stalled'] === true, 'A silent agent shows as stalled');
$taken = handoff_claim_next($db, $store, 'Two', null, null, $now + 12 * $minute);
check($taken['todo']['id'] === 'soon', 'An expired claim is taken over');
fails(static fn () => handoff_finish($db, $store, 'soon', $first['claim_id'], 'Too late'), 409, 'claim_lost', 'The first agent can no longer write');
handoff_release($db, $store, 'soon', $taken['claim_id'], 'Cannot reach the site');
check($state('soon') === 'ready' && array_slice(handoff_read($db, $store, 'soon')['activity'], -1)[0]['kind'] === 'released', 'Releasing queues it again with a note');

// The user can always step in.
$mine = handoff_claim($db, $store, 'soon', 'One');
handoff_take_back($db, 'soon');
fails(static fn () => handoff_progress($db, $store, 'soon', $mine['claim_id'], 'x'), 409, 'claim_lost', 'Taking back stops the agent');
check($state('soon') === null && count(handoff_read($db, $store, 'soon')['activity']) > 0, 'The activity stays');
handoff_give($db, $store, 'soon');
$mine = handoff_claim($db, $store, 'soon', 'One');
$tasks[1]['done'] = true;
$seed($tasks);
fails(static fn () => handoff_finish($db, $store, 'soon', $mine['claim_id'], 'x'), 409, 'todo_closed', 'Completing the to-do ends the handoff');
$seed(array_values(array_filter($tasks, static fn ($task) => $task['id'] !== 'soon')));
fails(static fn () => handoff_finish($db, $store, 'soon', $mine['claim_id'], 'x'), 404, 'not_found', 'Deleting the to-do ends the handoff');
check(!isset(handoff_all($db, $store)['soon']), 'Handoffs of closed to-dos are ignored');
$tasks[1]['done'] = false;
$tasks[2]['done'] = true;
$seed($tasks);
check(handoff_claim($db, $store, 'stuck', 'One')['todo']['id'] === 'stuck', 'Completing the blocker frees the to-do');

// Planning: a proposal fills gaps, never replaces the user's own values.
handoff_take_back($db, 'soon');
handoff_give($db, $store, 'soon', 'plan');
check($api('POST', '/next/claim', ['purpose' => 'work']) === null, 'An agent can ask for one kind of work');
$plan = $api('POST', '/next/claim', ['purpose' => 'plan']);
$held = ['claim_id' => $plan['claim_id']];
todo_plan_save($db, $store, 'soon', ['estimate_minutes' => 20, 'lead_days' => 4]);
foreach ([['state' => 'accepted'], ['goal_id' => 'x'], ['due' => $day(3)], ['proposed_due' => $day(3)], ['proposed_due' => $day(3), 'proposed_due_url' => 'https://example.org/', 'proposed_due_certainty' => 'user'], ['consequence' => 9], []] as $bad) {
    fails(static fn () => $api('POST', '/soon/propose', $held + ['plan' => $bad]), 422, 'validation_error', 'Refuses the proposal ' . json_encode($bad));
}
fails(static fn () => $api('POST', '/soon/propose', $held + ['plan' => 'text']), 422, 'validation_error', 'A proposal is an object');
check(todo_plan_read($db, $store, 'soon')['state'] === 'none', 'A refused proposal changes nothing');
$saved = $api('POST', '/soon/propose', $held + ['plan' => ['estimate_minutes' => 500, 'lead_days' => null, 'consequence' => 2, 'steps' => [['action' => 'Call them', 'minutes' => 5]], 'proposed_due' => $day(3), 'proposed_due_url' => 'https://example.org/', 'proposed_due_certainty' => 'official']]);
check($saved['plan']['state'] === 'proposed' && $saved['plan']['estimate_minutes'] === 20 && $saved['plan']['lead_days'] === 4 && $saved['plan']['consequence'] === 2 && $saved['kept'] === ['estimate_minutes', 'lead_days'], 'The user\'s own values win');
check(json_decode($document(), true)['tasks'][1]['due'] === $day(1), 'A proposed date does not touch the deadline');
todo_plan_save($db, $store, 'soon', ['state' => 'accepted']);
fails(static fn () => $api('POST', '/soon/propose', $held + ['plan' => ['route' => 'you']]), 409, 'plan_accepted', 'An accepted plan is closed to agents');

// Suggestions do nothing by themselves.
$idea = $api('POST', '', ['title' => 'Renew the passport', 'why' => 'It expires in March.']);
check($idea['state'] === 'suggested' && !isset(array_column($api('GET', '')['todos'], null, 'id')[$idea['todo_id']]), 'A suggestion is not a to-do');
fails(static fn () => $api('POST', "/{$idea['todo_id']}/claim"), 404, 'not_found', 'A suggestion cannot be claimed');
check(array_column(handoff_waiting($db, $store), 'title') === ['Renew the passport'], 'The user sees the suggestion');
$seed([...$tasks, ['id' => $idea['todo_id'], 'title' => 'Renew my passport']]);
handoff_give($db, $store, $idea['todo_id']);
check($state($idea['todo_id']) === 'ready', 'Accepting it with the same ID queues it');
for ($index = 0; $index < HANDOFF_SUGGESTION_LIMIT; $index++) $last = handoff_suggest($db, $store, 'One', "Idea $index", '');
fails(static fn () => handoff_suggest($db, $store, 'One', 'One more', ''), 409, 'too_many_suggestions', 'Unread suggestions are limited');
handoff_take_back($db, $last['todo_id']);
check(!isset(handoff_all($db, $store)[$last['todo_id']]), 'A suggestion can be dismissed');

foreach ([0, 241, '30', 1.5] as $lease) fails(static fn () => $api('POST', '/next/claim', ['lease_minutes' => $lease]), 422, 'validation_error', 'Refuses a lease of ' . json_encode($lease));
fails(static fn () => $api('POST', '/next/finish', ['claim_id' => 'x', 'report' => 'x']), 404, 'not_found', 'next only works with claim');
fails(static fn () => $api('POST', '/soon/finish', ['report' => 'x']), 422, 'validation_error', 'Writing needs a claim ID');
fails(static fn () => $api('POST', '/soon/claim', [], ['scopes' => ['todos:read']] + $agent), 403, 'scope_required', 'A read-only agent cannot claim');

// Another account with a to-do of the same ID sees none of this.
as_user(2);
$seed([['id' => 'soon', 'title' => 'Theirs']]);
check(handoff_waiting($db, $store) === [] && handoff_read($db, $store, 'soon') === ['handoff' => null, 'activity' => []], 'Accounts are separate');
fails(static fn () => handoff_progress($db, $store, 'soon', $plan['claim_id'], 'x'), 409, 'claim_lost', 'A claim does not work in another account');
handoff_take_back($db, 'soon');
as_user(1);
check($state('soon') === 'working', 'Another account cannot take it back');

echo "Passed $checks handoff checks\n";
