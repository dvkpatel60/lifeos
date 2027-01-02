<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_handoff.php';
require_once __DIR__ . '/ai_usage.php';

/**
 * What the user wrote about their own situation, per part of life. Only the planner reads it, one part at a time:
 * the part the to-do belongs to. Lines marked private never leave LifeOS.
 */
const ABOUT_KEY = 'about_you';
const ABOUT_LINES = 12;
const ABOUT_LINE_LENGTH = 400;
const ABOUT_BETTER_LENGTH = 200;
const ABOUT_EMPTY = ['better' => '', 'lines' => []];

/** @return array<string,array{better:string,lines:list<array{text:string,private:bool}>}> */
function about_read(StateStore $store): array
{
    $saved = $store->get(ABOUT_KEY, []);
    return array_combine(TODO_DIMENSIONS, array_map(static fn ($id) => ($saved[$id] ?? []) + ABOUT_EMPTY, TODO_DIMENSIONS));
}

function about_dimension(mixed $value): string
{
    return api_enum($value, 'dimension_id', TODO_DIMENSIONS);
}

/** Replaces what is saved about one part of life. */
function about_save(PDO $db, StateStore $store, array $body): array
{
    $dimension = about_dimension($body['dimension_id'] ?? null);
    $lines = [];
    foreach (api_list($body['lines'] ?? null, 'lines', ABOUT_LINES) as $line) {
        if (!is_array($line) || !is_bool($line['private'] ?? null)) throw new ApiException(422, 'validation_error', 'Each line needs text, and private as true or false.');
        $lines[] = ['text' => api_text($line['text'] ?? null, 'text', ABOUT_LINE_LENGTH, true), 'private' => $line['private']];
    }
    $about = [$dimension => ['better' => api_text($body['better'] ?? '', 'better', ABOUT_BETTER_LENGTH), 'lines' => $lines]] + about_read($store);
    ai_document_save($db, ABOUT_KEY, $about);
    return about_read($store);
}

/** Keeps an answer the user gave while a to-do was planned, so that it is not asked again. */
function about_remember(PDO $db, StateStore $store, string $todo, mixed $value): array
{
    handoff_todo($store, $todo);
    $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', api_text($value, 'text', 4000, true))), 0, ABOUT_LINE_LENGTH);
    $dimension = todo_plan_read($db, $store, $todo)['dimension_id'] ?? throw new ApiException(409, 'no_dimension', 'This to-do has no part of life yet.');
    ['better' => $better, 'lines' => $lines] = about_read($store)[$dimension];
    if (in_array($text, array_column($lines, 'text'), true)) return about_read($store);
    if (count($lines) >= ABOUT_LINES) throw new ApiException(409, 'too_many_lines', 'This part of life is full. Remove a line in Settings, Priorities.');
    return about_save($db, $store, ['dimension_id' => $dimension, 'better' => $better, 'lines' => [...$lines, ['text' => $text, 'private' => false]]]);
}

/** What the planner may know for one to-do: the open lines of its part of life, and how the week looks. */
function about_context(PDO $db, StateStore $store, string $todo, mixed $dimension, ?DateTimeImmutable $now = null): array
{
    handoff_todo($store, $todo);
    $dimension = about_dimension($dimension);
    ['better' => $better, 'lines' => $lines] = about_read($store)[$dimension];
    return life_os_with_workspace_dates($store, static function () use ($db, $store, $todo, $dimension, $better, $lines, $now): array {
        $inputs = todo_ranking_inputs($db, $store, $now);
        $due = array_filter($inputs['open'], static fn ($task) => (string) $task['id'] !== $todo && ($left = todo_days_between($inputs['today'], (string) ($task['due'] ?? ''))) !== null && $left <= 7);
        $goalId = $inputs['plans'][$todo]['goal_id'] ?? null;
        $goal = null;
        foreach ($store->get('edi_goals_v1', ['goals' => []])['goals'] ?? [] as $item) if ($goalId !== null && (string) ($item['id'] ?? '') === $goalId) $goal = (string) ($item['title'] ?? '');
        $place = array_search($dimension, $inputs['order'], true);
        return ['situation' => array_values(array_column(array_filter($lines, static fn ($line) => !$line['private']), 'text')), 'better_means' => $better, 'goal' => $goal,
            'importance' => $place === false ? null : $place + 1, 'neglected' => in_array($dimension, $inputs['below'], true),
            'other_todos_due_this_week' => count($due), 'minutes_they_need' => array_sum(array_map(static fn ($task) => $task['estimate_minutes'] ?? TODO_DEFAULTS['estimate_minutes'], $due))];
    });
}
