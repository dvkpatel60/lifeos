<?php

declare(strict_types=1);

require_once __DIR__ . '/api_response.php';
require_once __DIR__ . '/todo_plans.php';

const CONVERSATION_LIST_LIMIT = 50;
const CONVERSATION_MESSAGE_LIMIT = 200;
/** What the model sees of earlier messages. */
const CONVERSATION_HISTORY_MESSAGES = 8;
const CONVERSATION_HISTORY_LENGTH = 1000;

/** The newest conversations first. */
function conversations_list(PDO $db): array
{
    $rows = todo_select($db, 'SELECT id, title, updated_at FROM chat_conversations WHERE user_id = ? ORDER BY updated_at DESC, id LIMIT ' . CONVERSATION_LIST_LIMIT);
    return array_map(static fn ($row) => todo_integers($row, ['updated_at']), $rows);
}

function conversation_require(PDO $db, string $id): array
{
    $row = todo_select($db, 'SELECT id, title, updated_at FROM chat_conversations WHERE user_id = ? AND id = ?', [$id])[0] ?? null;
    return $row ? todo_integers($row, ['updated_at']) : throw new ApiException(404, 'not_found', 'This conversation was deleted. Start a new one.');
}

function conversation_read(PDO $db, string $id): array
{
    $conversation = conversation_require($db, $id);
    $rows = todo_select($db, 'SELECT role, content, partial, handoffs, created_at FROM chat_messages WHERE user_id = ? AND conversation_id = ? ORDER BY id DESC LIMIT ' . CONVERSATION_MESSAGE_LIMIT, [$id]);
    $messages = array_map(static fn ($row) => ['role' => $row['role'], 'content' => $row['content'], 'partial' => (bool) $row['partial'],
        'handoffs' => $row['handoffs'] === null ? [] : json_decode($row['handoffs'], true, 8, JSON_THROW_ON_ERROR), 'created_at' => (int) $row['created_at']], array_reverse($rows));
    return $conversation + ['messages' => $messages];
}

/** Earlier messages for the model. Another provider or model never receives what was said to this one. */
function conversation_history(PDO $db, string $id, string $model): array
{
    $rows = todo_select($db, 'SELECT role, content FROM chat_messages WHERE user_id = ? AND conversation_id = ? AND model_key = ? ORDER BY id DESC LIMIT ' . CONVERSATION_HISTORY_MESSAGES, [$id, $model]);
    return array_map(static fn ($row) => ['role' => $row['role'], 'text' => mb_substr($row['content'], 0, CONVERSATION_HISTORY_LENGTH)], array_reverse($rows));
}

/**
 * Saves messages, in a new conversation when $id is null. Returns its ID,
 * or null when the conversation was deleted in the meantime: it stays deleted.
 *
 * @param list<array{role:string, content:string, partial?:bool, handoffs?:array}> $messages
 */
function conversation_record(PDO $db, ?string $id, string $model, array $messages, ?int $now = null): ?string
{
    $now ??= api_now();
    todo_transaction($db, static function () use ($db, &$id, $model, $messages, $now): void {
        if ($id === null) {
            $id = api_uuid();
            $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $messages[0]['content'])), 0, 80);
            todo_write_row($db, 'chat_conversations', ['id' => $id, 'title' => $title, 'created_at' => $now, 'updated_at' => $now]);
        } elseif (!todo_select($db, 'SELECT id FROM chat_conversations WHERE user_id = ? AND id = ?', [$id])) {
            $id = null;
            return;
        } else {
            $db->prepare('UPDATE chat_conversations SET updated_at = ? WHERE user_id = ? AND id = ?')->execute([$now, life_os_user_id(), $id]);
        }
        foreach ($messages as $message) {
            $handoffs = $message['handoffs'] ?? [];
            todo_write_row($db, 'chat_messages', ['conversation_id' => $id, 'role' => $message['role'], 'content' => $message['content'], 'partial' => (int) ($message['partial'] ?? false),
                'handoffs' => $handoffs ? json_encode($handoffs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null, 'model_key' => $model, 'created_at' => $now]);
        }
    });
    return $id;
}

/** Deletes the conversation and every message in it. Changes confirmed in it stay. */
function conversation_delete(PDO $db, string $id): void
{
    todo_transaction($db, static function () use ($db, $id): void {
        foreach (['chat_messages' => 'conversation_id', 'chat_conversations' => 'id'] as $table => $column) {
            $db->prepare("DELETE FROM $table WHERE user_id = ? AND $column = ?")->execute([life_os_user_id(), $id]);
        }
    });
}
