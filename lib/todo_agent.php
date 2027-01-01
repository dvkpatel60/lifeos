<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_plans.php';

/** The only API area an agent token reaches. $agent is null for the owner's full-access token. */
function todo_agent_api(PDO $db, StateStore $store, string $method, ?string $id, string $action, ?array $agent): array
{
    $scope = $method === 'GET' ? 'todos:read' : 'todos:agent';
    if ($agent !== null && !in_array($scope, $agent['scopes'], true)) throw new ApiException(403, 'scope_required', "This agent needs the $scope permission.");
    if ($id !== null || $action !== '') throw new ApiException(404, 'not_found', 'API route not found.');
    api_method(['GET'], $method);
    return todo_agent_list($db, $store);
}

/** Open todos in the order Now shows them. Notes stay out of the list. */
function todo_agent_list(PDO $db, StateStore $store): array
{
    $titles = array_map(static fn ($task) => (string) ($task['title'] ?? ''), todo_documents($store));
    $ranking = todo_ranking($db, $store);
    return ['today' => $ranking['today'], 'todos' => array_map(static fn ($row) => ['id' => $row['id'], 'title' => $titles[$row['id']] ?? ''] + $row, $ranking['tasks'])];
}
