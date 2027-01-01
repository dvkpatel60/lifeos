<?php

declare(strict_types=1);

// Explicit localhost-only disposable database and app copy. Never loads config.php.
// php tests/mysql_fixture.php 3308       creates it
// php tests/mysql_fixture.php --remove   removes the one created last
$password = getenv('LIFEOS_TEST_DB_PASSWORD') ?: '';
$contextFile = dirname(__DIR__) . '/.secrets/api-test-context.json';
if (($argv[1] ?? '') === '--remove') {
    if (!is_file($contextFile)) exit(0);
    $context = json_decode(file_get_contents($contextFile), true, 64, JSON_THROW_ON_ERROR);
    $directory = $context['directory'];
    if (!preg_match('/^lifeos_api_test_[a-f0-9]{12}$/D', $context['database']) || basename($directory) !== $context['database'] || realpath(dirname($directory)) !== realpath(sys_get_temp_dir())) throw new RuntimeException('Only a disposable fixture can be removed.');
    (new PDO('mysql:host=127.0.0.1;port=' . (int) $context['port'], 'root', $password))->exec('DROP DATABASE IF EXISTS `' . $context['database'] . '`');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($directory);
    unlink($contextFile);
    exit(0);
}
$port = (int) ($argv[1] ?? 3308);
if ($port < 1024 || $port > 65535) throw new RuntimeException('Use a dedicated local test port.');
$root = dirname(__DIR__);
$database = 'lifeos_api_test_' . bin2hex(random_bytes(6));
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $database;
mkdir($directory);
$copyAll = function (string $source, string $destination, array $skip = []) use (&$copyAll): void {
    if (is_dir($source)) {
        if (!is_dir($destination)) mkdir($destination);
        foreach (scandir($source) as $name) if ($name !== '.' && $name !== '..' && !in_array($name, $skip, true)) $copyAll($source . '/' . $name, $destination . '/' . $name, $skip);
    } else copy($source, $destination);
};
$copy = fn (string $source, string $destination) => $copyAll($source, $destination, ['storage', 'vendor', '.env']);
foreach (['public_html', 'laravel', 'lib', 'db.php'] as $file) $copy($root . '/' . $file, $directory . '/' . $file);
// Laravel needs its packages and writable storage, but never the developer's own storage.
if (is_dir($root . '/laravel/vendor')) $copyAll($root . '/laravel/vendor', $directory . '/laravel/vendor');
foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views'] as $folder) {
    if (!is_dir($directory . '/laravel/' . $folder)) mkdir($directory . '/laravel/' . $folder, 0700, true);
}
$token = bin2hex(random_bytes(32));
$config = ['db_host' => '127.0.0.1', 'db_port' => $port, 'db_name' => $database, 'db_user' => 'root', 'db_password' => $password, 'username' => 'api-fixture', 'password' => 'fixture-only-password', 'api_token' => $token, 'api_allow_secret_notes' => false];
file_put_contents($directory . '/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
$server = new PDO('mysql:host=127.0.0.1;port=' . $port, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4');
require $directory . '/db.php';
$db = life_os_db();
// This disposable fixture has its own controlled habits, independent of defaults.
$db->exec('DELETE FROM habit_logs');
$db->exec('DELETE FROM habits');
$db->exec('DELETE FROM categories');
require_once $directory . '/lib/state_store.php';
$store = new StateStore($db);
$store->mutate(['kanban_boards_v1' => []], function (array &$docs) { $docs['kanban_boards_v1'] = ['activeBoardId' => 'fixture-board', 'boards' => [['id' => 'fixture-board', 'name' => 'Fixture', 'columns' => [['id' => 'todo', 'name' => 'To Do', 'cards' => []], ['id' => 'progress', 'name' => 'In Progress', 'cards' => []], ['id' => 'review', 'name' => 'Review', 'cards' => []], ['id' => 'done', 'name' => 'Done', 'cards' => []]]]]]; });
$db->exec("INSERT INTO categories(name, created_at) VALUES ('Learning', '2026-01-01')");
$db->exec("INSERT INTO habits(id, name, category, color, icon, created_at) VALUES (1, 'Reading', 'Learning', '#00ffaa', '✓', '2026-01-01')");
// Include a sentinel secret note to exercise actual HTTP filtering.
$store->mutate(['edi_notes_v1' => []], function (array &$docs) { $docs['edi_notes_v1'] = ['notes' => [['id' => 'secret-sentinel', 'title' => 'Hidden', 'body' => 'NEVER_EXPOSE_SENTINEL', 'secret' => true, 'updated' => 1]], 'connections' => []]; });
$context = ['directory' => $directory, 'database' => $database, 'port' => $port, 'token' => $token];
if (!is_dir($root . '/.secrets')) mkdir($root . '/.secrets');
file_put_contents($contextFile, json_encode($context));
echo 'Disposable app: ' . $directory . "\nDatabase: " . $database . "\n";
