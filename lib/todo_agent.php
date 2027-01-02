<?php

declare(strict_types=1);

require_once __DIR__ . '/agent_tokens.php';
require_once __DIR__ . '/todo_handoff.php';
require_once __DIR__ . '/todo_playbooks.php';

const AGENT_TEXT_LIMIT = 10000;

/**
 * The only API area an agent token reaches. $agent is null for the owner's full-access token.
 *
 * GET  todo-agent                open to-dos, ranked          POST todo-agent              suggest a to-do
 * GET  todo-agent/{id}           one to-do, its plan and log  POST todo-agent/next/claim   claim the next one waiting
 * GET  todo-agent/playbooks      what to check, per discipline  POST todo-agent/playbooks   save one of them
 * GET  todo-agent/planner        whether planning is on     POST todo-agent/planner/ask, /step, /search, /context, /records   use the owner's AI
 * POST todo-agent/{id}/{action}  claim, or with the claim ID: propose, progress, ask, release, finish
 */
function todo_agent_api(PDO $db, StateStore $store, string $method, ?string $id, string $action, array $body, ?array $agent): array
{
    $scope = $method === 'GET' ? 'todos:read' : 'todos:agent';
    if ($agent !== null && !in_array($scope, $agent['scopes'], true)) throw new ApiException(403, 'scope_required', "This agent needs the $scope permission.");
    $name = $agent['name'] ?? 'API';

    if ($id === 'planner') {
        require_once __DIR__ . '/planner_ai.php';
        return [planner_api($db, $method, $action, $body, $agent), 200];
    }

    if ($id === null) {
        api_method(['GET', 'POST'], $method);
        if ($method === 'GET') return [['agent' => ['name' => $name, 'scopes' => $agent['scopes'] ?? AGENT_SCOPES]] + todo_agent_list($db, $store), 200];
        api_fields($body, ['title', 'why']);
        return [handoff_suggest($db, $store, $name, api_text($body['title'] ?? null, 'title', 300, true), api_text($body['why'] ?? '', 'why', 1000)), 201];
    }
    if ($id === 'playbooks' && $action === '') {
        api_method(['GET', 'POST'], $method);
        return [$method === 'GET' ? playbooks_list($db) : playbook_save($db, $body), 200];
    }
    if ($action === '') {
        api_method(['GET'], $method);
        return [handoff_detail($db, $store, $id), 200];
    }
    return [todo_agent_action($db, $store, $method, $id, $action, $body, $name), 200];
}

/** Open to-dos in the order Now shows them. Notes stay out of the list. */
function todo_agent_list(PDO $db, StateStore $store): array
{
    $titles = array_map(static fn ($task) => (string) ($task['title'] ?? ''), todo_documents($store));
    $handoffs = handoff_all($db, $store);
    $ranking = todo_ranking($db, $store);
    return ['today' => $ranking['today'], 'todos' => array_map(static fn ($row) => ['id' => $row['id'], 'title' => $titles[$row['id']] ?? '',
        'handoff' => isset($handoffs[$row['id']]) ? ['state' => $handoffs[$row['id']]['state'], 'purpose' => $handoffs[$row['id']]['purpose']] : null] + $row, $ranking['tasks'])];
}

function todo_agent_action(PDO $db, StateStore $store, string $method, string $id, string $action, array $body, string $agent): ?array
{
    $fields = ['claim' => [], 'propose' => ['plan'], 'progress' => ['note', 'lease_minutes'], 'ask' => ['question', 'suggested_answer'], 'release' => ['note'], 'finish' => ['report']];
    if (!isset($fields[$action]) || ($id === 'next' && $action !== 'claim')) throw new ApiException(404, 'not_found', 'API route not found.');
    api_method(['POST'], $method);
    if ($action === 'claim') {
        api_fields($body, $id === 'next' ? ['lease_minutes', 'purpose'] : ['lease_minutes']);
        if ($id !== 'next') return handoff_claim($db, $store, $id, $agent, $body['lease_minutes'] ?? null);
        $purpose = isset($body['purpose']) ? api_enum($body['purpose'], 'purpose', HANDOFF_PURPOSES) : null;
        return handoff_claim_next($db, $store, $agent, $purpose, $body['lease_minutes'] ?? null);
    }
    api_fields($body, ['claim_id', ...$fields[$action]]);
    $claim = api_text($body['claim_id'] ?? null, 'claim_id', 36, true);
    $text = static fn (string $field, int $limit = AGENT_TEXT_LIMIT, bool $required = true) => api_text($body[$field] ?? ($required ? null : ''), $field, $limit, $required);
    return match ($action) {
        'propose' => handoff_propose($db, $store, $id, $claim, is_array($body['plan'] ?? null) ? $body['plan'] : throw new ApiException(422, 'validation_error', 'plan must be an object.')),
        'progress' => handoff_progress($db, $store, $id, $claim, $text('note'), $body['lease_minutes'] ?? null),
        'ask' => handoff_ask($db, $store, $id, $claim, $text('question', 1000), $text('suggested_answer', 500)),
        'release' => handoff_release($db, $store, $id, $claim, $text('note', AGENT_TEXT_LIMIT, false)),
        'finish' => handoff_finish($db, $store, $id, $claim, $text('report')),
    };
}
