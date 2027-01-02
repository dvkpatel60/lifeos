<?php

declare(strict_types=1);

require_once __DIR__ . '/runtime_config.php';
require_once __DIR__ . '/agent_tokens.php';
require_once __DIR__ . '/ai_usage.php';

/**
 * Signs in the planner that runs beside LifeOS. Both share one private folder: switching planning on puts a limited
 * token there, and switching it off revokes the token. Without that folder, the owner connects a planner by hand.
 */
const PLANNER_AGENT = 'LifeOS planner';
/** Ends when planning is switched off, which is what the owner controls. */
const PLANNER_TOKEN_DAYS = 3650;
/** The planner looks for work every few seconds, and every five minutes while it cannot work. */
const PLANNER_QUIET_MS = 660000;
const PLANNER_START_MS = 120000;

function planner_folder(): ?string
{
    $folder = (string) life_os_setting('planner_dir', 'LIFEOS_PLANNER_DIR', '');
    return $folder !== '' && is_dir($folder) && is_writable($folder) ? rtrim($folder, '/') : null;
}

function planner_token_file(string $folder): string
{
    return $folder . '/' . life_os_user_id() . '.token';
}

/** The working token in the folder, or null when there is none or it was revoked under Agents. */
function planner_token(PDO $db, string $folder, int $now): ?array
{
    $file = planner_token_file($folder);
    $token = is_file($file) ? trim((string) file_get_contents($file)) : '';
    if ($token === '') return null;
    $query = $db->prepare('SELECT id, created_at, last_used_at FROM agent_tokens WHERE user_id = ? AND token_hash = ? AND revoked_at IS NULL AND expires_at > ?');
    $query->execute([life_os_user_id(), hash('sha256', $token), $now]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Makes the access of the planner match its switch. */
function planner_access_sync(PDO $db, ?int $now = null): void
{
    $folder = planner_folder();
    if ($folder === null) return;
    $now ??= api_now();
    $file = planner_token_file($folder);
    $current = planner_token($db, $folder, $now);
    if (!ai_controls($db)['features']['planner']['enabled']) {
        if ($current !== null) agent_token_revoke($db, $current['id'], $now);
        if (is_file($file)) unlink($file);
        return;
    }
    if ($current !== null) return;
    try { planner_token_write($file, agent_token_issue($db, PLANNER_AGENT, [...AGENT_SCOPES, AGENT_AI_SCOPE], PLANNER_TOKEN_DAYS, $now)['token']); }
    catch (Throwable $error) {
        // On without access would look as if it works.
        ai_feature_save($db, ['feature' => 'planner', 'enabled' => false]);
        throw $error;
    }
}

/** tempnam() makes a file that only this account can read; renaming it means that the planner never sees half a token. */
function planner_token_write(string $file, string $token): void
{
    $draft = tempnam(dirname($file), 'new');
    if ($draft === false || file_put_contents($draft, $token) === false || !rename($draft, $file)) throw new RuntimeException('The planner folder cannot be written.');
}

/** manual, off, starting, running or stopped */
function planner_presence(PDO $db, ?int $now = null): string
{
    $folder = planner_folder();
    if ($folder === null) return 'manual';
    $now ??= api_now();
    if (!ai_controls($db)['features']['planner']['enabled']) return 'off';
    $token = planner_token($db, $folder, $now);
    if ($token === null) return 'stopped';
    if ((int) $token['last_used_at'] > $now - PLANNER_QUIET_MS) return 'running';
    return $token['last_used_at'] === null && (int) $token['created_at'] > $now - PLANNER_START_MS ? 'starting' : 'stopped';
}
