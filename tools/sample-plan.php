<?php

declare(strict_types=1);

/**
 * Adds one made-up todo with a proposed plan to account 1, to try the Plan panel without a planner.
 * Development only: tools/ is not part of the app image, so it has to be piped in:
 *
 *   docker compose exec -T app php < tools/sample-plan.php
 */
if (PHP_SAPI !== 'cli') exit(1);
chdir('/var/www/lifeos');
require_once 'db.php';
require_once 'lib/todo_plans.php';

$GLOBALS['life_os_request_user_id'] = 1;
$database = life_os_db();
$store = new StateStore($database);
$id = api_uuid();
$now = api_now();
$store->mutate(['edi_todos_v1' => ['tasks' => []]], function (array &$documents) use ($id, $now): void {
    $documents['edi_todos_v1']['tasks'][] = ['id' => $id, 'title' => 'Sample: renew the library card', 'notes' => '', 'due' => '', 'priority' => 'none',
        'listId' => null, 'done' => false, 'subtasks' => [], 'createdAt' => $now, 'updatedAt' => $now, 'completedAt' => null];
});
todo_plan_save($database, $store, $id, [
    'state' => 'proposed',
    'estimate_minutes' => 45,
    'lead_days' => 7,
    'consequence' => 1,
    'dimension_id' => 'self-growth',
    'proposed_due' => (new DateTimeImmutable('+3 weeks'))->format('Y-m-d'),
    'proposed_due_url' => 'https://example.org/library/renewals',
    'proposed_due_certainty' => 'inferred',
    'steps' => [
        ['action' => 'Find the old card and a proof of address', 'minutes' => 10, 'route' => 'you', 'payoff' => 'Everything is ready before you start the form.',
            'watch_out' => 'The proof of address must be recent.', 'done_when' => 'Both are on your desk.'],
        ['action' => 'Fill in the renewal form', 'minutes' => 15, 'route' => 'app'],
        ['action' => 'Pick up the new card', 'minutes' => 20, 'route' => 'you', 'done_when' => 'The new card works at the desk.'],
    ],
    'sources' => [['url' => 'https://example.org/library/renewals', 'title' => 'Example library: renewals', 'claim' => 'Renewals take about a week.']],
]);
echo "Added a sample todo with a proposed plan. Reload Todo to see it.\n";
