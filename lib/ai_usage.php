<?php

declare(strict_types=1);

require_once __DIR__ . '/api_response.php';
require_once __DIR__ . '/user_context.php';
require_once __DIR__ . '/ai_client.php';
require_once __DIR__ . '/state_store.php';

/**
 * The switch and the monthly limits of every feature that uses AI. A feature gets its provider only from
 * ai_feature_config(), whose 'send' books each request at its highest possible cost before it leaves.
 */
const AI_CONTROLS_KEY = 'ai_controls';
const AI_PRICES_KEY = 'ai_prices';
/** The planner works in the background, so it starts switched off and always has a limit. */
const AI_FEATURE_DEFAULTS = [
    'chat' => ['enabled' => true, 'limit' => null],
    'mail' => ['enabled' => true, 'limit' => null],
    'finance' => ['enabled' => true, 'limit' => null],
    'planner' => ['enabled' => false, 'limit' => 5.0],
];
const AI_FEATURE_NAMES = ['chat' => 'Chat', 'mail' => 'The email summary', 'finance' => 'Finance suggestions', 'planner' => 'The planner'];
const AI_OPENROUTER = 'https://openrouter.ai/api/v1';
const AI_MAX_USD = 1000;
/** Without a limit on the answer, its cost could not be booked in advance. Thinking counts as well. */
const AI_LIMITED_REPLY_TOKENS = 16000;
/** About what one use takes, as input and output tokens. With less than this left, a feature counts as paused. */
const AI_USUAL_TOKENS = ['planner' => [60000, 16000]];
const AI_LEAST_TOKENS = [4000, 4000];
const AI_PRICE_SECONDS = 86400;

/** @return array{features:array<string, array{enabled:bool, limit:?float}>, providers:array<int|string, float>} */
function ai_controls(PDO $db): array
{
    $saved = (new StateStore($db))->get(AI_CONTROLS_KEY, []);
    $features = [];
    foreach (AI_FEATURE_DEFAULTS as $feature => $defaults) $features[$feature] = array_intersect_key($saved['features'][$feature] ?? [], $defaults) + $defaults;
    return ['features' => $features, 'providers' => $saved['providers'] ?? []];
}

function ai_document_save(PDO $db, string $key, array $value): void
{
    $store = new StateStore($db);
    $raw = $store->raw($key);
    $store->compareAndSwap($key, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $raw === null ? null : hash('sha256', $raw));
}

function ai_amount(mixed $value, string $field): float
{
    if ((!is_int($value) && !is_float($value)) || $value < 0 || $value > AI_MAX_USD) throw new ApiException(422, 'validation_error', "$field must be an amount from 0 to " . AI_MAX_USD . ' USD.');
    return (float) $value;
}

/** Changes only what is sent: the switch, the limit, or both. */
function ai_feature_save(PDO $db, array $body): void
{
    $feature = api_enum($body['feature'] ?? null, 'feature', array_keys(AI_FEATURE_DEFAULTS));
    $controls = ai_controls($db);
    $change = [];
    if (array_key_exists('enabled', $body)) {
        if (!is_bool($body['enabled'])) throw new ApiException(422, 'validation_error', 'enabled must be true or false.');
        $change['enabled'] = $body['enabled'];
    }
    if (array_key_exists('limit', $body)) {
        if ($body['limit'] === null && $feature === 'planner') throw new ApiException(422, 'limit_required', 'The planner works by itself, so it needs a monthly limit.');
        $change['limit'] = $body['limit'] === null ? null : ai_amount($body['limit'], 'limit');
    }
    $controls['features'][$feature] = $change + $controls['features'][$feature];
    ai_document_save($db, AI_CONTROLS_KEY, $controls);
}

function ai_provider_limit_save(PDO $db, array $body): void
{
    $id = ai_settings_owned_id($db, $body);
    $controls = ai_controls($db);
    $limit = ($body['limit'] ?? null) === null ? null : ai_amount($body['limit'], 'limit');
    unset($controls['providers'][$id]);
    if ($limit !== null) $controls['providers'][$id] = $limit;
    ai_document_save($db, AI_CONTROLS_KEY, $controls);
}

/** Prices that the provider does not tell, in USD per million tokens. */
function ai_price_save(PDO $db, array $body): void
{
    $id = ai_settings_owned_id($db, $body);
    try { $model = ai_model_id(api_text($body['model'] ?? '', 'model', 200)); }
    catch (AiException $error) { throw new ApiException(422, 'invalid_model', $error->getMessage()); }
    ai_price_store($db, $id, [$model => ['input' => ai_amount($body['input'] ?? null, 'input'), 'output' => ai_amount($body['output'] ?? null, 'output'), 'at' => null]]);
}

function ai_price_store(PDO $db, int $id, array $entries): void
{
    $prices = (new StateStore($db))->get(AI_PRICES_KEY, []);
    $prices[$id] = $entries + ($prices[$id] ?? []);
    $known = array_map(intval(...), array_column(ai_settings_rows($db), 'id'));
    ai_document_save($db, AI_PRICES_KEY, array_filter($prices, static fn ($key) => in_array((int) $key, $known, true), ARRAY_FILTER_USE_KEY));
}

/** @return array{input:?float, output:?float, at:?int}|null a null input means that the model has no fixed price */
function ai_price_saved(PDO $db, array $row): ?array
{
    $saved = (new StateStore($db))->get(AI_PRICES_KEY, [])[$row['id']][$row['model']] ?? null;
    if ($saved !== null) return $saved;
    // A model server on this machine costs nothing, unless the owner says so.
    $local = in_array(strtolower((string) parse_url($row['base_url'], PHP_URL_HOST)), ['localhost', '127.0.0.1', '[::1]'], true);
    return $local ? ['input' => 0.0, 'output' => 0.0, 'at' => null] : null;
}

/** OpenRouter lists its prices; they are read again once a day. */
function ai_price(PDO $db, array $row, ?callable $http): ?array
{
    $saved = ai_price_saved($db, $row);
    if ($row['base_url'] !== AI_OPENROUTER || ($saved !== null && $saved['at'] > time() - AI_PRICE_SECONDS)) return $saved;
    $key = ai_settings_key($row);
    try {
        $data = ai_call($http ?? 'ai_http', 'GET', AI_OPENROUTER . '/models', ['Authorization: Bearer ' . $key], null, $key);
    } catch (AiException $error) {
        if ($saved !== null) return $saved;
        throw $error;
    }
    $price = ['input' => null, 'output' => null, 'at' => time()];
    foreach ($data['data'] ?? [] as $entry) {
        if (($entry['id'] ?? null) !== $row['model']) continue;
        $listed = [$entry['pricing']['prompt'] ?? null, $entry['pricing']['completion'] ?? null];
        // Routers such as "auto" have no price of their own, so a limit could not be kept.
        if (is_numeric($listed[0]) && is_numeric($listed[1]) && min($listed) >= 0) {
            $price = ['input' => round((float) $listed[0] * 1e6, 6), 'output' => round((float) $listed[1] * 1e6, 6)] + $price;
        }
    }
    try { ai_price_store($db, (int) $row['id'], [$row['model'] => $price]); }
    catch (ApiException) { /* Another request just saved prices; this one is looked up again next time. */ }
    return $price;
}

/** After a change in Settings: looks up what limited features need, so that a problem shows there and not in the feature. */
function ai_prices_refresh(PDO $db, ?callable $http = null): void
{
    foreach (array_keys(AI_FEATURE_DEFAULTS) as $feature) {
        [$row] = ai_settings_for($db, $feature);
        if ($row === null || !ai_controls($db)['features'][$feature]['enabled'] || !ai_is_limited(ai_budgets($db, $feature, $row))) continue;
        try { ai_price($db, $row, $http); }
        catch (AiException|ApiException) { /* The feature explains this when it is used. */ }
    }
}

function ai_month(): string
{
    return gmdate('Y-m');
}

/** Spending belongs to the address, so removing and adding a provider does not start it again. */
function ai_provider_scope(array $row): string
{
    return 'provider:' . substr(hash('sha256', $row['provider'] . '|' . $row['base_url']), 0, 16);
}

/** @return array<string, ?int> what a request counts against, with each limit in millionths of a dollar */
function ai_budgets(PDO $db, string $feature, array $row): array
{
    $controls = ai_controls($db);
    $micros = static fn (?float $limit): ?int => $limit === null ? null : (int) round($limit * 1e6);
    return ['feature:' . $feature => $micros($controls['features'][$feature]['limit']), ai_provider_scope($row) => $micros($controls['providers'][$row['id']] ?? null)];
}

function ai_is_limited(array $budgets): bool
{
    return array_filter($budgets, static fn (?int $limit) => $limit !== null) !== [];
}

function ai_spent(PDO $db, string $scope): int
{
    $query = $db->prepare('SELECT spent_micros FROM ai_spending WHERE user_id = ? AND month = ? AND scope = ?');
    $query->execute([life_os_user_id(), ai_month(), $scope]);
    return (int) $query->fetchColumn();
}

/** A price in USD per million tokens is also the price of one token in millionths of a dollar. */
function ai_cost(array $price, float $input, float $output): int
{
    return (int) ceil(round($input * $price['input'] + $output * $price['output'], 6));
}

/** off, no_provider, needs_price, no_price, limit or ready. Never asks the provider. */
function ai_feature_state(PDO $db, string $feature): string
{
    if (!ai_controls($db)['features'][$feature]['enabled']) return 'off';
    [$row] = ai_settings_for($db, $feature);
    if ($row === null) return 'no_provider';
    $budgets = ai_budgets($db, $feature, $row);
    if (!ai_is_limited($budgets)) return 'ready';
    $price = ai_price_saved($db, $row);
    // OpenRouter prices are looked up when they are needed.
    if ($price === null) return $row['base_url'] === AI_OPENROUTER ? 'ready' : 'needs_price';
    if ($price['input'] === null) return 'no_price';
    $usual = ai_cost($price, ...(AI_USUAL_TOKENS[$feature] ?? AI_LEAST_TOKENS));
    foreach ($budgets as $scope => $limit) if ($limit !== null && $usual > 0 && ai_spent($db, $scope) + $usual > $limit) return 'limit';
    return 'ready';
}

/**
 * What a feature needs to use AI, or null when it has no provider. Refuses while the feature is switched off.
 * $maxTokens replaces the usual limit on the length of an answer.
 *
 * @return array{provider:string, model:string, key:string, baseUrl:string, send:callable}|null
 */
function ai_feature_config(PDO $db, string $feature, ?callable $http = null, ?int $maxTokens = null): ?array
{
    if (!ai_controls($db)['features'][$feature]['enabled']) throw new ApiException(409, 'ai_off', AI_FEATURE_NAMES[$feature] . ' is switched off in Settings, AI features.');
    [$row] = ai_settings_for($db, $feature);
    if ($row === null) return null;
    $budgets = ai_budgets($db, $feature, $row);
    $price = ai_price_saved($db, $row);
    if (ai_is_limited($budgets)) {
        try { $price = ai_price($db, $row, $http); }
        catch (AiException $error) { throw new ApiException(502, 'ai_price_unknown', 'The price of this model could not be looked up, so the limit cannot be kept. ' . $error->getMessage()); }
        if ($price === null) throw new ApiException(409, 'ai_price_missing', 'Enter the prices of this model in Settings, AI features. Its limit needs them.');
        if ($price['input'] === null) throw new ApiException(409, 'ai_price_missing', 'This model has no fixed price, so its limit cannot be kept. Choose another model.');
    } elseif (($price['input'] ?? null) === null) {
        $price = null;
    }
    $config = ['provider' => $row['provider'], 'model' => $row['model'], 'key' => ai_settings_key($row), 'baseUrl' => $row['base_url']];
    $config['send'] = static fn (string $method, string $url, array $headers, ?string $body, int $extraMicros = 0, int $extraBytes = 0): array
        => ai_send($db, $budgets, $price, ai_limited_request($config, (string) $body, ai_is_limited($budgets), $maxTokens), $extraMicros, $extraBytes, $method, $url, $headers, $http);
    return $config;
}

/** Objects stay objects here: an empty one must not turn into a list. */
function ai_limited_request(array $config, string $body, bool $limited, ?int $maxTokens): string
{
    $openRouter = $config['baseUrl'] === AI_OPENROUTER;
    if (!$limited && $maxTokens === null && !$openRouter) return $body;
    $request = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    if ($openRouter) $request->usage = ['include' => true];
    if ($limited || $maxTokens !== null) {
        $gemini = $config['provider'] === 'gemini';
        if ($gemini) $request->generationConfig ??= new stdClass();
        $target = $gemini ? $request->generationConfig : $request;
        $field = ['gemini' => 'maxOutputTokens', 'openai' => 'max_completion_tokens'][$config['provider']] ?? 'max_tokens';
        $target->$field = $maxTokens ?? $target->$field ?? AI_LIMITED_REPLY_TOKENS;
    }
    return json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
}

/** Books the highest possible cost, sends the request, then replaces the booking with the real cost when that is known. */
function ai_send(PDO $db, array $budgets, ?array $price, string $body, int $extraMicros, int $extraBytes, string $method, string $url, array $headers, ?callable $http): array
{
    $booked = 0;
    if (ai_is_limited($budgets)) {
        $request = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $answer = $request['max_tokens'] ?? $request['max_completion_tokens'] ?? $request['generationConfig']['maxOutputTokens'];
        // Text in any language needs at most about one token per two bytes.
        $booked = ai_cost($price, (strlen($body) + $extraBytes) / 2, $answer) + $extraMicros;
    }
    $month = ai_month();
    ai_reserve($db, $month, $booked, $budgets);
    // When this throws, the provider may have charged for the request, so the booking stays.
    $response = ($http ?? 'ai_http')($method, $url, $headers, $body);
    $actual = $response['status'] >= 400 ? 0 : ai_actual_cost($price, $extraMicros > 0, json_decode($response['body'], true));
    if ($actual !== null) ai_settle($db, $month, $booked, $actual, array_keys($budgets));
    return $response;
}

/** null when neither the answer nor a known price says what it cost */
function ai_actual_cost(?array $price, bool $searched, mixed $data): ?int
{
    $usage = is_array($data) ? ($data['usage'] ?? $data['usageMetadata'] ?? []) : [];
    if (is_numeric($usage['cost'] ?? null) && $usage['cost'] >= 0) return (int) ceil(round($usage['cost'] * 1e6, 6));
    $sum = static function (array $fields) use ($usage): ?float {
        $known = array_filter(array_intersect_key($usage, array_flip($fields)), 'is_numeric');
        return $known ? (float) array_sum($known) : null;
    };
    $input = $sum(['prompt_tokens', 'input_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens', 'promptTokenCount']);
    $output = $sum(['completion_tokens', 'output_tokens', 'candidatesTokenCount', 'thoughtsTokenCount']);
    // The price of a search is not in the tokens.
    return $price === null || $searched || $input === null || $output === null ? null : ai_cost($price, $input, $output);
}

/** One transaction checks every limit and books, so requests at the same moment cannot pass one together. */
function ai_reserve(PDO $db, string $month, int $micros, array $budgets): void
{
    if ($micros === 0) return;
    foreach (array_keys($budgets) as $scope) {
        $row = [life_os_user_id(), $month, $scope];
        try {
            $db->prepare('INSERT INTO ai_spending (user_id, month, scope, spent_micros) SELECT ?, ?, ?, 0 WHERE NOT EXISTS (SELECT 1 FROM ai_spending WHERE user_id = ? AND month = ? AND scope = ?)')->execute([...$row, ...$row]);
        } catch (PDOException $error) {
            // Another request made the row first.
            if ((string) $error->getCode() !== '23000') throw $error;
        }
    }
    $db->beginTransaction();
    try {
        $update = $db->prepare('UPDATE ai_spending SET spent_micros = spent_micros + ? WHERE user_id = ? AND month = ? AND scope = ? AND spent_micros <= ?');
        foreach ($budgets as $scope => $limit) {
            $room = ($limit ?? PHP_INT_MAX) - $micros;
            if ($room >= 0) $update->execute([$micros, life_os_user_id(), $month, $scope, $room]);
            if ($room < 0 || $update->rowCount() !== 1) {
                $feature = str_starts_with($scope, 'feature:') ? AI_FEATURE_NAMES[substr($scope, 8)] : 'Your AI provider';
                throw new ApiException(409, 'ai_limit', $feature . ' has too little left of its monthly limit for this. Change it in Settings, or wait until next month.');
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function ai_settle(PDO $db, string $month, int $booked, int $actual, array $scopes): void
{
    if ($booked === $actual) return;
    if ($booked === 0) {
        ai_reserve($db, $month, $actual, array_fill_keys($scopes, null));
        return;
    }
    $update = $db->prepare('UPDATE ai_spending SET spent_micros = spent_micros + ? - ? WHERE user_id = ? AND month = ? AND scope = ?');
    foreach ($scopes as $scope) $update->execute([$actual, $booked, life_os_user_id(), $month, $scope]);
}
