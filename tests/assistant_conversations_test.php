<?php

declare(strict_types=1);

// Saved chats on in-memory SQLite: one account's conversations, what the model sees of them, and deletion.
require_once dirname(__DIR__) . '/lib/assistant_conversations.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE chat_conversations (user_id INTEGER, id TEXT, title TEXT, created_at INTEGER, updated_at INTEGER, PRIMARY KEY (user_id, id))');
$db->exec('CREATE TABLE chat_messages (id INTEGER PRIMARY KEY, user_id INTEGER, conversation_id TEXT, role TEXT, content TEXT, partial INTEGER, handoffs TEXT, model_key TEXT, created_at INTEGER)');
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function missing(callable $run, string $label): void { try { $run(); } catch (ApiException $error) { check($error->status === 404, $label); return; } throw new RuntimeException('FAIL: ' . $label); }
$as = static function (int $user): void { $GLOBALS['life_os_request_user_id'] = $user; };
$say = static fn (string $text, string $reply) => [['role' => 'user', 'content' => $text], ['role' => 'assistant', 'content' => $reply]];

$as(1);
$first = conversation_record($db, null, 'model-a', $say("  Plan   my\nweek ", 'Sure.'), 100);
$second = conversation_record($db, null, 'model-a', $say('Taxes', 'Due in April.'), 200);
check(array_column(conversations_list($db), 'title') === ['Taxes', 'Plan my week'], 'Newest first, titled by the first message');
check(conversation_record($db, $first, 'model-b', [['role' => 'assistant', 'content' => 'Queued.', 'partial' => true, 'handoffs' => [['id' => 't', 'title' => 'Tax']]]], 300) === $first, 'A reply joins its conversation');
check(array_column(conversations_list($db), 'id') === [$first, $second], 'The conversation used last comes first');
$messages = conversation_read($db, $first)['messages'];
check(array_column($messages, 'role') === ['user', 'assistant', 'assistant'] && $messages[2]['partial'] === true && $messages[2]['handoffs'] === [['id' => 't', 'title' => 'Tax']], 'Messages come back in order');

// A provider only gets what it has already seen, and not everything.
check(array_column(conversation_history($db, $first, 'model-a'), 'text') === ["  Plan   my\nweek ", 'Sure.'], 'The other model\'s message is left out');
for ($i = 0; $i < 10; $i++) conversation_record($db, $second, 'model-a', [['role' => 'user', 'content' => $i . str_repeat('é', 1500)]], 400);
$history = conversation_history($db, $second, 'model-a');
check(count($history) === CONVERSATION_HISTORY_MESSAGES && $history[0]['text'][0] === '2' && mb_strlen($history[0]['text']) === CONVERSATION_HISTORY_LENGTH, 'History is limited to the last messages');

// Another account has no access by ID.
$as(2);
check(conversations_list($db) === [] && conversation_history($db, $first, 'model-a') === [], 'Another account sees nothing');
missing(fn () => conversation_read($db, $first), 'Another account cannot read it');
check(conversation_record($db, $first, 'model-a', $say('x', 'y')) === null, 'Another account cannot write to it');
conversation_delete($db, $first);
$as(1);
check(count(conversation_read($db, $first)['messages']) === 3, 'Another account cannot delete it');

conversation_delete($db, $first);
missing(fn () => conversation_read($db, $first), 'A deleted conversation is gone');
check((int) $db->query("SELECT COUNT(*) FROM chat_messages WHERE conversation_id = '$first'")->fetchColumn() === 0, 'Its messages are gone too');
check(conversation_record($db, $first, 'model-a', $say('late', 'reply')) === null && count(conversations_list($db)) === 1, 'A late reply does not bring it back');

echo "Passed $checks conversation checks\n";
