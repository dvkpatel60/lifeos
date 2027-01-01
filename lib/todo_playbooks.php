<?php

declare(strict_types=1);

require_once __DIR__ . '/todo_plans.php';

const PLAYBOOK_LIMIT = 100;
const PLAYBOOK_FIELDS = ['expert_checks', 'look_up', 'source_standard'];

/** What the planner learned to check per field of expertise, such as "tax". General knowledge, never about one to-do. */
function playbooks_list(PDO $db): array
{
    return array_map('playbook_row', todo_select($db, 'SELECT discipline, content, version, last_used_at FROM playbooks WHERE user_id = ? ORDER BY discipline LIMIT ' . PLAYBOOK_LIMIT));
}

function playbook_row(array $row): array
{
    $row = todo_integers($row, ['version', 'last_used_at']);
    return ['discipline' => $row['discipline']] + json_decode($row['content'], true, 8, JSON_THROW_ON_ERROR) + ['version' => $row['version'], 'last_used_at' => $row['last_used_at']];
}

/** Saves what is known now and marks it as used. The version only rises when something changed. */
function playbook_save(PDO $db, array $body, ?int $now = null): array
{
    api_fields($body, ['discipline', ...PLAYBOOK_FIELDS]);
    $discipline = mb_strtolower(api_text($body['discipline'] ?? null, 'discipline', 60, true), 'UTF-8');
    $texts = static fn (string $field) => array_map(static fn ($item) => api_text($item, $field, 300, true), api_list($body[$field] ?? [], $field, 12));
    $content = json_encode(['expert_checks' => $texts('expert_checks'), 'look_up' => $texts('look_up'), 'source_standard' => api_text($body['source_standard'] ?? '', 'source_standard', 300)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $now ??= api_now();
    todo_transaction($db, static function () use ($db, $discipline, $content, $now): void {
        $current = todo_select($db, 'SELECT content, version FROM playbooks WHERE user_id = ? AND discipline = ?', [$discipline])[0] ?? null;
        if (!$current && (int) todo_select($db, 'SELECT COUNT(*) AS total FROM playbooks WHERE user_id = ?')[0]['total'] >= PLAYBOOK_LIMIT) {
            throw new ApiException(409, 'too_many_playbooks', 'There is no room for another playbook.');
        }
        $version = $current ? (int) $current['version'] + ($current['content'] === $content ? 0 : 1) : 1;
        todo_write_row($db, 'playbooks', ['discipline' => $discipline, 'content' => $content, 'version' => $version, 'last_used_at' => $now]);
    });
    return playbook_row(todo_select($db, 'SELECT discipline, content, version, last_used_at FROM playbooks WHERE user_id = ? AND discipline = ?', [$discipline])[0]);
}
