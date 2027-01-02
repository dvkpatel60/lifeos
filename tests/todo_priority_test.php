<?php

declare(strict_types=1);

// The ranking formula on its own: no database, clock or settings.
require_once dirname(__DIR__) . '/lib/todo_priority.php';

$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }

const TODAY = '2027-01-01';
$in = static fn (int $days): string => (new DateTimeImmutable(TODAY))->modify("$days days")->format('Y-m-d');
$task = static fn (string $id, array $fields = []): array => ['id' => $id, 'title' => "Title $id"] + $fields;
$rank = static fn (array $tasks, array $blockers = [], array $below = []): array => todo_rank($tasks, $blockers, $below, TODAY);
$order = static fn (array $rows): string => implode(' ', array_column($rows, 'id'));
$find = static fn (array $rows, string $id): array => array_column($rows, null, 'id')[$id];

// The worked example: a tax return.
$tax = ['estimate_minutes' => 240, 'weekly_pace_minutes' => 120, 'lead_days' => 21, 'consequence' => 3];
foreach ([150 => 'dormant', 70 => 'approaching', 42 => 'start_now', 21 => 'at_risk'] as $days => $band) {
    $row = $rank([$task('tax', ['due' => $in($days)] + $tax)])[0];
    check($row['needDays'] === 42 && $row['daysLeft'] === $days && $row['band'] === $band, "Tax return with $days days left is $band");
    check($row['assumed'] === [], 'Nothing is assumed when every input is known');
}
check($rank([$task('tax', ['due' => $in(42)] + $tax)])[0]['reason']['text'] === 'Start now: needs 42 days, 42 left', 'The reason is one plain sentence');

// Every edge between bands, with 42 days needed.
foreach ([-1 => 'overdue', 0 => 'at_risk', 21 => 'at_risk', 22 => 'start_now', 42 => 'start_now', 43 => 'approaching', 84 => 'approaching', 85 => 'dormant'] as $days => $band) {
    check(todo_band($days, 42) === $band, "$days days left is $band");
}
check(todo_band(null, 42) === 'open', 'No date is open');
check(todo_band(1, 3) === 'at_risk' && todo_band(2, 3) === 'start_now', 'Odd day counts are compared without rounding');

// Whole-number arithmetic never adds a day.
check(todo_need_days(240, 0, 120) === 21 && todo_need_days(241, 0, 120) === 22, 'Exact weeks stay exact and any extra work rounds up');
check(todo_need_days(70, 0, 105) === 7 && todo_need_days(0, 0, 120) === 1, 'Thirds do not drift, and every todo needs at least a day');

// Missing and unusable inputs use the documented defaults, and say so.
$bare = $rank([$task('bare', ['due' => $in(3)])])[0];
check($bare['needDays'] === 3 && $bare['band'] === 'start_now', 'No estimate uses the default');
check($bare['reason'] === ['code' => 'due_soon', 'values' => ['left' => 3], 'text' => 'Due in 3 days'], 'A guess is not presented as time needed');
check($bare['assumed'] === array_keys(TODO_DEFAULTS), 'Every assumed input is listed');
$film = $rank([$task('film', ['due' => $in(1), 'consequence' => 0]), $task('passport', ['due' => $in(44), 'lead_days' => 42, 'estimate_minutes' => 90, 'consequence' => 3])]);
check($order($film) === 'passport film' && $find($film, 'film')['band'] === 'start_now' && $find($film, 'film')['reason']['text'] === 'Due tomorrow', 'A guess never says at risk, so a harmless todo cannot pass an important one');
check($order($rank([$task('undated'), $task('table', ['due' => $in(2)])])) === 'table undated', 'A todo due in two days still comes before one without a date');
check($rank([$task('visa', ['due' => $in(10), 'lead_days' => 30])])[0]['band'] === 'at_risk', 'A waiting time is not a guess');
check($rank([$task('now', ['due' => $in(0)])])[0]['reason']['text'] === 'Due today', 'Due today stays at the top');
$zero = $rank([$task('zero', ['due' => $in(3), 'weekly_pace_minutes' => 0, 'estimate_minutes' => 30, 'lead_days' => 0, 'consequence' => 0])])[0];
check($zero['needDays'] === 3 && $zero['assumed'] === ['weekly_pace_minutes'], 'A pace of zero is treated as missing; other zeros are kept');
check($rank([$task('odd', ['due' => '2027-02-31'])])[0]['band'] === 'open', 'An impossible date counts as no date');

// Order.
check($order($rank([$task('someday', ['priority' => 'high']), $task('tax', ['due' => $in(1), 'priority' => 'low'])])) === 'tax someday', 'A low-priority return due tomorrow beats a high-priority todo without a date');
check($order($rank([
    $task('dormant', ['due' => $in(90)]), $task('approaching', ['due' => $in(6)]), $task('open'), $task('start', ['due' => $in(3)]),
    $task('risk', ['due' => $in(1), 'estimate_minutes' => 30]), $task('late', ['due' => $in(-1)]),
])) === 'late risk start open approaching dormant', 'Bands follow the documented order');
check($order($rank([$task('a', ['consequence' => 0]), $task('b', ['consequence' => 3]), $task('c', ['dimension_id' => 'health', 'consequence' => 0])], [], ['health'])) === 'b c a', 'Consequence comes first, then a part of life below its minimum');
check($rank([$task('c', ['dimension_id' => 'health'])], [], ['health'])[0]['reason']['code'] === 'below_minimum', 'The reason names the minimum');
check($order($rank([$task('a', ['due' => $in(3)]), $task('b', ['due' => $in(2)])])) === 'b a', 'Less time left for the work wins');
check($order($rank([$task('a', ['due' => $in(4), 'lead_days' => 3, 'priority' => 'low']), $task('b', ['due' => $in(2), 'priority' => 'high'])])) === 'b a', 'Equal ratios fall back to manual priority');
check($order($rank([$task('a', ['created_at' => 2]), $task('b', ['created_at' => 1])])) === 'b a', 'Older todos come first when all else is equal');
check(array_column($rank([$task('a'), $task('b')]), 'rank') === [1, 2], 'Ranks count from one');

// Todos that wait for each other.
$chain = $rank([$task('file', ['due' => $in(1), 'estimate_minutes' => 30]), $task('collect'), $task('ask'), $task('other', ['priority' => 'high'])], ['file' => ['collect'], 'collect' => ['ask']]);
check($find($chain, 'collect')['band'] === 'at_risk' && $find($chain, 'ask')['band'] === 'at_risk', 'Blockers inherit the band, also through other todos');
check($find($chain, 'ask')['reason']['text'] === 'Do this first. It unblocks: Title collect' && $find($chain, 'ask')['blockedBy'] === [], 'The first blocker says what it unblocks');
check($find($chain, 'file')['blockedBy'] === ['collect'] && $find($chain, 'file')['reason']['text'] === 'Waiting for: Title collect', 'A blocked todo says what it waits for');
check($find($chain, 'other')['rank'] === 4, 'Unrelated todos are not raised');
$late = $rank([$task('dream', ['due' => $in(300)]), $task('first', ['due' => $in(1), 'estimate_minutes' => 30])], ['dream' => ['first']]);
check($find($late, 'first')['band'] === 'at_risk' && $find($late, 'first')['reason']['code'] === 'at_risk', 'A blocker never becomes less urgent');
$loop = $rank([$task('a', ['due' => $in(1), 'estimate_minutes' => 30]), $task('b')], ['a' => ['b'], 'b' => ['a']]);
check(array_column($loop, 'band') === ['at_risk', 'at_risk'], 'A stored loop still ends');
$orphan = $rank([$task('a')], ['a' => ['gone', 'a'], 'gone' => ['a']]);
check($orphan[0]['blockedBy'] === [] && $orphan[0]['band'] === 'open', 'Links to unknown todos or to itself are ignored');
check($find($rank([$task('12', ['due' => $in(1), 'estimate_minutes' => 30]), $task('7')], ['12' => ['7']]), '7')['band'] === 'at_risk', 'Numeric IDs work');

// Opportunity windows.
$window = $rank([$task('sale', ['opportunity_ends_on' => $in(0)])])[0];
check($window['band'] === 'start_now' && $window['reason']['text'] === 'This opportunity ends today', 'A closing window raises a todo to start_now at most');
check($rank([$task('sale', ['opportunity_ends_on' => $in(90)])])[0]['band'] === 'open', 'A distant window does not lower a todo');
check($rank([$task('sale', ['opportunity_ends_on' => $in(-1)])])[0]['band'] === 'open', 'A closed window is ignored');
check($rank([$task('sale', ['due' => $in(1), 'estimate_minutes' => 30, 'opportunity_ends_on' => $in(2)])])[0]['band'] === 'at_risk', 'A real deadline still wins');
check($rank([$task('sale', ['due' => $in(90), 'opportunity_ends_on' => $in(5)])])[0]['band'] === 'approaching', 'A window can raise a dormant todo step by step');

// Reasons read naturally.
$text = static fn (array $fields): string => $rank([$task('a', $fields)])[0]['reason']['text'];
check($text(['due' => $in(0)]) === 'Due today' && $text(['due' => $in(-1)]) === 'Overdue by 1 day' && $text([]) === 'No due date', 'Short reasons');
check($text(['due' => $in(6)]) === 'Coming up: 6 days left' && $text(['due' => $in(7)]) === 'Can wait: 7 days left', 'Later reasons');
// The user's order of the parts of life, in 60 made-up weeks.
mt_srand(7);
$parts = ['spirituality', 'health', 'relationships', 'finance', 'self-growth', 'rest'];
$weeks = $moved = 0;
for ($week = 0; $week < 60; $week++) {
    $todos = [];
    for ($i = 0; $i < 15; $i++) {
        $todos[] = $task("t$i", array_filter(['due' => mt_rand(0, 2) ? $in(mt_rand(-3, 60)) : null, 'consequence' => mt_rand(0, 3), 'estimate_minutes' => mt_rand(10, 600),
            'dimension_id' => mt_rand(0, 4) ? $parts[mt_rand(0, 5)] : null], static fn ($value) => $value !== null));
    }
    $set = $parts;
    shuffle($set);
    $before = todo_rank($todos, [], [], TODAY, $set);
    $place = mt_rand(1, 5);
    $part = $set[$place];
    array_splice($set, $place, 1);
    array_splice($set, $place - 1, 0, [$part]);
    $after = todo_rank($todos, [], [], TODAY, $set);
    $rankOf = array_column($after, 'rank', 'id');
    foreach ($before as $row) if ($row['dimensionId'] === $part) { $weeks += (int) ($rankOf[$row['id']] > $row['rank']); $moved += (int) ($rankOf[$row['id']] < $row['rank']); }
    check(array_column($before, 'band') === array_column($after, 'band'), 'An order never puts a todo above a more urgent one');
}
check($weeks === 0 && $moved > 0, 'Moving a part of life up never lowers its todos');
$bill = $task('bill', ['due' => $in(1), 'estimate_minutes' => 30, 'dimension_id' => 'finance']);
$walk = $task('walk', ['dimension_id' => 'health']);
check($order(todo_rank([$walk, $bill], [], [], TODAY, ['health', 'finance', 'rest', 'self-growth', 'relationships', 'spirituality'])) === 'bill walk', 'A bill due tomorrow stays above the most important part of life');
$save = $task('save', ['dimension_id' => 'finance']);
foreach ([['health', 'walk plain save'], ['finance', 'save plain walk']] as [$first, $expected]) {
    $set = [$first, ...array_values(array_diff($parts, [$first, 'health', 'finance'])), $first === 'health' ? 'finance' : 'health'];
    check($order(todo_rank([$task('plain'), $walk, $save], [], [], TODAY, $set)) === $expected, 'The order decides between equals, and a todo without a part of life stands in the middle');
}
check($order(todo_rank([$walk, $task('tax', ['dimension_id' => 'finance', 'consequence' => 3])], [], [], TODAY, ['health', ...array_diff($parts, ['health'])])) === 'tax walk', 'Serious consequences come before the order');
check($order(todo_rank([$walk, $save], [], ['finance'], TODAY, ['health', ...array_diff($parts, ['health'])])) === 'save walk', 'A neglected part of life comes before the order');

check($rank([]) === [], 'No todos give an empty list');

echo "todo priority checks passed: $checks\n";
