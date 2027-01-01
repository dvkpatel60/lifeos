<?php

declare(strict_types=1);

// Agent tokens against in-memory SQLite; no config.php or real data is used.
require_once dirname(__DIR__) . '/lib/agent_tokens.php';
require_once dirname(__DIR__) . '/lib/api_token.php';
require_once dirname(__DIR__) . '/lib/api_router.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE app_users (id INTEGER PRIMARY KEY, active INTEGER NOT NULL)');
$db->exec('CREATE TABLE agent_tokens (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, scopes TEXT NOT NULL, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, last_used_at INTEGER, revoked_at INTEGER)');
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('INSERT INTO app_users VALUES (1, 1), (2, 1), (3, 0)');

$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, int $status, string $label, ?string $code = null): void {
    try { $action(); } catch (ApiException $error) {
        check($error->status === $status && ($code === null || $error->errorCode === $code), $label . ' (got ' . $error->status . ' ' . $error->errorCode . ')');
        return;
    }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }

$now = 1800000000000;
$bearer = static fn (array $created) => 'Bearer ' . $created['token'];
$who = static fn (string $authorization, int $at) => agent_token_authenticate($db, $authorization, $at);

as_user(1);
$mine = agent_token_create($db, ['name' => 'Planner'], $now);
check(preg_match('/^lifeos_agent_[a-f0-9]{64}$/D', $mine['token']) === 1 && $mine['scopes'] === AGENT_SCOPES && $mine['expires_at'] === $now + 90 * AGENT_DAY, 'A new agent gets a token for 90 days');
check(!str_contains(json_encode($db->query('SELECT * FROM agent_tokens')->fetchAll()), $mine['token']), 'The token itself is not stored');
check(!preg_match('/hash|"token"/', json_encode(agent_tokens_list($db))), 'The list never shows a token or its hash');
foreach ([[], ['name' => ' '], ['name' => 'a', 'scopes' => []], ['name' => 'a', 'scopes' => ['finance']], ['name' => 'a', 'scopes' => [['todos:read']]], ['name' => 'a', 'scopes' => 'todos:read'], ['name' => 'a', 'expires_in_days' => 0], ['name' => 'a', 'expires_in_days' => 366], ['name' => 'a', 'user_id' => 2]] as $body) {
    fails(static fn () => agent_token_create($db, $body, $now), 422, 'Refuses ' . json_encode($body));
}

$agent = $who($bearer($mine), $now);
check($agent['user_id'] === 1 && $agent['id'] === $mine['id'] && $agent['scopes'] === AGENT_SCOPES, 'A valid token names its agent and account');
check(agent_tokens_list($db)[0]['last_used_at'] === $now, 'Use is recorded');
$who($bearer($mine), $now + 30000);
check(agent_tokens_list($db)[0]['last_used_at'] === $now, 'Use is recorded at most once a minute');
foreach (['', 'Bearer ', $mine['token'], 'Bearer ' . AGENT_TOKEN_PREFIX . str_repeat('0', 64), $bearer($mine) . '0', $bearer($mine) . "\n", 'Basic ' . $mine['token']] as $wrong) check($who($wrong, $now) === null, 'Refuses ' . json_encode(substr($wrong, 0, 24)));
check($who($bearer($mine), $mine['expires_at'] - 1) !== null && $who($bearer($mine), $mine['expires_at']) === null, 'An expired token stops');
check(!api_token_valid($bearer($mine), str_repeat('f', 64)), 'An agent token is not the full-access token');

// Accounts are separate.
as_user(2);
$theirs = agent_token_create($db, ['name' => 'Other', 'scopes' => ['todos:read']], $now);
check(array_column(agent_tokens_list($db), 'name') === ['Other'], 'Another account sees only its own agents');
fails(static fn () => agent_token_revoke($db, $mine['id'], $now), 404, 'Another account cannot revoke an agent');
check($who($bearer($mine), $now) !== null, 'The refused revoke changed nothing');
check($who($bearer($theirs), $now)['user_id'] === 2, 'The account comes from the token');
as_user(3);
check($who($bearer(agent_token_create($db, ['name' => 'Inactive'], $now)), $now) === null, 'A deactivated account has no agents');

as_user(1);
check(agent_token_revoke($db, $mine['id'], $now + 5)['revoked_at'] === $now + 5, 'Revoking records the time');
check($who($bearer($mine), $now + 5) === null, 'A revoked token stops at once');
check(agent_token_revoke($db, $mine['id'], $now + 9)['revoked_at'] === $now + 5, 'Revoking twice keeps the first time');
for ($index = 0; $index < AGENT_TOKEN_LIMIT; $index++) agent_token_create($db, ['name' => "Agent $index"], $now);
fails(static fn () => agent_token_create($db, ['name' => 'One more'], $now), 409, 'The number of agents is limited', 'too_many_tokens');

// Deny by default: everything outside todo-agent is refused before it is looked up.
$reader = ['id' => 'r', 'user_id' => 1, 'name' => 'Reader', 'scopes' => ['todos:read']];
$call = static fn (string $method, string $path, ?array $as) => api_dispatch($db, $method, $path, [], [], ['api_allow_secret_notes' => true], $as);
foreach (['', 'health', 'dashboard', 'goals', 'goals/x', 'todos', 'todos/x', 'tasks', 'tasks/x/complete', 'habits', 'habits/today', 'habits/1/complete', 'finance', 'finance/expenses', 'finance/incomes', 'notepad', 'notepad/x', 'notes', 'notes/x',
    'unknown', 'Todo-Agent', 'todo-agents', 'todo-agent%2F..%2Fnotes', 'notes/todo-agent', './todo-agent', 'a/b/c/d'] as $path) {
    foreach (['GET', 'POST', 'PATCH', 'PUT', 'DELETE'] as $method) fails(static fn () => $call($method, $path, $agent), 403, "Agent refused: $method /$path", 'agent_forbidden');
}
foreach (['todo-agent/../notes', 'todo-agent//notes', 'todo-agent/a/b/c'] as $path) fails(static fn () => $call('GET', $path, $agent), 404, "Nothing behind /$path");
fails(static fn () => $call('POST', 'todo-agent', $reader), 403, 'A read-only agent cannot write', 'scope_required');
fails(static fn () => $call('GET', 'todo-agent', ['scopes' => ['todos:agent']] + $reader), 403, 'Reading needs its own permission', 'scope_required');
check($call('GET', 'health', null)[0]['ok'] === true, 'The full-access token still reaches the rest');

echo "Passed $checks agent token checks\n";
