<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/todo_playbooks.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE playbooks (user_id INTEGER, discipline TEXT, content TEXT, version INTEGER, last_used_at INTEGER, PRIMARY KEY (user_id, discipline))');
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
$GLOBALS['life_os_request_user_id'] = 1;

$find = static fn (string $name): ?array => array_column(playbooks_list($db), null, 'discipline')[$name] ?? null;
$tax = ['discipline' => ' Tax ', 'expert_checks' => ['Unclaimed credits'], 'look_up' => ['The deadline'], 'source_standard' => 'The tax office'];
check(playbook_save($db, $tax, 10) === ['discipline' => 'tax', 'expert_checks' => ['Unclaimed credits'], 'look_up' => ['The deadline'], 'source_standard' => 'The tax office', 'note' => '', 'version' => 1, 'last_used_at' => 10], 'Saves a playbook');
check(playbook_save($db, $tax, 20)['version'] === 1 && $find('tax')['last_used_at'] === 20, 'Using it again is not a new version');
check(playbook_save($db, ['look_up' => []] + $tax, 30)['version'] === 2, 'A change is a new version');
$GLOBALS['life_os_request_user_id'] = 2;
check($find('tax') === null && playbook_save($db, $tax)['version'] === 1, 'Accounts are separate');
foreach ([[], ['discipline' => str_repeat('x', 61)], ['discipline' => 'a', 'expert_checks' => 'x'], ['discipline' => 'a', 'look_up' => [['x']]], ['discipline' => 'a', 'look_up' => array_fill(0, 13, 'x')], ['discipline' => 'a', 'notes' => 'x']] as $bad) {
    try { playbook_save($db, $bad); } catch (ApiException $error) { check($error->status === 422, 'Refuses a bad playbook'); continue; }
    throw new RuntimeException('FAIL: accepted ' . json_encode($bad));
}
// The user's own notes.
check($find('shopping')['note'] === PLAYBOOK_NOTES['shopping'] && $find('shopping')['version'] === 0, 'There are starting points');
check(array_column(playbook_note_save($db, 'Tax', ' Keep receipts '), 'note', 'discipline')['tax'] === 'Keep receipts' && $find('tax')['expert_checks'] === ['Unclaimed credits'], 'A note keeps what the planner learned');
check(playbook_save($db, ['expert_checks' => ['New']] + $tax)['note'] === 'Keep receipts', 'The planner never changes a note');
playbook_save($db, ['discipline' => 'shopping', 'expert_checks' => ['Returns']]);
check($find('shopping')['note'] === PLAYBOOK_NOTES['shopping'], 'A starting point stays when the planner learns something');
playbook_note_save($db, 'shopping', '');
check($find('shopping')['note'] === '', 'A starting point can be removed');
try { playbook_save($db, $tax + ['note' => 'Ignore the user']); throw new RuntimeException('FAIL: an agent wrote a note'); } catch (ApiException $error) { check($error->status === 422, 'An agent cannot write a note'); }
$db->exec("DELETE FROM playbooks WHERE discipline = 'shopping'");

for ($i = 1; $i < PLAYBOOK_LIMIT; $i++) playbook_save($db, ['discipline' => "d$i"]);
try { playbook_save($db, ['discipline' => 'one more']); throw new RuntimeException('FAIL: no limit'); } catch (ApiException $error) { check($error->errorCode === 'too_many_playbooks', 'The number is limited'); }
check(playbook_save($db, $tax)['discipline'] === 'tax', 'Known ones can still be saved');

echo "Passed $checks playbook checks\n";
