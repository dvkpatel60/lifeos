<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_plans.php';

const PLAYBOOK_LIMIT = 100;
const PLAYBOOK_FIELDS = ['expert_checks', 'look_up', 'source_standard'];
const PLAYBOOK_NOTE_LENGTH = 2000;
/** Starting points the user can rewrite or empty. Plain notes, so that a new kind of todo needs no code. */
const PLAYBOOK_NOTES = [
    'shopping' => "Ask for size, style and who it is for, and for the budget, when nobody said it.\nRecommend one choice per item: the lowest total price that still fits.\nCheck returns and delivery time when there is a date.",
    'travel' => "Ask for the dates and the budget when they are missing.\nCheck passport, visa and insurance before anything is booked.\nCompare total cost, with bags and the way to the airport.",
    'health' => "Use official or clinical sources. Leave diagnosis and medication to a professional.\nPrefer a small habit that survives a busy week.",
];

/** What to check per kind of to-do, such as "tax": the user's own notes, and what the planner learned. Never about one to-do. */
function playbooks_list(PDO $db): array
{
    $saved = array_column(array_map('playbook_row', todo_select($db, 'SELECT discipline, content, version, last_used_at FROM playbooks WHERE user_id = ? ORDER BY discipline LIMIT ' . PLAYBOOK_LIMIT)), null, 'discipline');
    foreach (PLAYBOOK_NOTES as $discipline => $note) $saved[$discipline] ??= ['discipline' => $discipline, 'expert_checks' => [], 'look_up' => [], 'source_standard' => '', 'note' => $note, 'version' => 0, 'last_used_at' => null];
    ksort($saved);
    return array_values($saved);
}

function playbook_row(array $row): array
{
    $row = todo_integers($row, ['version', 'last_used_at']);
    return ['discipline' => $row['discipline']] + json_decode($row['content'], true, 8, JSON_THROW_ON_ERROR) + ['note' => PLAYBOOK_NOTES[$row['discipline']] ?? '', 'version' => $row['version'], 'last_used_at' => $row['last_used_at']];
}

/** Saves what the planner knows now and marks it as used. The user's note is not the planner's to change. */
function playbook_save(PDO $db, array $body, ?int $now = null): array
{
    api_fields($body, ['discipline', ...PLAYBOOK_FIELDS]);
    $discipline = mb_strtolower(api_text($body['discipline'] ?? null, 'discipline', 60, true), 'UTF-8');
    $texts = static fn (string $field) => array_map(static fn ($item) => api_text($item, $field, 300, true), api_list($body[$field] ?? [], $field, 12));
    $learned = ['expert_checks' => $texts('expert_checks'), 'look_up' => $texts('look_up'), 'source_standard' => api_text($body['source_standard'] ?? '', 'source_standard', 300)];
    return playbook_write($db, $discipline, $learned, $now ?? api_now());
}

/** The user's own words on how to handle one kind of to-do. An empty note is kept, so that a starting point stays gone. */
function playbook_note_save(PDO $db, mixed $discipline, mixed $note, ?int $now = null): array
{
    $discipline = mb_strtolower(api_text($discipline, 'discipline', 60, true), 'UTF-8');
    playbook_write($db, $discipline, ['note' => api_text($note, 'note', PLAYBOOK_NOTE_LENGTH)], $now ?? api_now());
    return playbooks_list($db);
}

/** Replaces some fields and keeps the others. The version only rises when something changed. */
function playbook_write(PDO $db, string $discipline, array $fields, int $now): array
{
    todo_transaction($db, static function () use ($db, $discipline, $fields, $now): void {
        $current = todo_select($db, 'SELECT content, version FROM playbooks WHERE user_id = ? AND discipline = ?', [$discipline])[0] ?? null;
        if (!$current && (int) todo_select($db, 'SELECT COUNT(*) AS total FROM playbooks WHERE user_id = ?')[0]['total'] >= PLAYBOOK_LIMIT) {
            throw new ApiException(409, 'too_many_playbooks', 'There is no room for another playbook.');
        }
        $before = $current ? json_decode($current['content'], true, 8, JSON_THROW_ON_ERROR) : [];
        $content = json_encode($fields + $before + ['expert_checks' => [], 'look_up' => [], 'source_standard' => ''], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $version = $current ? (int) $current['version'] + (json_decode($content, true) == $before ? 0 : 1) : 1;
        todo_write_row($db, 'playbooks', ['discipline' => $discipline, 'content' => $content, 'version' => $version, 'last_used_at' => $now]);
    });
    return playbook_row(todo_select($db, 'SELECT discipline, content, version, last_used_at FROM playbooks WHERE user_id = ? AND discipline = ?', [$discipline])[0]);
}
