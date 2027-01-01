<?php

declare(strict_types=1);

// Agents racing for the same to-dos on real MySQL, in the disposable app that mysql_fixture.php created. Run by run-api-integration.sh.
$worker = isset($argv[1]);
$directory = $argv[1] ?? json_decode(file_get_contents(dirname(__DIR__) . '/.secrets/api-test-context.json'), true, 64, JSON_THROW_ON_ERROR)['directory'];
if (!preg_match('/^lifeos_api_test_[a-f0-9]{12}$/D', basename($directory)) || realpath(dirname($directory)) !== realpath(sys_get_temp_dir())) throw new RuntimeException('Only a disposable fixture directory is allowed.');
require $directory . '/db.php';
require_once $directory . '/lib/todo_handoff.php';
$GLOBALS['life_os_request_user_id'] = 1;
$db = life_os_db();
$store = new StateStore($db);

if ($worker) {
    // All workers start at the same moment.
    while (microtime(true) < (float) $argv[2]) usleep(200);
    $claims = [];
    while ($claim = handoff_claim_next($db, $store, 'Worker ' . getmypid())) $claims[$claim['todo']['id']] = $claim['claim_id'];
    echo json_encode($claims ?: new stdClass());
    exit;
}

$before = $store->raw('edi_todos_v1');
$ids = array_map(static fn ($index) => "race-$index", range(1, 12));
$store->mutate(['edi_todos_v1' => ['tasks' => []]], function (array &$documents) use ($ids): void {
    foreach ($ids as $id) $documents['edi_todos_v1']['tasks'][] = ['id' => $id, 'title' => $id, 'done' => false];
});
foreach ($ids as $id) handoff_give($db, $store, $id);

$start = (string) (microtime(true) + 1);
$workers = [];
for ($index = 0; $index < 6; $index++) {
    $process = proc_open([PHP_BINARY, __FILE__, $directory, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $workers[] = [$process, $pipes];
}
$claims = [];
$busy = 0;
foreach ($workers as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException('Worker failed: ' . $output . $errors);
    $won = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
    $busy += $won ? 1 : 0;
    foreach ($won as $id => $claim) $claims[$id][] = $claim;
}
ksort($claims);
sort($ids);
if (array_keys($claims) !== $ids) throw new RuntimeException('Not every to-do was claimed: ' . json_encode(array_keys($claims)));
foreach ($claims as $id => $winners) {
    if (count($winners) !== 1) throw new RuntimeException("$id was claimed by " . count($winners) . ' agents.');
    handoff_progress($db, $store, $id, $winners[0], 'The winner holds the claim');
    handoff_take_back($db, $id);
}
if ($busy < 2) throw new RuntimeException('The workers did not overlap, so this proved nothing.');
// Leave the document as it was for the tests that follow.
$store->mutate(['edi_todos_v1' => ['tasks' => []]], function (array &$documents) use ($before): void {
    $documents['edi_todos_v1'] = $before === null ? ['tasks' => []] : json_decode($before, true, 64, JSON_THROW_ON_ERROR);
});
echo "PASS: 6 agents raced for 12 to-dos and each had one winner ($busy agents won some)\n";
