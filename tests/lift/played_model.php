<?php

// Plays an OpenAI-compatible model inside the throwaway app, so chat is tested without a key, a cost or real data.
header('Content-Type: application/json');
if (str_ends_with($_SERVER['REQUEST_URI'], '/models')) exit(json_encode(['data' => [['id' => 'played']]]));

$messages = json_decode(file_get_contents('php://input'), true)['messages'];
$users = array_values(array_filter($messages, static fn ($message) => $message['role'] === 'user'));
$asked = json_encode(end($users)['content']);
$last = end($messages);
$call = static fn (string $name, array $arguments) => ['content' => null, 'tool_calls' => [
    ['id' => 'call' . count($messages), 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments)]]]];

if ($last['role'] === 'tool') $reply = ['content' => 'Start with the overdue one, then the passport photos.'];
elseif (str_contains($asked, 'passport')) $reply = $call('propose_changes', ['changes' => [
    ['action' => 'add_task', 'title' => 'Renew passport', 'due' => getenv('LIFT_DUE')],
    ['action' => 'add_subtasks', 'title' => 'Renew passport', 'items' => ['Take photos', 'Find the old passport', 'Fill in the form', 'Book a drop-off']],
    ['action' => 'add_task', 'title' => 'Call the dentist'],
    ['action' => 'plan_todo', 'title' => 'Renew passport'],
]]);
else $reply = $call('rank_todos', []);
echo json_encode(['choices' => [['message' => ['role' => 'assistant'] + $reply]], 'usage' => ['total_tokens' => 50]]);
