<?php

// Plays an OpenAI-compatible model inside the throwaway app, so chat is tested without a key, a cost or real data.
header('Content-Type: application/json');
if (str_ends_with($_SERVER['REQUEST_URI'], '/models')) exit(json_encode(['data' => [['id' => 'played']]]));

$messages = json_decode(file_get_contents('php://input'), true)['messages'];

// The planner asks for one JSON object at a time; the start of its instructions says which.
$inputs = ['dimension_id' => 'finance', 'consequence' => 3, 'estimate_minutes' => 90, 'lead_days' => 14];
$step = static fn (string $action, int $minutes) => ['action' => $action, 'minutes' => $minutes, 'payoff' => 'One part is done', 'watch_out' => '', 'done_when' => 'It is in the folder', 'route' => 'you'];
$written = ['summary' => 'File on time and keep the proof.', 'steps' => [$step('Collect the slips', 10), $step('Fill in the return', 60), $step('Send it and save the confirmation', 20)]] + $inputs;
$planner = [
    'Decide whether' => ['trivial' => false, 'discipline' => 'tax', 'shopping' => '', 'reason' => 'It has several parts.'] + $inputs,
    'Prepare what' => ['disciplines' => ['Tax'], 'expert_checks' => ['Unclaimed credits'], 'only_user_knows' => [], 'look_up' => ['The filing deadline'], 'searches' => [], 'source_standard' => 'The tax office', 'stakes' => 'A late fee', 'questions' => []],
    'Write a short plan' => $written,
    'Check and improve' => $written,
];
foreach ($planner as $start => $answer) {
    if (str_starts_with($messages[0]['content'], $start)) exit(json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => json_encode($answer)]]], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500]]));
}

// As an agent, it looks at the budget before it hands in the plan.
if (str_starts_with($messages[0]['content'], 'You take a todo off')) {
    $looked = end($messages)['role'] === 'tool';
    $use = ['name' => $looked ? 'propose_plan' : 'read_records', 'arguments' => json_encode($looked ? $written + ['draft' => 'Slips to collect: work, bank, donations.'] : ['kind' => 'budget'])];
    exit(json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c' . count($messages), 'type' => 'function', 'function' => $use]]]]], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500]]));
}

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
