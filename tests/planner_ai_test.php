<?php

declare(strict_types=1);

// The planner's use of a saved AI provider against in-memory SQLite; no config.php, network or real key is used.
putenv('LIFEOS_SECRET_KEY=planner-test-only-key');
require_once dirname(__DIR__) . '/lib/planner_ai.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE ai_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, provider TEXT NOT NULL, base_url TEXT NOT NULL DEFAULT '', model TEXT NOT NULL, secret TEXT NULL, active INTEGER NOT NULL DEFAULT 0, UNIQUE (user_id, provider, base_url))");
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL DEFAULT 1, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE planner_spending (user_id INTEGER NOT NULL, month TEXT NOT NULL, spent_micros INTEGER NOT NULL, PRIMARY KEY (user_id, month))');
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, int $status, string $code, string $label): void {
    try { $action(); } catch (ApiException $error) {
        check($error->status === $status && $error->errorCode === $code, $label . ' (got ' . $error->status . ' ' . $error->errorCode . ': ' . $error->getMessage() . ')');
        return;
    }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }

$sent = [];
$http = static function (array|callable $answer, int $status = 200) use (&$sent): callable {
    return static function (string $method, string $url, array $headers, ?string $body) use ($answer, $status, &$sent): array {
        $sent[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode((string) $body, true)];
        return ['status' => $status, 'body' => json_encode(is_callable($answer) ? $answer() : $answer)];
    };
};
$price = static fn (string $id, string $in, string $out) => ['id' => $id, 'pricing' => ['prompt' => $in, 'completion' => $out]];
$catalog = $http(['data' => [$price('big', '0.000001', '0.000004'), $price('free', '0', '0'), $price('auto', '-1', '-1')]]);
$answer = static fn (array $usage) => ['choices' => [['message' => ['content' => 'Hi']]], 'usage' => $usage];
$planner = ['name' => 'Planner', 'scopes' => ['todos:read', 'todos:agent', 'ai:plan']];
$call = static fn (string $action, array $body, ?callable $client = null, ?array $agent = null) => planner_api($db, $action === '' ? 'GET' : 'POST', $action, $body, $agent ?? $planner, $client);
$ask = ['system' => 'Rules', 'prompt' => '{"todo":"x"}'];

as_user(1);
check(planner_view($db)['state'] === 'off' && $call('', [])['state'] === 'off', 'Planning is off until the owner turns it on');
fails(fn () => $call('ask', $ask, $http([])), 409, 'planner_off', 'Nothing is sent while it is off');

ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'chat-model', 'key' => 'sk-router', 'baseUrl' => PLANNER_OPENROUTER]);
$router = ai_settings_view($db)['connections'][0]['id'];
$valid = ['enabled' => true, 'connection' => $router, 'model' => 'big', 'limit' => 1, 'research' => true, 'region' => 'Testland'];
foreach ([['limit' => null], ['limit' => -1], ['limit' => '5'], ['connection' => 99], ['connection' => null], ['model' => ''], ['model' => 'unknown'], ['model' => 'auto'], ['enabled' => 'yes'], ['spent' => 0]] as $change) {
    try { planner_save($db, $change + $valid, $catalog); $refused = false; } catch (ApiException $error) { $refused = in_array($error->status, [404, 422], true); }
    check($refused, 'Refuses ' . json_encode($change));
}
check(planner_settings($db)['enabled'] === false, 'A refused change saves nothing');
$view = planner_save($db, $valid, $catalog);
check($view['state'] === 'ready' && $view['price_input'] == 1 && $view['price_output'] == 4 && $view['spent'] == 0, 'OpenRouter prices are looked up');
check(!str_contains(json_encode($view) . json_encode($call('', [])), 'sk-router'), 'The key is never shown');

// Who may spend.
foreach ([null, ['name' => 'Codex', 'scopes' => AGENT_SCOPES]] as $other) {
    foreach (['', 'ask', 'search'] as $action) fails(fn () => planner_api($db, $action === '' ? 'GET' : 'POST', $action, $ask, $other, $http([])), 403, 'scope_required', 'Only a token made for it may use the AI');
}
fails(fn () => $call('spend', []), 404, 'not_found', 'Unknown actions do not exist');

// What a request looks like and what it costs.
$sent = [];
check($call('ask', $ask, $http($answer(['prompt_tokens' => 1000, 'completion_tokens' => 500, 'cost' => 0.002]))) === ['text' => 'Hi'], 'The answer comes back');
check($sent[0]['body']['model'] === 'big' && $sent[0]['body']['max_tokens'] === PLANNER_MAX_TOKENS && $sent[0]['headers'] === ['Authorization: Bearer sk-router'], 'The saved key and the chosen model are used, with a limit on the answer');
check(planner_spent($db) === 2000, 'The reported cost replaces the booking');
$call('ask', $ask, $http($answer(['prompt_tokens' => 1000, 'completion_tokens' => 500])));
check(planner_spent($db) === 5000, 'Without a reported cost, the tokens count');
fails(fn () => $call('ask', $ask, $http(['error' => ['message' => 'Bad key sk-router']], 401)), 502, 'ai_failed', 'A refusal is explained');
check(planner_spent($db) === 5000, 'A refused request costs nothing');
try { $call('ask', $ask, static fn () => throw new AiException('Could not reach the AI provider.')); } catch (ApiException) {}
$booked = planner_spent($db) - 5000;
check($booked > PLANNER_MAX_TOKENS * 4 && $booked < PLANNER_MAX_TOKENS * 4 + 1000, 'A lost answer may have been charged, so its booking stays');

// Live pages.
$sent = [];
$page = ['choices' => [['message' => ['content' => 'x', 'annotations' => [['type' => 'url_citation', 'url_citation' => ['url' => 'https://a.example', 'title' => 'T', 'content' => 'C']], ['type' => 'file']]]]]];
$before = planner_spent($db);
check($call('search', ['phrase' => 'desk', 'domains' => ['a.example']], $http($page + ['usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5]])) === ['pages' => [['url' => 'https://a.example', 'title' => 'T', 'text' => 'C']]], 'A search returns pages');
check(planner_spent($db) - $before > PLANNER_SEARCH_MICROS + PLANNER_SEARCH_BYTES / 2, 'Without a reported cost, the booking of a search stays');
check($sent[0]['body']['messages'] === [['role' => 'user', 'content' => 'desk']] && $sent[0]['body']['plugins'][0]['include_domains'] === ['a.example'], 'The search engine sees only the phrase');
$before = planner_spent($db);
$call('search', ['phrase' => 'deadline'], $http($page + ['usage' => ['cost' => 0.02]]));
check(!isset($sent[1]['body']['plugins'][0]['include_domains']) && planner_spent($db) === $before + 20000, 'A search may cover the whole web');
foreach ([['phrase' => ''], ['phrase' => 'x', 'domains' => ['https://x']], ['phrase' => 'x', 'domains' => 'a.example']] as $body) fails(fn () => $call('search', $body, $http([])), 422, 'validation_error', 'Refuses ' . json_encode($body));
planner_save($db, ['research' => false] + $valid, $catalog);
check($call('', [])['research'] === false, 'Research can be switched off');
fails(fn () => $call('search', ['phrase' => 'desk'], $http([])), 409, 'research_off', 'No search while research is off');

// The limit holds before anything is sent, also for requests at the same moment.
$db->exec('UPDATE planner_spending SET spent_micros = 980000');
planner_save($db, $valid, $catalog);
check($call('', [])['state'] === 'limit', 'No plan starts without room for a whole one');
$sent = [];
$during = null;
$call('ask', $ask, $http(function () use (&$during, $call, $ask, $http, $answer) {
    try { $call('ask', $ask, $http($answer(['cost' => 0]))); } catch (ApiException $error) { $during = $error->errorCode; }
    return $answer(['cost' => 0.001]);
}));
check($during === 'planner_limit' && count($sent) === 1 && planner_spent($db) === 981000, 'A second request cannot use money that is booked');
$db->exec('UPDATE planner_spending SET spent_micros = 999999');
fails(fn () => $call('ask', $ask, $http([])), 409, 'planner_limit', 'The limit stops a request');
check(count($sent) === 1, 'Nothing was sent past the limit');
$db->exec("UPDATE planner_spending SET month = '2000-01'");
check(planner_spent($db) === 0 && $call('', [])['state'] === 'ready', 'Each month starts again');

// Free models need no budget.
planner_save($db, ['model' => 'free', 'limit' => 0] + $valid, $catalog);
check($call('', [])['state'] === 'ready' && $call('ask', $ask, $http($answer(['cost' => 0])))['text'] === 'Hi' && planner_spent($db) === 0, 'A free model works with a limit of zero');
fails(fn () => $call('search', ['phrase' => 'desk'], $http([])), 409, 'planner_limit', 'A search still costs money');

// Other providers.
ai_settings_save($db, ['provider' => 'gemini', 'model' => 'g', 'key' => 'gk']);
ai_settings_save($db, ['provider' => 'openai', 'model' => 'o', 'key' => 'ok']);
$ids = array_column(ai_settings_view($db)['connections'], 'id', 'provider');
fails(fn () => planner_save($db, ['connection' => $ids['gemini'], 'model' => 'g'] + $valid), 422, 'validation_error', 'Other providers need a price');
planner_save($db, ['connection' => $ids['gemini'], 'model' => 'g', 'price_input' => 1, 'price_output' => 2.5] + $valid);
$sent = [];
$call('ask', $ask, $http(['candidates' => [['content' => ['parts' => [['text' => 'Hi']]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10, 'thoughtsTokenCount' => 10]]));
check($sent[0]['body']['generationConfig']['maxOutputTokens'] === PLANNER_MAX_TOKENS && planner_spent($db) === 60, 'Gemini is limited, and its thinking counts');
check($call('', [])['research'] === false, 'Research needs OpenRouter');
planner_save($db, ['connection' => $ids['openai'], 'model' => 'o', 'price_input' => 1, 'price_output' => 1] + $valid);
$call('ask', $ask, $http($answer(['prompt_tokens' => 1, 'completion_tokens' => 1])));
check($sent[1]['body']['max_completion_tokens'] === PLANNER_MAX_TOKENS && !isset($sent[1]['body']['max_tokens']), 'OpenAI gets the limit under its own name');

// Accounts are separate, and removing the provider or switching off stops everything.
as_user(2);
check(planner_view($db)['state'] === 'off' && planner_spent($db) === 0, 'Another account has its own settings and spending');
fails(fn () => planner_save($db, $valid, $catalog), 404, 'not_found', 'Another account cannot use the provider');
as_user(1);
ai_settings_remove($db, ['id' => $ids['openai']]);
check($call('', [])['state'] === 'no_provider', 'A removed provider is not replaced by another one');
fails(fn () => $call('ask', $ask, $http([])), 409, 'planner_unavailable', 'Nothing is sent without the provider');
$off = planner_save($db, ['enabled' => false]);
check($off['state'] === 'off' && $off['limit'] == 1, 'Switching off needs nothing else and keeps the rest');

echo "Passed $checks planner AI checks\n";
