<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_plans.php';
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/habits.php';
require_once __DIR__ . '/goals.php';

/**
 * Short summaries of the user's records, for weighing a plan against money, time and goals.
 * Never notes, email, single expenses, descriptions or anything secret.
 */
const PLANNER_RECORDS = ['budget', 'schedule', 'goals', 'habits'];
const PLANNER_SCHEDULE_DAYS = 28;
const PLANNER_RECORD_ROWS = 30;

function planner_records(PDO $db, StateStore $store, mixed $kind, ?DateTimeImmutable $now = null): array
{
    return life_os_with_workspace_dates($store, static fn () => match (api_enum($kind, 'kind', PLANNER_RECORDS)) {
        'budget' => planner_budget($store),
        'schedule' => planner_schedule($db, $store, api_today($now)),
        'goals' => ['goals' => planner_goals($db, $store)],
        'habits' => ['habits' => array_slice(array_column(habits_active($db), 'name'), 0, PLANNER_RECORD_ROWS)],
    });
}

/** What is left per category that has a limit. */
function planner_budget(StateStore $store): array
{
    $summary = finance_summary($store);
    $period = finance_periods($store)[$summary['active_period']];
    $spent = [];
    foreach ($period['expenses'] ?? [] as $expense) $spent[$expense['categoryId'] ?? ''] = ($spent[$expense['categoryId'] ?? ''] ?? 0) + ($expense['amount'] ?? 0);
    $categories = [];
    foreach ($summary['categories'] as $category) {
        if (($category['unlimited'] ?? false) === true) continue;
        $used = $spent[$category['id']] ?? 0;
        $categories[] = ['category' => (string) $category['label'], 'limit' => $category['target'], 'left' => round($category['target'] - $used, 2)];
    }
    return ['currency' => $store->raw('edi_currency_v1') ?: LIFE_OS_CURRENCY, 'left_of_income' => round($summary['balance'], 2), 'categories' => array_slice($categories, 0, PLANNER_RECORD_ROWS)];
}

/** Open todos and goals with a date in the next weeks, and what is overdue. */
function planner_schedule(PDO $db, StateStore $store, string $today): array
{
    $rows = [];
    $add = static function (string $kind, array $item, mixed $date) use (&$rows, $today): void {
        $days = is_string($date) ? todo_days_between($today, $date) : null;
        if ($days !== null && $days <= PLANNER_SCHEDULE_DAYS && ($item['done'] ?? false) !== true) $rows[] = ['kind' => $kind, 'title' => mb_substr((string) ($item['title'] ?? ''), 0, 200), 'date' => $date];
    };
    foreach (todo_documents($store) as $task) $add('todo', $task, $task['due'] ?? null);
    foreach (planner_goals($db, $store) as $goal) $add('goal', $goal, $goal['deadline']);
    usort($rows, static fn ($a, $b) => strcmp($a['date'], $b['date']));
    return ['today' => $today, 'due' => array_slice($rows, 0, PLANNER_RECORD_ROWS)];
}

function planner_goals(PDO $db, StateStore $store): array
{
    $open = array_filter($store->get(GOALS_KEY, ['goals' => []])['goals'] ?? [], static fn ($goal) => goals_status($goal, $db) === 'active');
    return array_map(static fn ($goal) => ['title' => mb_substr((string) ($goal['title'] ?? ''), 0, 200), 'deadline' => $goal['deadline'] ?? null], array_slice(array_values($open), 0, PLANNER_RECORD_ROWS));
}
