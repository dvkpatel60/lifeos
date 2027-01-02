<?php
declare(strict_types=1);

// Run only against an explicitly supplied disposable local MySQL port.
$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Supply a dedicated local MySQL test port.');
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', getenv('LIFEOS_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$fixture = sys_get_temp_dir() . '/lifeos_migration_' . bin2hex(random_bytes(6));
mkdir($fixture);
copy(dirname(__DIR__) . '/db.php', $fixture . '/db.php');
$fixtureConfig = ['db_host' => '127.0.0.1', 'db_name' => 'unused', 'db_user' => 'root', 'db_password' => '', 'username' => bin2hex(random_bytes(8)), 'password' => bin2hex(random_bytes(32))];
file_put_contents($fixture . '/config.php', '<?php return ' . var_export($fixtureConfig, true) . ';');
require $fixture . '/db.php';
require dirname(__DIR__) . '/lib/schema.php';
$databases = [];
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException($label); $checks++; }
function database(): PDO {
    global $server, $databases, $port;
    $name = 'lifeos_migration_test_' . bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4'); $databases[] = $name;
    return new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $name, 'root', getenv('LIFEOS_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
try {
    $db = database();
    check(life_os_migrate($db) === LIFE_OS_SCHEMA_VERSION, 'Fresh database runs every migration');
    check(life_os_schema_version($db) === LIFE_OS_SCHEMA_VERSION, 'Current schema version is recorded');
    check((int) $db->query('SELECT COUNT(*) FROM notepad_revisions')->fetchColumn() === 0, 'Fresh Notepad revision table is empty');
    check((int) $db->query('SELECT COUNT(*) FROM notepad_shares')->fetchColumn() === 0, 'Notes remain private by default after migration');
    check((int) $db->query('SELECT COUNT(*) FROM mail_accounts')->fetchColumn() === 0 && (int) $db->query('SELECT COUNT(*) FROM mail_digests')->fetchColumn() === 0, 'Mail tables created empty');
    check((int) $db->query('SELECT COUNT(*) FROM ai_connections')->fetchColumn() === 0, 'No AI provider is connected at first');
    check((int) $db->query("SELECT COUNT(*) FROM app_users WHERE id = 1 AND role = 'admin' AND active = 1")->fetchColumn() === 1, 'Fresh database has an active original administrator');
    check((int) $db->query('SELECT COUNT(*) FROM habits')->fetchColumn() === 3, 'First setup seeds defaults');
    $db->exec('DELETE FROM habits');
    check(life_os_migrate($db) === 0, 'Current schema skips all DDL');
    check((int) $db->query('SELECT COUNT(*) FROM habits')->fetchColumn() === 0, 'Empty habits stay empty');
    $db->exec("INSERT INTO app_state (state_key, state_value) VALUES ('preserve', '{\"unknown\":{}}')");
    $hash = $db->query('SELECT password_hash FROM app_credentials')->fetchColumn();
    // Simulate an existing installation that has no migration history.
    $db->exec('DROP TABLE schema_migrations');
    file_put_contents($fixture . '/config.php', "<?php return ['db_host'=>'127.0.0.1','db_name'=>'unused','db_user'=>'root','db_password'=>''];");
    check(life_os_migrate($db) === LIFE_OS_SCHEMA_VERSION, 'Unversioned installation upgrades without bootstrap password');
    check($db->query('SELECT password_hash FROM app_users WHERE id = 1')->fetchColumn() === $hash, 'Original account keeps its password hash');
    check((int) $db->query("SELECT user_id FROM app_state WHERE state_key='preserve'")->fetchColumn() === 1, 'Existing records belong to the original account');
    check($db->query("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'app_state' AND index_name = 'PRIMARY'")->fetchColumn() === 'user_id,state_key', 'State documents are unique per account');
    $db->exec("INSERT INTO app_state (user_id, state_key, state_value) VALUES (2, 'preserve', 'second account')");
    check($db->query("SELECT state_value FROM app_state WHERE user_id = 1 AND state_key='preserve'")->fetchColumn() === '{"unknown":{}}', 'Another account can reuse a key without touching the original');
    check($db->query('SELECT password_hash FROM app_credentials')->fetchColumn() === $hash, 'Credentials preserved');
    check($db->query("SELECT state_value FROM app_state WHERE user_id=1 AND state_key='preserve'")->fetchColumn() === '{"unknown":{}}', 'State bytes preserved');
    check((int) $db->query('SELECT COUNT(*) FROM habits')->fetchColumn() === 0, 'Existing empty installation not seeded');
    $db->exec('DELETE FROM schema_migrations WHERE version >= 2');
    $db->exec('DROP TABLE login_throttle');
    check(life_os_migrate($db) === LIFE_OS_SCHEMA_VERSION - 1, 'Prototype version one upgrades');
    check((int) $db->query('SELECT COUNT(*) FROM login_throttle')->fetchColumn() === 0, 'Throttle table restored by upgrade');
    check($db->query("SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'login_throttle' AND index_name = 'idx_login_throttle_expiry'")->fetchColumn() === 'first_failure_at', 'Throttle expiry cleanup is indexed');
    // A real version 2 installation upgrades to accounts with its data owned by the original account.
    file_put_contents($fixture . '/config.php', '<?php return ' . var_export($fixtureConfig, true) . ';');
    $old = database();
    $old->exec('CREATE TABLE schema_migrations (version INT UNSIGNED PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    life_os_schema_initial($old); life_os_schema_upgrade($old);
    $old->exec('INSERT INTO schema_migrations (version) VALUES (1), (2)');
    $old->exec("INSERT INTO app_state (state_key, state_value) VALUES ('edi_notes_v1', 'owner notes')");
    $oldHash = $old->query('SELECT password_hash FROM app_credentials')->fetchColumn();
    check(life_os_migrate($old) === LIFE_OS_SCHEMA_VERSION - 2, 'Version 2 installation upgrades through current schema');
    check($old->query("SELECT CONCAT(role, ':', active, ':', password_hash) FROM app_users WHERE id = 1")->fetchColumn() === 'admin:1:' . $oldHash, 'Original sign-in becomes the active administrator');
    check((int) $old->query("SELECT user_id FROM app_state WHERE state_key = 'edi_notes_v1'")->fetchColumn() === 1, 'Version 2 records belong to the original account');
    check((int) $old->query('SELECT COUNT(*) FROM habits WHERE user_id = 1')->fetchColumn() === (int) $old->query('SELECT COUNT(*) FROM habits')->fetchColumn(), 'Version 2 habits belong to the original account');
    $old->exec("INSERT INTO categories (user_id, name, created_at) VALUES (2, 'Focus', 'now')");
    check((int) $old->query("SELECT COUNT(*) FROM categories WHERE name = 'Focus'")->fetchColumn() === 2, 'Category names are unique per account, not globally');
    // Version 4 had Notepad documents but no revision table. Preserve both
    // accounts' original bytes and create exactly one snapshot per document.
    $v4 = database();
    $v4->exec('CREATE TABLE schema_migrations (version INT UNSIGNED PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    life_os_schema_initial($v4);
    life_os_schema_upgrade($v4);
    life_os_schema_users($v4);
    life_os_schema_mail($v4);
    $v4->exec('INSERT INTO schema_migrations (version) VALUES (1), (2), (3), (4)');
    $documents = [
        1 => ['id' => 'same-note', 'title' => 'First note', 'body' => '# First body', 'format' => 'markdown'],
        2 => ['id' => 'same-note', 'title' => 'Second note', 'body' => '<p>Second body</p>', 'format' => 'html'],
    ];
    $state = $v4->prepare("INSERT INTO app_state (user_id, state_key, state_value) VALUES (?, 'edi_notepad_v1', ?)");
    foreach ($documents as $account => $note) $state->execute([$account, json_encode(['notes' => [$note]], JSON_THROW_ON_ERROR)]);
    check(life_os_migrate($v4) === LIFE_OS_SCHEMA_VERSION - 4, 'Version 4 upgrades through current schema');
    $revisions = $v4->query('SELECT user_id, note_id, event, snapshot FROM notepad_revisions ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC);
    check(count($revisions) === count($documents), 'Each account receives its own initial Notepad revision');
    foreach ($revisions as $revision) {
        $account = (int) $revision['user_id'];
        check(isset($documents[$account]) && $revision['note_id'] === 'same-note' && $revision['event'] === 'saved'
            && json_decode($revision['snapshot'], true, flags: JSON_THROW_ON_ERROR) === $documents[$account], 'Notepad snapshot preserves the corresponding account document');
    }
    $preserved = $v4->query("SELECT user_id, state_value FROM app_state WHERE state_key='edi_notepad_v1' ORDER BY user_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    check($preserved === array_map(static fn(array $note): string => json_encode(['notes' => [$note]], JSON_THROW_ON_ERROR), $documents), 'Original Notepad documents are unchanged');
    check(life_os_migrate($v4) === 0 && (int) $v4->query('SELECT COUNT(*) FROM notepad_revisions')->fetchColumn() === count($documents), 'Repeated runs never duplicate the Notepad revisions');

    // Simulate v5 accounts with different statuses and verify the sole owner
    // policy does not change sign-in credentials or any workspace state.
    $roles = database();
    life_os_migrate($roles);
    $roles->exec('DELETE FROM schema_migrations WHERE version >= 6');
    $hash2 = password_hash('former-admin-test-only', PASSWORD_DEFAULT);
    $insertUser = $roles->prepare('INSERT INTO app_users (id, username, password_hash, role, active) VALUES (?, ?, ?, ?, ?)');
    $insertUser->execute([2, 'active-admin', $hash2, 'admin', 1]);
    $insertUser->execute([3, 'inactive-admin', $hash2, 'admin', 0]);
    $insertUser->execute([4, 'existing-member', $hash2, 'user', 1]);
    $roles->exec("INSERT INTO app_state (user_id, state_key, state_value) VALUES (2, 'preserve', 'second account')");
    $accountsBefore = $roles->query('SELECT id, username, password_hash, active FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    check(life_os_migrate($roles) === LIFE_OS_SCHEMA_VERSION - 5, 'Version 5 upgrades to one owner');
    check($roles->query('SELECT id, role FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === [1 => 'admin', 2 => 'user', 3 => 'user', 4 => 'user'], 'Only the original active administrator is retained as owner');
    check($roles->query('SELECT id, username, password_hash, active FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $accountsBefore, 'Migration preserves passwords, usernames and all active statuses');
    check($roles->query("SELECT state_value FROM app_state WHERE user_id = 2 AND state_key = 'preserve'")->fetchColumn() === 'second account', 'Member workspace state is unchanged');

    // With an inactive original owner, reject migration until the operator
    // explicitly identifies another active administrator. Never elevate a member.
    $roles->exec('DELETE FROM schema_migrations WHERE version >= 6');
    $roles->exec("UPDATE app_users SET active = 0 WHERE id = 1");
    $roles->exec("UPDATE app_users SET role = 'admin' WHERE id = 2");
    $rolesBefore = $roles->query('SELECT id, role FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    try { life_os_migrate($roles); throw new LogicException('Inactive original administrator accepted'); }
    catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'active administrator'), 'Inactive original administrator requires explicit owner selection'); }
    check(life_os_schema_version($roles) === 5 && $roles->query('SELECT id, role FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === $rolesBefore, 'Invalid default owner does not change roles or advance schema');
    file_put_contents($fixture . '/config.php', '<?php return ' . var_export($fixtureConfig + ['account_owner_id' => 4], true) . ';');
    try { life_os_migrate($roles); throw new LogicException('Existing member accepted as owner'); }
    catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'active administrator'), 'Explicit member owner is rejected'); }
    check(life_os_schema_version($roles) === 5 && $roles->query('SELECT id, role FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === $rolesBefore, 'Invalid explicit owner does not change roles or advance schema');
    file_put_contents($fixture . '/config.php', '<?php return ' . var_export($fixtureConfig + ['account_owner_id' => 2], true) . ';');
    check(life_os_migrate($roles) === LIFE_OS_SCHEMA_VERSION - 5, 'Explicit active administrator can be retained as owner');
    check($roles->query('SELECT id, role FROM app_users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) === [1 => 'user', 2 => 'admin', 3 => 'user', 4 => 'user'], 'Explicit choice leaves exactly one owner');
    check(life_os_migrate($roles) === 0, 'Re-running migration preserves explicit owner');
    $credentials = $roles->prepare('INSERT INTO app_users (username, password_hash) VALUES (?, ?)');
    $credentials->execute(['default-member', $hash2]);
    check($roles->query("SELECT role FROM app_users WHERE username = 'default-member'")->fetchColumn() === 'user', 'Default database role is member');
    file_put_contents($fixture . '/config.php', '<?php return ' . var_export($fixtureConfig, true) . ';');

    // Version 7 kept one shared provider, plus a separate key with each mailbox.
    putenv('LIFEOS_SECRET_KEY=migration-test-only-key');
    require_once dirname(__DIR__) . '/lib/secret_box.php';
    $v7 = database();
    life_os_migrate($v7);
    $v7->exec('DELETE FROM schema_migrations WHERE version >= 8');
    $v7->exec('DROP TABLE ai_connections');
    $v7->exec("CREATE TABLE ai_settings (user_id INT UNSIGNED PRIMARY KEY, provider VARCHAR(32) NOT NULL, model VARCHAR(200) NOT NULL, base_url VARCHAR(255) NOT NULL DEFAULT '', secret TEXT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $shared = fn (int $user, string $key): string => secret_box_seal($key, "lifeos-ai-settings|$user|key");
    $mailKey = fn (int $user, string $key): string => secret_box_seal($key, "lifeos-mail|$user|ai");
    $router = 'https://openrouter.ai/api/v1';
    $chat = $v7->prepare('INSERT INTO ai_settings (user_id, provider, model, base_url, secret) VALUES (?, ?, ?, ?, ?)');
    $box = $v7->prepare("INSERT INTO mail_accounts (user_id, imap_host, imap_user, imap_secret, ai_provider, ai_model, ai_base_url, ai_secret) VALUES (?, 'imap.example.com', 'me', 'sealed-mail-password', ?, ?, ?, ?)");
    $original = $shared(1, 'chat-key-1');
    $chat->execute([1, 'openai_compatible', 'chat-model', $router, $original]);
    $chat->execute([2, 'anthropic', 'claude-test', '', $shared(2, 'chat-key-2')]);
    $box->execute([1, 'openai_compatible', 'mail-model', $router, $mailKey(1, 'mail-key-1')]);
    $box->execute([2, 'gemini', 'gemini-test', '', $mailKey(2, 'mail-key-2')]);
    $box->execute([3, 'openai', 'gpt-test', '', $mailKey(3, 'mail-key-3')]);
    $box->execute([4, '', '', '', null]);
    check(life_os_migrate($v7) === LIFE_OS_SCHEMA_VERSION - 7, 'Version 7 upgrades through current schema');
    $connections = [];
    foreach ($v7->query('SELECT * FROM ai_connections ORDER BY user_id, id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $connections[$row['user_id']][] = [$row['provider'], $row['model'], secret_box_open($row['secret'], "lifeos-ai-settings|{$row['user_id']}|key"), (int) $row['active']];
        if ((int) $row['user_id'] === 1) check($row['secret'] === $original && $row['base_url'] === $router, 'The shared provider keeps its address and exact ciphertext');
    }
    check($connections === [
        1 => [['openai_compatible', 'chat-model', 'chat-key-1', 1]],
        2 => [['anthropic', 'claude-test', 'chat-key-2', 1], ['gemini', 'gemini-test', 'mail-key-2', 0]],
        3 => [['openai', 'gpt-test', 'mail-key-3', 1]],
    ], 'Chat providers stay in use, and mailbox providers join them');
    check((int) $v7->query("SELECT COUNT(*) FROM mail_accounts WHERE imap_secret = 'sealed-mail-password' AND ai_provider = '' AND ai_secret IS NULL")->fetchColumn() === 4, 'Mailboxes stay connected without their old AI keys');
    check(!$v7->query("SHOW TABLES LIKE 'ai_settings'")->fetchColumn(), 'No second copy of the shared key remains');
    $v7->exec('DELETE FROM schema_migrations WHERE version >= 8');
    check(life_os_migrate($v7) === LIFE_OS_SCHEMA_VERSION - 7 && (int) $v7->query('SELECT COUNT(*) FROM ai_connections')->fetchColumn() === 4, 'Repeating the step adds nothing');

    // Version 8 gains empty planning tables; saved documents and provider keys stay byte for byte.
    $v8 = database();
    life_os_migrate($v8);
    $planning = ['todo_plans', 'todo_steps', 'todo_sources', 'todo_dependencies', 'dimension_floors', 'agent_tokens', 'todo_handoffs', 'todo_activity', 'chat_conversations', 'chat_messages', 'playbooks'];
    foreach ($planning as $table) $v8->exec("DROP TABLE $table");
    $v8->exec('DELETE FROM schema_migrations WHERE version >= 9');
    $todos = '{"tasks":[{"id":"a","title":"Caf\u00e9","extra":{}}],"lists":[]}';
    $v8->prepare("INSERT INTO app_state (user_id, state_key, state_value) VALUES (1, 'edi_todos_v1', ?)")->execute([$todos]);
    $v8->exec("INSERT INTO ai_connections (user_id, provider, model, secret, active) VALUES (1, 'openai', 'gpt-test', 'sealed', 1)");
    // An interrupted upgrade may have created only some of the tables.
    life_os_schema_todo_plans($v8);
    $v8->exec('DROP TABLE todo_dependencies');
    check(life_os_migrate($v8) === LIFE_OS_SCHEMA_VERSION - 8, 'Version 8 upgrades, also after an interruption');
    foreach ($planning as $table) check((int) $v8->query("SELECT COUNT(*) FROM $table")->fetchColumn() === 0, "$table starts empty");
    check($v8->query("SELECT state_value FROM app_state WHERE state_key = 'edi_todos_v1'")->fetchColumn() === $todos, 'Todos are unchanged');
    check($v8->query('SELECT secret FROM ai_connections')->fetchColumn() === 'sealed', 'AI providers are unchanged');

    // The same code runs on SQLite in todo_plans_test.php; this checks it against the real tables.
    require_once dirname(__DIR__) . '/lib/todo_plans.php';
    $state = new StateStore($v8);
    $v8->prepare("UPDATE app_state SET state_value = ? WHERE state_key = 'edi_todos_v1'")->execute(['{"tasks":[{"id":"a","title":"One","due":"2027-01-02"},{"id":"A","title":"Two"}]}']);
    $steps = [['action' => 'Première étape', 'minutes' => 5, 'route' => 'you'], ['action' => 'Second']];
    $plan = todo_plan_save($v8, $state, 'a', ['state' => 'proposed', 'dimension_id' => 'health', 'estimate_minutes' => 30, 'opportunity_ends_on' => '2027-01-03', 'brief' => ['why' => 'é'], 'steps' => $steps,
        'sources' => [['url' => 'https://example.org/', 'title' => 'Example']]]);
    check(array_column($plan['steps'], 'action') === ['Première étape', 'Second'] && $plan['steps'][0]['minutes'] === 5 && $plan['brief'] === ['why' => 'é'] && count($plan['sources']) === 1, 'MySQL stores a complete plan');
    check(todo_plan_save($v8, $state, 'a', ['estimate_minutes' => 60])['opportunity_ends_on'] === '2027-01-03', 'MySQL keeps fields that were not sent');
    check(todo_plan_read($v8, $state, 'A')['state'] === 'none', 'IDs that differ only by case are different todos');
    todo_blockers_save($v8, $state, 'a', ['A']);
    try { todo_blockers_save($v8, $state, 'A', ['a']); throw new LogicException('Loop accepted'); }
    catch (ApiException $error) { check($error->errorCode === 'dependency_cycle', 'MySQL refuses a loop'); }
    todo_floor_save($v8, 'health', 2);
    $ranked = todo_ranking($v8, $state, new DateTimeImmutable('2027-01-01T12:00:00Z'));
    check(array_column($ranked['tasks'], 'band') === ['at_risk', 'at_risk'] && $ranked['minimums'] === ['health' => ['minimum' => 2, 'done' => 0]], 'MySQL ranks from the saved plan');

    require_once dirname(__DIR__) . '/lib/assistant_conversations.php';
    $chat = conversation_record($v8, null, str_repeat('a', 64), [['role' => 'user', 'content' => str_repeat('é', 2000)], ['role' => 'assistant', 'content' => str_repeat('😀', 4000), 'handoffs' => [['id' => 'a', 'title' => 'Café']]]]);
    $saved = conversation_read($v8, $chat);
    check(mb_strlen($saved['title']) === 80 && mb_strlen($saved['messages'][1]['content']) === 4000 && $saved['messages'][1]['handoffs'][0]['title'] === 'Café', 'MySQL stores the longest messages whole');
    conversation_delete($v8, $chat);
    check((int) $v8->query('SELECT COUNT(*) FROM chat_messages')->fetchColumn() === 0, 'MySQL deletes a conversation with its messages');

    require_once dirname(__DIR__) . '/lib/todo_playbooks.php';
    playbook_save($v8, ['discipline' => 'Tax', 'expert_checks' => array_fill(0, 12, str_repeat('é', 300)), 'look_up' => array_fill(0, 12, str_repeat('😀', 300))]);
    check(playbook_save($v8, ['discipline' => 'tax', 'expert_checks' => ['Credits']])['version'] === 2 && count(playbooks_list($v8)) === 1 + count(PLAYBOOK_NOTES), 'MySQL keeps one playbook per discipline');

    require_once dirname(__DIR__) . '/lib/planner_ai.php';
    ai_reserve($v8, '2027-01', 600, ['feature:chat' => null, 'provider:x' => 1000]);
    try { ai_reserve($v8, '2027-01', 401, ['feature:chat' => null, 'provider:x' => 1000]); throw new LogicException('Limit passed'); }
    catch (ApiException $error) { check($error->errorCode === 'ai_limit', 'MySQL keeps the monthly limit'); }
    check((int) $v8->query("SELECT spent_micros FROM ai_spending WHERE scope = 'feature:chat'")->fetchColumn() === 600, 'MySQL books nothing when one of two limits refuses');
    ai_settle($v8, '2027-01', 600, 0, ['feature:chat', 'provider:x']);
    ai_reserve($v8, '2027-01', 1000, ['feature:chat' => null, 'provider:x' => 1000]);
    check((int) $v8->query('SELECT SUM(spent_micros) FROM ai_spending')->fetchColumn() === 2000, 'MySQL replaces a booking with the real cost');

    $db->exec('INSERT INTO schema_migrations (version) VALUES (99)');
    try { life_os_migrate($db); throw new LogicException('Future schema accepted'); }
    catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'newer'), 'Future schemas rejected'); }
    echo "Passed $checks MySQL migration checks\n";
} finally {
    foreach ($databases as $name) $server->exec('DROP DATABASE `' . $name . '`');
    unlink($fixture . '/db.php'); unlink($fixture . '/config.php'); rmdir($fixture);
}
