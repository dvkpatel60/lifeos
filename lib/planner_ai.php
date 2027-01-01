<?php

declare(strict_types=1);

require_once __DIR__ . '/agent_tokens.php';
require_once __DIR__ . '/ai_settings.php';

/**
 * Lets the planner use an AI provider saved in LifeOS. The key never leaves the server, and every request
 * is booked against the monthly limit at its highest possible cost before it is sent.
 */
const PLANNER_KEY = 'planner_settings';
const PLANNER_DEFAULTS = ['enabled' => false, 'connection' => null, 'model' => '', 'limit' => null, 'price_input' => null, 'price_output' => null, 'research' => true, 'region' => ''];
const PLANNER_MAX_TOKENS = 4000;
const PLANNER_MAX_USD = 1000;
/** About what one whole plan takes. Below this, no new plan is started. */
const PLANNER_PLAN_TOKENS = ['input' => 60000, 'output' => 16000];
const PLANNER_OPENROUTER = 'https://openrouter.ai/api/v1';
/** OpenRouter: 0.007 USD per Exa search with up to 10 results, and excerpts of about 4,000 characters per result. */
const PLANNER_SEARCH_RESULTS = 8;
const PLANNER_SEARCH_MICROS = 10000;
const PLANNER_SEARCH_BYTES = PLANNER_SEARCH_RESULTS * 8000;

function planner_settings(PDO $db): array
{
    return array_intersect_key((new StateStore($db))->get(PLANNER_KEY, []), PLANNER_DEFAULTS) + PLANNER_DEFAULTS;
}

function planner_connection(PDO $db, array $settings): ?array
{
    foreach (ai_settings_rows($db) as $row) if ((int) $row['id'] === $settings['connection']) return $row;
    return null;
}

function planner_month(): string
{
    return gmdate('Y-m');
}

function planner_spent(PDO $db): int
{
    $query = $db->prepare('SELECT spent_micros FROM planner_spending WHERE user_id = ? AND month = ?');
    $query->execute([life_os_user_id(), planner_month()]);
    return (int) $query->fetchColumn();
}

/** A price in USD per million tokens is also the price of one token in millionths of a dollar. */
function planner_cost(array $settings, float $input, float $output): int
{
    return (int) ceil(round($input * $settings['price_input'] + $output * $settings['price_output'], 6));
}

function planner_limit(array $settings): int
{
    return (int) round($settings['limit'] * 1e6);
}

/** off, no_provider, limit or ready */
function planner_state(PDO $db, array $settings): string
{
    if (!$settings['enabled']) return 'off';
    if (planner_connection($db, $settings) === null) return 'no_provider';
    $plan = planner_cost($settings, PLANNER_PLAN_TOKENS['input'], PLANNER_PLAN_TOKENS['output']);
    return $plan > 0 && planner_spent($db) + $plan > planner_limit($settings) ? 'limit' : 'ready';
}

/** Live pages come from OpenRouter's web search; other providers plan without them. */
function planner_can_search(PDO $db, array $settings): bool
{
    return $settings['research'] && (planner_connection($db, $settings)['base_url'] ?? '') === PLANNER_OPENROUTER;
}

function planner_view(PDO $db): array
{
    $settings = planner_settings($db);
    return $settings + ['state' => planner_state($db, $settings), 'spent' => planner_spent($db) / 1e6];
}

function planner_save(PDO $db, array $body, ?callable $http = null): array
{
    api_fields($body, array_keys(PLANNER_DEFAULTS));
    if (!is_bool($body['enabled'] ?? null)) throw new ApiException(422, 'validation_error', 'enabled must be true or false.');
    // Switching off must always work, whatever else is filled in.
    $settings = $body['enabled'] ? planner_validate($db, $body, $http) : ['enabled' => false] + planner_settings($db);
    $store = new StateStore($db);
    $raw = $store->raw(PLANNER_KEY);
    $store->compareAndSwap(PLANNER_KEY, json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $raw === null ? null : hash('sha256', $raw));
    return planner_view($db);
}

function planner_validate(PDO $db, array $body, ?callable $http): array
{
    $amount = static function (string $field) use ($body): float {
        $value = $body[$field] ?? null;
        if ((!is_int($value) && !is_float($value)) || $value < 0 || $value > PLANNER_MAX_USD) throw new ApiException(422, 'validation_error', "$field must be an amount from 0 to " . PLANNER_MAX_USD . ' USD.');
        return (float) $value;
    };
    $settings = ['enabled' => true, 'connection' => ai_settings_owned_id($db, ['id' => $body['connection'] ?? null]), 'limit' => $amount('limit'),
        'research' => ($body['research'] ?? true) === true, 'region' => api_text($body['region'] ?? '', 'region', 80)];
    try {
        $settings['model'] = ai_model_id(api_text($body['model'] ?? '', 'model', 200));
        $row = planner_connection($db, $settings);
        [$settings['price_input'], $settings['price_output']] = $row['base_url'] === PLANNER_OPENROUTER
            ? planner_openrouter_prices($settings['model'], ai_settings_key($row), $http) : [$amount('price_input'), $amount('price_output')];
    } catch (AiException $error) {
        throw new ApiException(422, 'invalid_model', $error->getMessage());
    }
    return $settings;
}

/** @return array{0:float, 1:float} USD per million input and output tokens */
function planner_openrouter_prices(string $model, string $key, ?callable $http): array
{
    $data = ai_call($http ?? 'ai_http', 'GET', PLANNER_OPENROUTER . '/models', ['Authorization: Bearer ' . $key], null, $key);
    foreach ($data['data'] ?? [] as $entry) {
        if (($entry['id'] ?? null) !== $model) continue;
        $prices = [$entry['pricing']['prompt'] ?? null, $entry['pricing']['completion'] ?? null];
        // Routers such as "auto" have no price of their own, so a limit could not be kept.
        foreach ($prices as $price) if (!is_numeric($price) || $price < 0) throw new AiException('This model has no fixed price. Choose another model.');
        return array_map(static fn ($price) => round((float) $price * 1e6, 6), $prices);
    }
    throw new AiException('OpenRouter does not list this model. Choose one from the list.');
}

function planner_api(PDO $db, string $method, string $action, array $body, ?array $agent, ?callable $http = null): array
{
    // Not even the full-access token may spend: this needs a token that was made for it.
    if (!in_array(AGENT_AI_SCOPE, $agent['scopes'] ?? [], true)) throw new ApiException(403, 'scope_required', 'This token cannot use your AI provider. Add an agent with access to plan with your AI.');
    $settings = planner_settings($db);
    if ($action === '') {
        api_method(['GET'], $method);
        return ['state' => planner_state($db, $settings), 'research' => planner_can_search($db, $settings), 'region' => $settings['region'],
            'spent' => planner_spent($db) / 1e6, 'limit' => (float) $settings['limit']];
    }
    if (!in_array($action, ['ask', 'search'], true)) throw new ApiException(404, 'not_found', 'API route not found.');
    api_method(['POST'], $method);
    if (!$settings['enabled']) throw new ApiException(409, 'planner_off', 'The planner is switched off.');
    $row = planner_connection($db, $settings) ?? throw new ApiException(409, 'planner_unavailable', 'The AI provider of the planner was removed.');
    $config = ['provider' => $row['provider'], 'model' => $settings['model'], 'key' => ai_settings_key($row), 'baseUrl' => $row['base_url']];
    try {
        return $action === 'ask' ? planner_ask($db, $settings, $config, $body, $http) : planner_search($db, $settings, $config, $body, $http);
    } catch (AiException $error) {
        throw new ApiException(502, 'ai_failed', $error->getMessage());
    }
}

function planner_ask(PDO $db, array $settings, array $config, array $body, ?callable $http): array
{
    api_fields($body, ['system', 'prompt']);
    $system = api_text($body['system'] ?? null, 'system', 20000, true);
    $prompt = api_text($body['prompt'] ?? null, 'prompt', 200000, true);
    $metered = static function (string $method, string $url, array $headers, ?string $request) use ($db, $settings, $config, $http): array {
        $request = json_decode((string) $request, true, flags: JSON_THROW_ON_ERROR);
        // Without a limit on the answer, its cost could not be booked in advance.
        if ($config['provider'] === 'gemini') $request['generationConfig']['maxOutputTokens'] = PLANNER_MAX_TOKENS;
        else $request[$config['provider'] === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = PLANNER_MAX_TOKENS;
        if ($config['baseUrl'] === PLANNER_OPENROUTER) $request['usage'] = ['include' => true];
        return planner_send($db, $settings, 0, $method, $url, $headers, $request, $http);
    };
    return ['text' => ai_complete($config, $system, $prompt, $metered)];
}

/** The phrase is the whole message, because the search engine receives the message. */
function planner_search(PDO $db, array $settings, array $config, array $body, ?callable $http): array
{
    api_fields($body, ['phrase', 'domains']);
    if (!planner_can_search($db, $settings)) throw new ApiException(409, 'research_off', 'Looking things up is switched off.');
    $domains = api_list($body['domains'] ?? [], 'domains', 20);
    foreach ($domains as $domain) if (!is_string($domain) || !preg_match('~^[a-z0-9-]+(\.[a-z0-9-]+)+(/[a-z0-9_-]+)*$~D', $domain)) throw new ApiException(422, 'validation_error', 'domains must be a list of domains.');
    $request = ['model' => $config['model'], 'messages' => [['role' => 'user', 'content' => api_text($body['phrase'] ?? null, 'phrase', 200, true)]], 'max_tokens' => 200, 'usage' => ['include' => true],
        'plugins' => [['id' => 'web', 'engine' => 'exa', 'max_results' => PLANNER_SEARCH_RESULTS] + ($domains ? ['include_domains' => $domains] : [])]];
    $data = ai_call(static fn (string $method, string $url, array $headers) => planner_send($db, $settings, PLANNER_SEARCH_MICROS, $method, $url, $headers, $request, $http),
        'POST', PLANNER_OPENROUTER . '/chat/completions', ['Authorization: Bearer ' . $config['key']], null, $config['key']);
    $pages = [];
    foreach ((array) ($data['choices'][0]['message']['annotations'] ?? []) as $item) {
        if (($item['type'] ?? '') !== 'url_citation') continue;
        $page = $item['url_citation'] ?? [];
        $pages[] = ['url' => (string) ($page['url'] ?? ''), 'title' => (string) ($page['title'] ?? ''), 'text' => (string) ($page['content'] ?? '')];
    }
    return ['pages' => $pages];
}

/** Books the highest possible cost, sends the request, then replaces the booking with the real cost when that is known. */
function planner_send(PDO $db, array $settings, int $searchMicros, string $method, string $url, array $headers, array $request, ?callable $http): array
{
    $body = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    // Text in any language needs at most about one token per two bytes.
    $bytes = strlen($body) + ($searchMicros > 0 ? PLANNER_SEARCH_BYTES : 0);
    $booked = planner_cost($settings, $bytes / 2, PLANNER_MAX_TOKENS) + $searchMicros;
    $month = planner_month();
    planner_reserve($db, $month, $booked, planner_limit($settings));
    // When this throws, the provider may have charged for the request, so the booking stays.
    $response = ($http ?? 'ai_http')($method, $url, $headers, $body);
    $actual = $response['status'] >= 400 ? 0 : planner_actual_cost($settings, $searchMicros > 0, json_decode($response['body'], true));
    if ($actual !== null) planner_settle($db, $month, $booked, $actual);
    return $response;
}

/** null when the answer does not say what it cost */
function planner_actual_cost(array $settings, bool $searched, mixed $data): ?int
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
    return $searched || $input === null || $output === null ? null : planner_cost($settings, $input, $output);
}

/** One statement checks the limit and books, so parallel requests cannot pass it together. */
function planner_reserve(PDO $db, string $month, int $micros, int $limit): void
{
    if ($micros === 0) return;
    $owner = [life_os_user_id(), $month];
    try {
        $db->prepare('INSERT INTO planner_spending (user_id, month, spent_micros) SELECT ?, ?, 0 WHERE NOT EXISTS (SELECT 1 FROM planner_spending WHERE user_id = ? AND month = ?)')->execute([...$owner, ...$owner]);
    } catch (PDOException $error) {
        // Another request made the row first.
        if ((string) $error->getCode() !== '23000') throw $error;
    }
    $update = $db->prepare('UPDATE planner_spending SET spent_micros = spent_micros + ? WHERE user_id = ? AND month = ? AND spent_micros <= ?');
    if ($micros <= $limit) $update->execute([$micros, ...$owner, $limit - $micros]);
    if ($micros > $limit || $update->rowCount() !== 1) throw new ApiException(409, 'planner_limit', 'The monthly limit of the planner is reached.');
}

function planner_settle(PDO $db, string $month, int $booked, int $actual): void
{
    if ($booked === $actual) return;
    if ($booked === 0) {
        planner_reserve($db, $month, $actual, PHP_INT_MAX);
        return;
    }
    $db->prepare('UPDATE planner_spending SET spent_micros = spent_micros + ? - ? WHERE user_id = ? AND month = ?')->execute([$actual, $booked, life_os_user_id(), $month]);
}
