<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_plans.php';
require_once __DIR__ . '/ai_usage.php';

/**
 * What matters most to the user, as an order of the parts of life instead of weights. It decides between todos that are
 * equally urgent and important (todo_compare), so a deadline never loses to it. The order changes only when the user saves it.
 */
const DIMENSION_TOP = 3;
const DIMENSION_PAIRS = 10;
/** Below this, agreement would be chance. */
const DIMENSION_MIN_PAIRS = 4;
/** Only the start of a long list, and no todo in every question. */
const DIMENSION_PAIR_TODOS = 30;
const DIMENSION_TODO_REPEATS = 2;
/** A different order has to do clearly better than the current one. */
const DIMENSION_BETTER_BY = 2;

/** @return list<string> every part of life, most important first, or an empty list to treat them alike */
function dimension_order_check(mixed $value): array
{
    if ($value === null || $value === []) return [];
    $order = api_list($value, 'order', count(TODO_DIMENSIONS));
    $sorted = $order;
    $known = TODO_DIMENSIONS;
    sort($sorted);
    sort($known);
    if ($sorted !== $known) throw new ApiException(422, 'validation_error', 'order must name every part of life once.');
    return $order;
}

function dimension_order_save(PDO $db, StateStore $store, mixed $value): array
{
    ai_document_save($db, TODO_ORDER_KEY, dimension_order_check($value));
    return dimension_order_view($db, $store);
}

function dimension_order_view(PDO $db, StateStore $store, ?DateTimeImmutable $now = null): array
{
    return ['order' => todo_dimension_order($store), 'pairs' => dimension_pairs($db, $store, $now)];
}

/** The first todos of Do next as they are, and as they would be with another order. */
function dimension_order_preview(PDO $db, StateStore $store, mixed $value, ?DateTimeImmutable $now = null): array
{
    $titles = todo_documents($store);
    $top = static function (?array $order) use ($db, $store, $now, $titles): array {
        $ready = array_filter(todo_ranking($db, $store, $now, $order)['tasks'], static fn ($row) => $row['band'] !== 'dormant' && !$row['blockedBy']);
        return array_map(static fn ($row) => ['id' => $row['id'], 'title' => dimension_title($titles[$row['id']] ?? [])], array_slice(array_values($ready), 0, DIMENSION_TOP));
    };
    return ['before' => $top(null), 'after' => $top(dimension_order_check($value))];
}

function dimension_title(array $task): string
{
    return is_string($task['title'] ?? null) ? $task['title'] : '';
}

/** Ranked rows of the todos that can be started, most urgent first. */
function dimension_rows(PDO $db, StateStore $store, ?DateTimeImmutable $now): array
{
    return life_os_with_workspace_dates($store, function () use ($db, $store, $now): array {
        $inputs = todo_ranking_inputs($db, $store, $now);
        [$rows, $blockers] = todo_ranked_rows($inputs['open'], $inputs['blockers'], $inputs['below'], $inputs['today'], $inputs['order']);
        return array_filter($rows, static fn ($row) => empty($blockers[$row['id']]));
    });
}

/** True when the order of the parts of life decides between these two. */
function dimension_decides(array $a, array $b): bool
{
    return $a['band'] === $b['band'] && $a['consequence'] === $b['consequence'] && $a['belowMinimum'] === $b['belowMinimum']
        && $a['dimensionId'] !== null && $b['dimensionId'] !== null && $a['dimensionId'] !== $b['dimensionId'];
}

/**
 * Pairs of open todos to ask "which first?" about, or none while there are too few. The two are listed by ID,
 * so the question does not give away what Do next says.
 *
 * @return list<list<array{id:string,title:string}>>
 */
function dimension_pairs(PDO $db, StateStore $store, ?DateTimeImmutable $now = null): array
{
    $rows = array_slice(array_values(dimension_rows($db, $store, $now)), 0, DIMENSION_PAIR_TODOS);
    $decided = $others = [];
    foreach ($rows as $index => $a) {
        foreach (array_slice($rows, $index + 1) as $b) {
            if (dimension_decides($a, $b)) $decided[] = [$a, $b];
            else $others[] = [$a, $b];
        }
    }
    $uses = $pairs = [];
    foreach ([...$decided, ...$others] as [$a, $b]) {
        if (count($pairs) === DIMENSION_PAIRS) break;
        if (max($uses[$a['id']] ?? 0, $uses[$b['id']] ?? 0) >= DIMENSION_TODO_REPEATS) continue;
        foreach ([$a, $b] as $row) $uses[$row['id']] = ($uses[$row['id']] ?? 0) + 1;
        $pair = [['id' => $a['id'], 'title' => $a['title']], ['id' => $b['id'], 'title' => $b['title']]];
        usort($pair, static fn ($x, $y) => strcmp($x['id'], $y['id']));
        $pairs[] = $pair;
    }
    return count($pairs) < DIMENSION_MIN_PAIRS || !$decided ? [] : $pairs;
}

/**
 * How often Do next agrees with the user's choices, and another order when that would agree clearly more often.
 *
 * @return array{agreed:int,total:int,order:?list<string>,better:?int}
 */
function dimension_check(PDO $db, StateStore $store, mixed $choices, ?DateTimeImmutable $now = null): array
{
    $rows = array_column(dimension_rows($db, $store, $now), null, 'id');
    $picked = [];
    foreach (api_list($choices, 'choices', DIMENSION_PAIRS) as $choice) {
        $first = is_array($choice) ? $choice['first'] ?? null : null;
        $second = is_array($choice) ? $choice['second'] ?? null : null;
        if (!is_string($first) || !is_string($second) || $first === $second) throw new ApiException(422, 'validation_error', 'Each choice needs two different to-dos, as first and second.');
        // A todo may have been finished in the meantime.
        if (isset($rows[$first], $rows[$second])) $picked[] = [$rows[$first], $rows[$second]];
    }
    $agreed = static fn (array $order): int => count(array_filter($picked, static fn ($pair) => todo_compare(todo_standing($pair[0], $order), todo_standing($pair[1], $order)) < 0));
    $current = todo_dimension_order($store);
    $now = $agreed($current);
    $best = ['order' => null, 'better' => null];
    $least = 0;
    foreach (dimension_orders($current ?: TODO_DIMENSIONS) as $order) {
        $count = $agreed($order);
        if ($count < $now + DIMENSION_BETTER_BY || $count < ($best['better'] ?? 0)) continue;
        // Among equally good orders, the one that changes the least.
        $moved = dimension_distance($current ?: TODO_DIMENSIONS, $order);
        if ($count === $best['better'] && $moved >= $least) continue;
        $best = ['order' => $order, 'better' => $count];
        $least = $moved;
    }
    return ['agreed' => $now, 'total' => count($picked)] + $best;
}

/** Every possible order: 720 for six parts of life. */
function dimension_orders(array $items): iterable
{
    if (count($items) < 2) {
        yield $items;
        return;
    }
    foreach ($items as $index => $item) {
        $rest = $items;
        array_splice($rest, $index, 1);
        foreach (dimension_orders($rest) as $order) yield [$item, ...$order];
    }
}

/** How many pairs changed places. */
function dimension_distance(array $from, array $to): int
{
    $place = array_flip($to);
    $moved = 0;
    foreach ($from as $index => $item) foreach (array_slice($from, $index + 1) as $later) $moved += (int) ($place[$item] > $place[$later]);
    return $moved;
}
