<?php

declare(strict_types=1);

require_once __DIR__ . '/api_response.php';
require_once __DIR__ . '/user_context.php';

/**
 * Access for one agent, limited to /api/v1/todo-agent by api_dispatch().
 * The full-access token in the configuration is separate and lives in api_token.php.
 */
const AGENT_TOKEN_PREFIX = 'lifeos_agent_';
const AGENT_SCOPES = ['todos:read', 'todos:agent'];
/** Spends from the owner's AI provider within the limit of planner_ai.php, so it is only given when asked for. */
const AGENT_AI_SCOPE = 'ai:plan';
const AGENT_TOKEN_LIMIT = 20;
const AGENT_DAY = 86400000;

function agent_token_row(array $row): array
{
    $time = static fn (string $field): ?int => $row[$field] === null ? null : (int) $row[$field];
    return ['id' => $row['id'], 'name' => $row['name'], 'scopes' => explode(' ', $row['scopes']), 'created_at' => $time('created_at'),
        'expires_at' => $time('expires_at'), 'last_used_at' => $time('last_used_at'), 'revoked_at' => $time('revoked_at')];
}

/** Newest first, without anything that could be used to sign in. */
function agent_tokens_list(PDO $db): array
{
    $query = $db->prepare('SELECT id, name, scopes, created_at, expires_at, last_used_at, revoked_at FROM agent_tokens WHERE user_id = ? ORDER BY created_at DESC, id');
    $query->execute([life_os_user_id()]);
    return array_map('agent_token_row', $query->fetchAll(PDO::FETCH_ASSOC));
}

/** The only moment the token itself is known: the database keeps a hash. */
function agent_token_create(PDO $db, array $body, ?int $now = null): array
{
    api_fields($body, ['name', 'scopes', 'expires_in_days']);
    $now ??= api_now();
    $name = api_text($body['name'] ?? null, 'name', 100, true);
    $scopes = $body['scopes'] ?? AGENT_SCOPES;
    $known = [...AGENT_SCOPES, AGENT_AI_SCOPE];
    if (!is_array($scopes) || !$scopes || array_filter($scopes, static fn ($scope) => !in_array($scope, $known, true))) {
        throw new ApiException(422, 'validation_error', 'scopes must be a list of: ' . implode(', ', $known) . '.');
    }
    $days = $body['expires_in_days'] ?? 90;
    if (!is_int($days) || $days < 1 || $days > 365) throw new ApiException(422, 'validation_error', 'expires_in_days must be a whole number from 1 to 365.');
    return agent_token_issue($db, $name, array_values(array_intersect($known, $scopes)), $days, $now);
}

/** @param list<string> $scopes */
function agent_token_issue(PDO $db, string $name, array $scopes, int $days, int $now): array
{
    $active = $db->prepare('SELECT COUNT(*) FROM agent_tokens WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ?');
    $active->execute([life_os_user_id(), $now]);
    if ((int) $active->fetchColumn() >= AGENT_TOKEN_LIMIT) throw new ApiException(409, 'too_many_tokens', 'Revoke an agent before adding another.');

    $token = AGENT_TOKEN_PREFIX . bin2hex(random_bytes(32));
    $row = ['id' => api_uuid(), 'name' => $name, 'scopes' => implode(' ', $scopes),
        'created_at' => $now, 'expires_at' => $now + $days * AGENT_DAY, 'last_used_at' => null, 'revoked_at' => null];
    // The token is 256 random bits, so a plain hash cannot be reversed by guessing.
    $db->prepare('INSERT INTO agent_tokens (id, user_id, name, token_hash, scopes, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$row['id'], life_os_user_id(), $name, hash('sha256', $token), $row['scopes'], $now, $row['expires_at']]);
    return agent_token_row($row) + ['token' => $token];
}

/** Takes effect on the agent's next request. Revoking twice keeps the first time. */
function agent_token_revoke(PDO $db, string $id, ?int $now = null): array
{
    $db->prepare('UPDATE agent_tokens SET revoked_at = ? WHERE user_id = ? AND id = ? AND revoked_at IS NULL')->execute([$now ?? api_now(), life_os_user_id(), $id]);
    foreach (agent_tokens_list($db) as $token) if ($token['id'] === $id) return $token;
    throw new ApiException(404, 'not_found', 'Agent not found.');
}

/** The agent behind an Authorization header, or null. Its account comes from its own row, never from the configuration. */
function agent_token_authenticate(PDO $db, string $authorization, ?int $now = null): ?array
{
    if (preg_match('/^Bearer (' . AGENT_TOKEN_PREFIX . '[a-f0-9]{64})$/iD', $authorization, $match) !== 1) return null;
    $now ??= api_now();
    $query = $db->prepare('SELECT t.id, t.user_id, t.name, t.scopes, t.last_used_at FROM agent_tokens t JOIN app_users u ON u.id = t.user_id AND u.active = 1
        WHERE t.token_hash = ? AND t.revoked_at IS NULL AND t.expires_at > ?');
    $query->execute([hash('sha256', $match[1]), $now]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    // Once a minute is precise enough, and spares a write on every request.
    if ((int) $row['last_used_at'] < $now - 60000) $db->prepare('UPDATE agent_tokens SET last_used_at = ? WHERE id = ?')->execute([$now, $row['id']]);
    return ['id' => $row['id'], 'user_id' => (int) $row['user_id'], 'name' => $row['name'], 'scopes' => explode(' ', $row['scopes'])];
}
