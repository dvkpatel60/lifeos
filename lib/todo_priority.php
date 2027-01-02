<?php

declare(strict_types=1);

/**
 * Ranks todos for the browser and for agents, so both always agree.
 * Pure functions: no database, clock, settings or model calls.
 */

/** Most urgent first. "open" has no due date; "dormant" stays out of the Now view. */
const TODO_BANDS = ['overdue', 'at_risk', 'start_now', 'open', 'approaching', 'dormant'];

/** Starting guesses, kept together for tuning: the largest days-left to days-needed ratio of each band, in percent. */
const TODO_BAND_LIMITS = ['at_risk' => 50, 'start_now' => 100, 'approaching' => 200];

/** Estimates are usually low, so work is planned at 150% of the estimate. */
const TODO_ESTIMATE_PERCENT = 150;

/** Used, and reported as assumed, when a todo has no value of its own. */
const TODO_DEFAULTS = ['estimate_minutes' => 30, 'weekly_pace_minutes' => 120, 'lead_days' => 0, 'consequence' => 1];

const TODO_PRIORITY_WEIGHTS = ['high' => 3, 'medium' => 2, 'low' => 1, 'none' => 0];

/** Whole days from one ISO date to another; null when either is not a real date. */
function todo_days_between(string $from, string $to): ?int
{
    $dates = [];
    foreach ([$from, $to] as $value) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) return null;
        $dates[] = $date;
    }
    return (int) $dates[0]->diff($dates[1])->format('%r%a');
}

/** Integer arithmetic throughout, so rounding never adds a day. */
function todo_need_days(int $estimateMinutes, int $leadDays, int $weeklyPaceMinutes): int
{
    $work = $estimateMinutes * TODO_ESTIMATE_PERCENT * 7;
    $pace = $weeklyPaceMinutes * 100;
    return max(1, $leadDays + intdiv($work + $pace - 1, $pace));
}

function todo_band(?int $daysLeft, int $needDays): string
{
    if ($daysLeft === null) return 'open';
    if ($daysLeft < 0) return 'overdue';
    foreach (TODO_BAND_LIMITS as $band => $percent) {
        if ($daysLeft * 100 <= $needDays * $percent) return $band;
    }
    return 'dormant';
}

function todo_more_urgent(string $band, string $than): bool
{
    return array_search($band, TODO_BANDS, true) < array_search($than, TODO_BANDS, true);
}

/** @return array{0:array<string,int>, 1:list<string>} usable inputs, and the names of those that were assumed */
function todo_inputs(array $task): array
{
    $inputs = [];
    $assumed = [];
    foreach (TODO_DEFAULTS as $field => $default) {
        $value = $task[$field] ?? null;
        // No progress is possible at a pace of zero, so it counts as missing.
        $usable = is_int($value) && $value >= ($field === 'weekly_pace_minutes' ? 1 : 0);
        $inputs[$field] = $usable ? $value : $default;
        if (!$usable) $assumed[] = $field;
    }
    return [$inputs, $assumed];
}

/** One todo on its own, before other todos that wait for it are considered. */
function todo_assess(array $task, string $today, array $belowMinimum): array
{
    [$inputs, $assumed] = todo_inputs($task);
    $need = todo_need_days($inputs['estimate_minutes'], $inputs['lead_days'], $inputs['weekly_pace_minutes']);
    $left = todo_days_between($today, (string) ($task['due'] ?? ''));
    $band = todo_band($left, $need);
    // Without an estimate or a waiting time, the days needed are only a guess: it can say "start now" but never "at risk".
    $guessed = in_array('estimate_minutes', $assumed, true) && $inputs['lead_days'] === 0;
    if ($guessed && $left > 0 && $band === 'at_risk') $band = 'start_now';
    $row = [
        'id' => (string) $task['id'],
        'title' => (string) ($task['title'] ?? ''),
        'band' => $band,
        'daysLeft' => $left,
        'needDays' => $need,
        'assumed' => $assumed,
        'consequence' => $inputs['consequence'],
        'dimensionId' => $task['dimension_id'] ?? null,
        'belowMinimum' => in_array($task['dimension_id'] ?? null, $belowMinimum, true),
        'priority' => TODO_PRIORITY_WEIGHTS[$task['priority'] ?? 'none'] ?? 0,
        'due' => $left === null ? '' : (string) $task['due'],
        'createdAt' => (int) ($task['created_at'] ?? 0),
        'ratio' => $left === null ? null : [$left, $need],
        'via' => $left === 0 ? 'due_today' : ($guessed && $band === 'start_now' ? 'due_soon' : $band),
        'unblocks' => null,
    ];
    // A closing opportunity is a soft deadline: it can say "start now" but never "at risk".
    $window = todo_days_between($today, (string) ($task['opportunity_ends_on'] ?? ''));
    if ($window === null || $window < 0) return $row;
    $windowBand = todo_band($window, $need);
    if (todo_more_urgent($windowBand, 'start_now')) $windowBand = 'start_now';
    if (!todo_more_urgent($windowBand, $band)) return $row;
    return ['band' => $windowBand, 'ratio' => [$window, $need], 'via' => 'window'] + $row;
}

/**
 * A blocker is at least as urgent as anything that waits for it, directly or through other todos.
 * Bands only ever become more urgent, so this ends even if the stored links form a loop.
 */
function todo_inherit_bands(array $rows, array $blockers): array
{
    $queue = array_keys($rows);
    while ($queue) {
        $id = array_shift($queue);
        foreach ($blockers[$id] ?? [] as $blocker) {
            if (!todo_more_urgent($rows[$id]['band'], $rows[$blocker]['band'])) continue;
            $rows[$blocker] = ['band' => $rows[$id]['band'], 'ratio' => $rows[$id]['ratio'], 'via' => 'unblocks', 'unblocks' => $id] + $rows[$blocker];
            $queue[] = $blocker;
        }
    }
    return $rows;
}

/** Ratios are compared as fractions; a todo without a date comes after one with a date. */
function todo_compare_ratio(?array $a, ?array $b): int
{
    if ($a === null || $b === null) return ($a === null) <=> ($b === null);
    return $a[0] * $b[1] <=> $b[0] * $a[1];
}

function todo_compare(array $a, array $b): int
{
    return (array_search($a['band'], TODO_BANDS, true) <=> array_search($b['band'], TODO_BANDS, true))
        ?: ($b['consequence'] <=> $a['consequence'])
        ?: ($b['belowMinimum'] <=> $a['belowMinimum'])
        ?: (($a['standing'] ?? 0) <=> ($b['standing'] ?? 0))
        ?: todo_compare_ratio($a['ratio'], $b['ratio'])
        ?: ($b['priority'] <=> $a['priority'])
        ?: strcmp($a['due'] ?: '9999', $b['due'] ?: '9999')
        ?: ($a['createdAt'] <=> $b['createdAt'])
        ?: strcmp($a['id'], $b['id']);
}

/** One plain reason: a code and values the browser translates, and English text for agents. */
function todo_reason(array $row, array $rows, array $blockedBy): array
{
    $days = static fn (int $count): string => $count === 1 ? '1 day' : "$count days";
    $left = $row['ratio'][0] ?? null;
    $need = $row['needDays'];
    $code = $blockedBy ? 'blocked' : $row['via'];
    if ($code === 'open' && $row['belowMinimum']) $code = 'below_minimum';
    $other = $rows[$blockedBy[0] ?? $row['unblocks'] ?? ''] ?? null;
    [$values, $text] = match ($code) {
        'blocked' => [['id' => $other['id'], 'title' => $other['title']], 'Waiting for: ' . $other['title']],
        'unblocks' => [['id' => $other['id'], 'title' => $other['title']], 'Do this first. It unblocks: ' . $other['title']],
        'overdue' => [['days' => -$left], 'Overdue by ' . $days(-$left)],
        'due_today' => [[], 'Due today'],
        'due_soon' => [['left' => $left], $left === 1 ? 'Due tomorrow' : 'Due in ' . $days($left)],
        'at_risk' => [['need' => $need, 'left' => $left], 'At risk: needs ' . $days($need) . ", $left left"],
        'start_now' => [['need' => $need, 'left' => $left], 'Start now: needs ' . $days($need) . ", $left left"],
        'window' => [['left' => $left], $left === 0 ? 'This opportunity ends today' : 'This opportunity ends in ' . $days($left)],
        'below_minimum' => [['dimension' => $row['dimensionId']], 'Below your weekly minimum for this part of life'],
        'open' => [[], 'No due date'],
        'approaching' => [['left' => $left], 'Coming up: ' . $days($left) . ' left'],
        'dormant' => [['left' => $left], 'Can wait: ' . $days($left) . ' left'],
    };
    return ['code' => $code, 'values' => $values, 'text' => $text];
}

/** Keep only links between two different todos that are both being ranked. */
function todo_known_blockers(array $blockers, array $rows): array
{
    $known = [];
    foreach ($blockers as $id => $list) {
        if (!isset($rows[$id])) continue;
        foreach ($list as $blocker) {
            if (isset($rows[$blocker]) && (string) $blocker !== (string) $id) $known[$id][] = (string) $blocker;
        }
    }
    return $known;
}

/**
 * Where the user puts this part of life, counted in halves. A todo without one stands in the middle: not knowing
 * is no reason to push it down.
 *
 * @param list<string> $order parts of life, most important first; empty when the user set none
 */
function todo_standing(array $row, array $order): array
{
    $place = array_search($row['dimensionId'], $order, true);
    return ['standing' => $place === false ? count($order) - 1 : $place * 2] + $row;
}

/** @return array{0:list<array>,1:array<string,list<string>>} the sorted rows and the links that count */
function todo_ranked_rows(array $tasks, array $blockers, array $belowMinimum, string $today, array $order = []): array
{
    $rows = [];
    foreach ($tasks as $task) $rows[(string) $task['id']] = todo_standing(todo_assess($task, $today, $belowMinimum), $order);
    $known = todo_known_blockers($blockers, $rows);
    $sorted = array_values(todo_inherit_bands($rows, $known));
    usort($sorted, todo_compare(...));
    return [$sorted, $known];
}

/**
 * @param list<array> $tasks open todos: id, title, due, priority, created_at, and any of the plan inputs
 * @param array<string,list<string>> $blockers blocking todo IDs by blocked todo ID; unknown IDs are ignored
 * @param list<string> $belowMinimum dimensions that have not reached their weekly minimum
 * @param list<string> $order parts of life, most important first
 * @return list<array> most urgent first
 */
function todo_rank(array $tasks, array $blockers, array $belowMinimum, string $today, array $order = []): array
{
    [$sorted, $known] = todo_ranked_rows($tasks, $blockers, $belowMinimum, $today, $order);
    $rows = array_combine(array_map(strval(...), array_column($sorted, 'id')), $sorted);
    $ranked = [];
    foreach ($sorted as $index => $row) {
        $blockedBy = $known[$row['id']] ?? [];
        $ranked[] = [
            'id' => $row['id'],
            'rank' => $index + 1,
            'band' => $row['band'],
            'reason' => todo_reason($row, $rows, $blockedBy),
            'blockedBy' => $blockedBy,
            'dimensionId' => $row['dimensionId'],
            'daysLeft' => $row['daysLeft'],
            'needDays' => $row['needDays'],
            'assumed' => $row['assumed'],
        ];
    }
    return $ranked;
}
