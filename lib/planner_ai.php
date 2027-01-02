<?php

declare(strict_types=1);

require_once __DIR__ . '/agent_tokens.php';
require_once __DIR__ . '/ai_settings.php';
require_once __DIR__ . '/ai_tools.php';
require_once __DIR__ . '/finance.php';

/** Lets the planner use an AI provider saved in LifeOS. The key never leaves the server; ai_usage.php keeps the limits. */
const PLANNER_KEY = 'planner_settings';
const PLANNER_DEFAULTS = ['research' => true, 'region' => '', 'stores' => [], 'records' => true];
/** With the brands' own stores, a search stays below its 20 domains. */
const PLANNER_STORES = 12;
const PLANNER_DOMAIN = '~^[a-z0-9-]+(\.[a-z0-9-]+)+(/[a-z0-9_-]+)*$~D';
const PLANNER_MAX_TOKENS = 4000;
const PLANNER_STEP_BYTES = 400000;
/** OpenRouter: 0.007 USD per Exa search with up to 10 results, and excerpts of about 4,000 characters per result. */
const PLANNER_SEARCH_RESULTS = 8;
const PLANNER_SEARCH_MICROS = 10000;
const PLANNER_SEARCH_BYTES = PLANNER_SEARCH_RESULTS * 8000;

function planner_settings(PDO $db): array
{
    return array_intersect_key((new StateStore($db))->get(PLANNER_KEY, []), PLANNER_DEFAULTS) + PLANNER_DEFAULTS;
}

/** Live pages come from OpenRouter's web search; other providers plan without them. */
function planner_can_search(PDO $db, array $settings): bool
{
    return $settings['research'] && (ai_settings_for($db, 'planner')[0]['base_url'] ?? '') === AI_OPENROUTER;
}

function planner_save(PDO $db, array $body): void
{
    if (!is_bool($body['research'] ?? null)) throw new ApiException(422, 'validation_error', 'research must be true or false.');
    if (!is_bool($body['records'] ?? true)) throw new ApiException(422, 'validation_error', 'records must be true or false.');
    $stores = [];
    foreach (api_list($body['stores'] ?? [], 'stores', PLANNER_STORES) as $store) {
        // People paste addresses, so only the store itself is kept.
        $domain = preg_replace('~^(https?://)?(www\.)?|/+$~', '', strtolower(api_text($store, 'stores', 200, true)));
        if (!preg_match(PLANNER_DOMAIN, $domain)) throw new ApiException(422, 'validation_error', 'Write each store as an address, such as sportchek.ca.');
        $stores[] = $domain;
    }
    ai_document_save($db, PLANNER_KEY, ['research' => $body['research'], 'region' => api_text($body['region'] ?? '', 'region', 80), 'stores' => array_values(array_unique($stores)), 'records' => $body['records'] ?? true]);
}

function planner_api(PDO $db, string $method, string $action, array $body, ?array $agent, ?callable $http = null): array
{
    // Not even the full-access token may spend: this needs a token that was made for it.
    if (!in_array(AGENT_AI_SCOPE, $agent['scopes'] ?? [], true)) throw new ApiException(403, 'scope_required', 'This token cannot use your AI provider. Add an agent with access to plan with your AI.');
    $settings = planner_settings($db);
    if ($action === '') {
        api_method(['GET'], $method);
        return ['state' => ai_feature_state($db, 'planner'), 'research' => planner_can_search($db, $settings), 'region' => $settings['region'], 'records' => $settings['records'],
            'shopping' => ['region' => $settings['region'], 'currency' => (new StateStore($db))->raw('edi_currency_v1') ?: LIFE_OS_CURRENCY, 'stores' => array_map(static fn ($domain) => ['name' => $domain, 'domain' => $domain], $settings['stores'])],
            'spent' => ai_spent($db, 'feature:planner') / 1e6, 'limit' => ai_controls($db)['features']['planner']['limit']];
    }
    if ($action === 'context') {
        require_once __DIR__ . '/about_you.php';
        api_method(['POST'], $method);
        api_fields($body, ['todo_id', 'dimension_id']);
        // What the user wrote only leaves while planning may run.
        if (ai_feature_state($db, 'planner') !== 'ready') throw new ApiException(409, 'planner_unavailable', 'The planner is not ready.');
        return about_context($db, new StateStore($db), api_text($body['todo_id'] ?? null, 'todo_id', 128, true), $body['dimension_id'] ?? null);
    }
    if ($action === 'records') {
        require_once __DIR__ . '/planner_records.php';
        api_method(['POST'], $method);
        api_fields($body, ['kind']);
        if (!$settings['records']) throw new ApiException(409, 'records_off', 'The planner may not look at these records.');
        if (ai_feature_state($db, 'planner') !== 'ready') throw new ApiException(409, 'planner_unavailable', 'The planner is not ready.');
        return planner_records($db, new StateStore($db), $body['kind'] ?? null);
    }
    if (!in_array($action, ['ask', 'search', 'step'], true)) throw new ApiException(404, 'not_found', 'API route not found.');
    api_method(['POST'], $method);
    try {
        $config = ai_feature_config($db, 'planner', $http, $action === 'search' ? 200 : PLANNER_MAX_TOKENS)
            ?? throw new ApiException(409, 'planner_unavailable', 'The planner has no AI provider. Choose one in Settings, AI features.');
        return match ($action) {
            'ask' => planner_ask($config, $body),
            'step' => planner_step($config, $body),
            'search' => planner_search($db, $settings, $config, $body),
        };
    } catch (AiException $error) {
        throw new ApiException(502, 'ai_failed', $error->getMessage());
    }
}

function planner_ask(array $config, array $body): array
{
    api_fields($body, ['system', 'prompt']);
    return ['text' => ai_complete($config, api_text($body['system'] ?? null, 'system', 20000, true), api_text($body['prompt'] ?? null, 'prompt', 200000, true))];
}

/** One step of an agent that runs in the planner. Its tools run there too: this only passes the model's choice on. */
function planner_step(array $config, array $body): array
{
    api_fields($body, ['system', 'messages', 'tools']);
    $messages = api_list($body['messages'] ?? null, 'messages', 60);
    foreach ($messages as $index => $message) {
        $valid = is_array($message) && match ($message['role'] ?? null) {
            'user' => is_string($message['text'] ?? null),
            'assistant' => $index > 0 && is_array($message['raw'] ?? null),
            'tools' => $index > 0 && is_array($message['results'] ?? null) && !array_filter($message['results'], static fn ($result) => !is_string($result['id'] ?? null) || !is_string($result['name'] ?? null) || !is_array($result['content'] ?? null)),
            default => false,
        };
        if (!$valid) throw new ApiException(422, 'validation_error', 'messages must come from an earlier step.');
    }
    if (!$messages || strlen(ai_json($messages)) > PLANNER_STEP_BYTES) throw new ApiException(422, 'validation_error', 'messages are missing or too long.');
    $tools = api_list($body['tools'] ?? null, 'tools', 12);
    foreach ($tools as $tool) if (!is_string($tool['name'] ?? null) || !is_string($tool['description'] ?? null) || empty($tool['parameters']['properties'])) throw new ApiException(422, 'validation_error', 'Each tool needs a name, a description and parameters.');
    try {
        $step = ai_tool_step($config, api_text($body['system'] ?? null, 'system', 20000, true), $messages, $tools);
    } catch (AiException $error) {
        // On the first step these mean that the model or server does not take tools.
        if (count($messages) === 1 && in_array($error->getCode(), [400, 404, 422, 501], true)) throw new ApiException(409, 'tools_unsupported', 'This model cannot use tools.');
        throw $error;
    }
    return array_intersect_key($step, ['calls' => 1, 'raw' => 1, 'tokens' => 1]);
}

/** The phrase is the whole message, because the search engine receives the message. */
function planner_search(PDO $db, array $settings, array $config, array $body): array
{
    api_fields($body, ['phrase', 'domains']);
    if (!planner_can_search($db, $settings)) throw new ApiException(409, 'research_off', 'Looking things up is switched off.');
    $domains = api_list($body['domains'] ?? [], 'domains', 20);
    foreach ($domains as $domain) if (!is_string($domain) || !preg_match(PLANNER_DOMAIN, $domain)) throw new ApiException(422, 'validation_error', 'domains must be a list of domains.');
    $request = ['model' => $config['model'], 'messages' => [['role' => 'user', 'content' => api_text($body['phrase'] ?? null, 'phrase', 200, true)]],
        'plugins' => [['id' => 'web', 'engine' => 'exa', 'max_results' => PLANNER_SEARCH_RESULTS] + ($domains ? ['include_domains' => $domains] : [])]];
    $send = static fn (string $method, string $url, array $headers, ?string $json): array => $config['send']($method, $url, $headers, $json, PLANNER_SEARCH_MICROS, PLANNER_SEARCH_BYTES);
    $data = ai_call($send, 'POST', AI_OPENROUTER . '/chat/completions', ['Authorization: Bearer ' . $config['key']], json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $config['key']);
    $pages = [];
    foreach ((array) ($data['choices'][0]['message']['annotations'] ?? []) as $item) {
        if (($item['type'] ?? '') !== 'url_citation') continue;
        $page = $item['url_citation'] ?? [];
        $pages[] = ['url' => (string) ($page['url'] ?? ''), 'title' => (string) ($page['title'] ?? ''), 'text' => (string) ($page['content'] ?? '')];
    }
    return ['pages' => $pages];
}
