<?php

declare(strict_types=1);

// The planner that runs beside LifeOS gets and loses its access with its switch; in-memory SQLite and a temporary folder only.
require_once dirname(__DIR__) . '/lib/planner_access.php';
require_once dirname(__DIR__) . '/lib/planner_ai.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE app_users (id INTEGER PRIMARY KEY, active INTEGER NOT NULL)');
$db->exec('INSERT INTO app_users VALUES (1, 1), (2, 1)');
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE agent_tokens (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, scopes TEXT NOT NULL, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, last_used_at INTEGER, revoked_at INTEGER)');
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }

$folder = sys_get_temp_dir() . '/planner-access-' . bin2hex(random_bytes(6));
mkdir($folder, 0700);
$now = 1800000000000;
$switch = static function (bool $on) use ($db, $now): void { ai_feature_save($db, ['feature' => 'planner', 'enabled' => $on]); planner_access_sync($db, $now); };
$token = static fn (int $user) => is_file("$folder/$user.token") ? file_get_contents("$folder/$user.token") : null;
$agent = static fn (string $value, int $at) => agent_token_authenticate($db, 'Bearer ' . $value, $at);

try {
    as_user(1);
    $switch(true);
    check(planner_presence($db, $now) === 'manual' && agent_tokens_list($db) === [], 'Without a shared folder nothing is created');

    putenv('LIFEOS_PLANNER_DIR=' . $folder);
    check(planner_presence($db, $now) === 'stopped', 'On without access does not count as running');
    $switch(true);
    $first = $token(1);
    check((fileperms("$folder/1.token") & 0777) === 0600, 'Only the account of the server can read the token');
    check(planner_presence($db, $now) === 'starting' && planner_presence($db, $now + PLANNER_START_MS) === 'stopped', 'A planner that never calls is not running');
    check($agent($first, $now)['scopes'] === ['todos:read', 'todos:agent', 'ai:plan'], 'The access is limited to planning');
    check(planner_presence($db, $now + PLANNER_START_MS) === 'running' && planner_presence($db, $now + PLANNER_QUIET_MS) === 'stopped', 'Running means that it called recently');
    $switch(true);
    check($token(1) === $first && count(agent_tokens_list($db)) === 1, 'Changing a limit keeps the access');
    check(!str_contains(json_encode(agent_tokens_list($db)), $first), 'The list of agents never shows the token');

    as_user(2);
    check(planner_presence($db, $now) === 'off', 'Every account has its own switch');
    $switch(true);
    check($agent($token(2), $now)['user_id'] === 2 && $token(1) === $first, 'Every account has its own access');

    as_user(1);
    $switch(false);
    check($token(1) === null && $agent($first, $now) === null && planner_presence($db, $now) === 'off', 'Switching off ends the access at once');
    check($token(2) !== null, 'Other accounts keep planning');
    $switch(true);
    agent_token_revoke($db, $agent($token(1), $now)['id'], $now);
    check(planner_presence($db, $now) === 'stopped', 'Revoking it under Agents is noticed');
    $revoked = $token(1);
    $switch(true);
    check($token(1) !== $revoked && $agent($token(1), $now) !== null, 'Switching on again repairs it');

    $switch(false);
    for ($i = 0; $i < AGENT_TOKEN_LIMIT; $i++) agent_token_create($db, ['name' => "Agent $i"], $now);
    try { $switch(true); check(false, 'The limit on agents applies'); }
    catch (ApiException $error) { check($error->errorCode === 'too_many_tokens' && !ai_controls($db)['features']['planner']['enabled'] && $token(1) === null, 'Without access planning stays off'); }
    check(glob($folder . '/new*') === [], 'No drafts are left behind');
} finally {
    array_map('unlink', glob($folder . '/*'));
    rmdir($folder);
}
echo "$checks planner access checks passed.\n";
