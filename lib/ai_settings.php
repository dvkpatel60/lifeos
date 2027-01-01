<?php

declare(strict_types=1);

require_once __DIR__ . '/api_response.php';
require_once __DIR__ . '/user_context.php';
require_once __DIR__ . '/secret_box.php';
require_once __DIR__ . '/ai_client.php';
require_once __DIR__ . '/state_store.php';
require_once __DIR__ . '/ai_usage.php';

/** Features that may use a different provider or model from the one chosen in Settings. */
const AI_FEATURES = ['chat', 'mail', 'finance', 'planner'];
const AI_CHOICES_KEY = 'ai_feature_choices';

/** Binds an encrypted key to this feature and account. */
function ai_settings_secret_context(): string
{
    return 'lifeos-ai-settings|' . life_os_user_id() . '|key';
}

/** @return list<array> every connected provider, oldest first */
function ai_settings_rows(PDO $db): array
{
    $query = $db->prepare('SELECT id, provider, model, base_url, secret, active FROM ai_connections WHERE user_id = ? ORDER BY id');
    $query->execute([life_os_user_id()]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** The connection used by every feature without its own choice. */
function ai_settings_active(PDO $db): ?array
{
    foreach (ai_settings_rows($db) as $row) if ((int) $row['active'] === 1) return $row;
    return null;
}

/**
 * A choice whose provider was removed leaves the feature without one: its data never moves to another unasked.
 *
 * @return array{0:?array, 1:bool} the connection a feature uses, and whether it was chosen for that feature
 */
function ai_settings_for(PDO $db, string $feature): array
{
    $choice = (new StateStore($db))->get(AI_CHOICES_KEY, [])[$feature] ?? null;
    if (is_array($choice)) {
        foreach (ai_settings_rows($db) as $row) {
            if ((int) $row['id'] === ($choice['connection'] ?? null)) return [['model' => $choice['model']] + $row, true];
        }
        return [null, true];
    }
    return [ai_settings_active($db), false];
}

function ai_settings_find(PDO $db, string $provider, string $base): ?array
{
    foreach (ai_settings_rows($db) as $row) if ($row['provider'] === $provider && $row['base_url'] === $base) return $row;
    return null;
}

/** Keys stay on the server: the browser only learns whether one is saved. */
function ai_settings_view(PDO $db): array
{
    $public = static fn (?array $row): array => [
        'provider' => $row['provider'] ?? '',
        'model' => $row['model'] ?? '',
        'baseUrl' => $row['base_url'] ?? '',
        'hasKey' => !empty($row['secret']),
    ];
    $rows = ai_settings_rows($db);
    $active = null;
    foreach ($rows as $row) if ((int) $row['active'] === 1) $active ??= $row;
    $providers = [];
    foreach (AI_PROVIDERS as $id => $name) $providers[] = ['id' => $id, 'name' => $name];
    $controls = ai_controls($db);
    $features = [];
    foreach (AI_FEATURES as $feature) {
        [$row, $custom] = ai_settings_for($db, $feature);
        $features[$feature] = ['connection' => $row === null ? null : (int) $row['id'], 'custom' => $custom, 'state' => ai_feature_state($db, $feature), 'spent' => ai_spent($db, 'feature:' . $feature) / 1e6]
            + $controls['features'][$feature] + ai_price_view($db, $feature, $row) + $public($row);
    }
    return $public($active) + [
        'features' => $features,
        'providers' => $providers,
        'connections' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'active' => $row === $active, 'limit' => $controls['providers'][$row['id']] ?? null, 'spent' => ai_spent($db, ai_provider_scope($row)) / 1e6] + $public($row), $rows),
    ];
}

/** Whether a limit applies and, when the provider does not tell its prices, the ones the owner entered. */
function ai_price_view(PDO $db, string $feature, ?array $row): array
{
    if ($row === null) return ['limited' => false, 'price' => null];
    $price = $row['base_url'] === AI_OPENROUTER ? null : ai_price_saved($db, $row);
    return ['limited' => ai_is_limited(ai_budgets($db, $feature, $row)), 'price' => $price === null ? null : ['input' => $price['input'], 'output' => $price['output']]];
}

/**
 * For showing which provider is meant. To send something, use ai_feature_config().
 *
 * @return array{provider:string, model:string, key:string, baseUrl:string}|null
 */
function ai_settings_load(PDO $db, string $feature): ?array
{
    [$row] = ai_settings_for($db, $feature);
    if ($row === null) return null;
    return ['provider' => $row['provider'], 'model' => $row['model'], 'key' => ai_settings_key($row), 'baseUrl' => $row['base_url']];
}

function ai_settings_key(array $row): string
{
    if (empty($row['secret'])) return '';
    $key = secret_box_open((string) $row['secret'], ai_settings_secret_context());
    if ($key === null) throw new ApiException(409, 'ai_secret_unreadable', 'The saved AI key can no longer be read. Enter it again in Settings.');
    return $key;
}

/**
 * Validates where a request would go. A blank key means "use the saved one", but only
 * for the provider and address it was saved with, so a key never reaches another server.
 *
 * @return array{provider:string, key:string, baseUrl:string}
 */
function ai_settings_connection(PDO $db, array $body): array
{
    $provider = api_enum($body['provider'] ?? null, 'provider', array_keys(AI_PROVIDERS));
    $key = api_text($body['key'] ?? '', 'key', 2048);
    if ($key !== '' && !preg_match('/^[!-~]+$/D', $key)) throw new ApiException(422, 'invalid_key', 'The API key is not valid.');
    $base = '';
    if ($provider === 'openai_compatible') {
        try { $base = ai_base_url(api_text($body['baseUrl'] ?? '', 'baseUrl', 255, true)); }
        catch (AiException $error) { throw new ApiException(422, 'invalid_url', $error->getMessage()); }
    }
    if ($key === '') {
        $saved = ai_settings_find($db, $provider, $base);
        if ($saved !== null) $key = ai_settings_key($saved);
    }
    // Only a model server on this machine may run without a key; ai_client.php restricts which one.
    $local = in_array(strtolower((string) parse_url($base, PHP_URL_HOST)), ['localhost', '127.0.0.1', '[::1]'], true);
    if ($key === '' && !$local) throw new ApiException(422, 'invalid_key', 'Enter an API key.');
    return ['provider' => $provider, 'key' => $key, 'baseUrl' => $base];
}

/** Adds a provider, or updates the one already saved for the same address, and starts using it. */
function ai_settings_save(PDO $db, array $body): void
{
    $config = ai_settings_connection($db, $body);
    try { $model = ai_model_id(api_text($body['model'] ?? '', 'model', 200)); }
    catch (AiException $error) { throw new ApiException(422, 'invalid_model', $error->getMessage()); }
    $entered = trim((string) ($body['key'] ?? '')) !== '';
    $db->beginTransaction();
    try {
        $row = ai_settings_find($db, $config['provider'], $config['baseUrl']);
        if ($row === null) {
            // A kept key whose row has just been removed in another tab must not come back.
            if (!$entered && $config['key'] !== '') throw new ApiException(422, 'invalid_key', 'Enter an API key.');
            $db->prepare('INSERT INTO ai_connections (user_id, provider, base_url, model, secret) VALUES (?, ?, ?, ?, ?)')
                ->execute([life_os_user_id(), $config['provider'], $config['baseUrl'], $model, $entered ? secret_box_seal($config['key'], ai_settings_secret_context()) : null]);
            $id = (int) $db->lastInsertId();
        } else {
            $id = (int) $row['id'];
            $db->prepare('UPDATE ai_connections SET model = ? WHERE id = ? AND user_id = ?')->execute([$model, $id, life_os_user_id()]);
            if ($entered) {
                $db->prepare('UPDATE ai_connections SET secret = ? WHERE id = ? AND user_id = ?')
                    ->execute([secret_box_seal($config['key'], ai_settings_secret_context()), $id, life_os_user_id()]);
            }
        }
        ai_settings_activate($db, $id);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** One statement switches providers, so two are never active together. */
function ai_settings_activate(PDO $db, int $id): void
{
    $db->prepare('UPDATE ai_connections SET active = (id = ?) WHERE user_id = ?')->execute([$id, life_os_user_id()]);
}

function ai_settings_use(PDO $db, array $body): void
{
    ai_settings_activate($db, ai_settings_owned_id($db, $body));
}

/** Gives one feature its own provider and model; a null id returns it to the one in Settings. */
function ai_settings_choose(PDO $db, array $body): void
{
    $feature = api_enum($body['feature'] ?? null, 'feature', AI_FEATURES);
    $choice = null;
    if (($body['id'] ?? null) !== null) {
        try { $model = ai_model_id(api_text($body['model'] ?? '', 'model', 200)); }
        catch (AiException $error) { throw new ApiException(422, 'invalid_model', $error->getMessage()); }
        $choice = ['connection' => ai_settings_owned_id($db, $body), 'model' => $model];
    }
    $store = new StateStore($db);
    $raw = $store->raw(AI_CHOICES_KEY);
    $choices = array_filter([$feature => $choice] + $store->get(AI_CHOICES_KEY, []));
    $store->compareAndSwap(AI_CHOICES_KEY, json_encode((object) $choices, JSON_THROW_ON_ERROR), $raw === null ? null : hash('sha256', $raw));
}

/** Removing the provider in use leaves none chosen: data never moves to another one unasked. */
function ai_settings_remove(PDO $db, array $body): void
{
    $db->prepare('DELETE FROM ai_connections WHERE id = ? AND user_id = ?')->execute([ai_settings_owned_id($db, $body), life_os_user_id()]);
}

function ai_settings_owned_id(PDO $db, array $body): int
{
    $id = $body['id'] ?? null;
    if (is_int($id) && in_array($id, array_map(intval(...), array_column(ai_settings_rows($db), 'id')), true)) return $id;
    throw new ApiException(404, 'not_found', 'This AI provider is no longer saved.');
}

function ai_settings_clear(PDO $db): void
{
    $db->prepare('DELETE FROM ai_connections WHERE user_id = ?')->execute([life_os_user_id()]);
}
