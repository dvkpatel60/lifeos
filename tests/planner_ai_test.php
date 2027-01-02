<?php

declare(strict_types=1);

// The planner's use of a saved AI provider against in-memory SQLite; no config.php, network or real key is used.
putenv('LIFEOS_SECRET_KEY=planner-test-only-key');
require_once dirname(__DIR__) . '/lib/planner_ai.php';
require_once dirname(__DIR__) . '/lib/ai_tools.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE ai_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, provider TEXT NOT NULL, base_url TEXT NOT NULL DEFAULT '', model TEXT NOT NULL, secret TEXT NULL, active INTEGER NOT NULL DEFAULT 0, UNIQUE (user_id, provider, base_url))");
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL DEFAULT 1, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$db->exec('CREATE TABLE ai_spending (user_id INTEGER NOT NULL, month TEXT NOT NULL, scope TEXT NOT NULL, spent_micros INTEGER NOT NULL, PRIMARY KEY (user_id, month, scope))');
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
$spent = static fn (string $feature = 'planner') => ai_spent($db, 'feature:' . $feature);
$provider = static fn (string $name) => ai_spent($db, ai_provider_scope(array_column(ai_settings_rows($db), null, 'provider')[$name]));
$state = static fn (string $feature) => ai_settings_view($db)['features'][$feature]['state'];
$feature = static fn (string $name, array $change) => ai_feature_save($db, ['feature' => $name] + $change);
$chat = static fn (?callable $client) => ai_complete(ai_feature_config($db, 'chat', $client), 's', 'p');

// Switches.
as_user(1);
check(array_map(static fn ($item) => $item['enabled'], ai_settings_view($db)['features']) === ['chat' => true, 'mail' => true, 'finance' => true, 'planner' => false], 'Only planning starts switched off');
check($call('', [])['state'] === 'off' && $state('chat') === 'no_provider' && ai_feature_config($db, 'chat') === null, 'Nothing works without a provider');
fails(fn () => $call('ask', $ask, $http([])), 409, 'ai_off', 'Nothing is sent while planning is off');
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'big', 'key' => 'sk-router', 'baseUrl' => AI_OPENROUTER]);
$router = ai_settings_view($db)['connections'][0]['id'];
foreach (['chat', 'mail', 'finance'] as $name) {
    $feature($name, ['enabled' => false]);
    fails(fn () => ai_feature_config($db, $name, $http([])), 409, 'ai_off', "$name sends nothing while it is off");
    check($state($name) === 'off', "$name shows that it is off");
    $feature($name, ['enabled' => true]);
    check($state($name) === 'ready', "$name works again");
}
foreach ([['enabled' => 'yes'], ['limit' => -1], ['limit' => '5'], ['limit' => 1001]] as $change) fails(fn () => $feature('chat', $change), 422, 'validation_error', 'Refuses ' . json_encode($change));
fails(fn () => $feature('planner', ['limit' => null]), 422, 'limit_required', 'Planning always has a limit');
fails(fn () => $feature('other', ['enabled' => true]), 422, 'validation_error', 'Unknown features do not exist');
fails(fn () => ai_provider_limit_save($db, ['id' => 99, 'limit' => 1]), 404, 'not_found', 'Only saved providers have a limit');

// Without a limit nothing is booked or looked up, but a reported cost still counts.
$sent = [];
check($chat($http($answer(['cost' => 0.003]))) === 'Hi' && count($sent) === 1 && $spent('chat') === 3000 && $provider('openai_compatible') === 3000, 'OpenRouter reports what a request cost');
check($sent[0]['body']['usage'] === ['include' => true] && $sent[0]['body']['max_tokens'] === AI_MAX_REPLY_TOKENS, 'The request asks for its cost');
$chat($http($answer(['prompt_tokens' => 10, 'completion_tokens' => 10])));
check($spent('chat') === 3000, 'An unknown cost is not guessed');

// Empty objects in a tool must arrive as objects.
$tools = [['name' => 'x', 'description' => 'x', 'parameters' => ['type' => 'object', 'properties' => new stdClass()]]];
$raw = '';
ai_tool_step(ai_feature_config($db, 'chat', static function ($method, $url, $headers, $body) use (&$raw, $answer) { $raw = $body; return ['status' => 200, 'body' => json_encode($answer([]))]; }), 's', [['role' => 'user', 'text' => 'p']], $tools);
check(str_contains($raw, '"properties":{}'), 'Tools reach the provider unchanged');

// Who may plan.
$feature('planner', ['enabled' => true, 'limit' => 1]);
ai_prices_refresh($db, $catalog);
check(array_diff_key($call('', []), ['shopping' => 1, 'records' => 1]) == ['state' => 'ready', 'research' => true, 'region' => '', 'spent' => 0.0, 'limit' => 1.0], 'Planning can start');
check(!str_contains(json_encode(ai_settings_view($db)) . json_encode($call('', [])), 'sk-router'), 'The key is never shown');
foreach ([null, ['name' => 'Codex', 'scopes' => AGENT_SCOPES]] as $other) {
    foreach (['', 'ask', 'search'] as $action) fails(fn () => planner_api($db, $action === '' ? 'GET' : 'POST', $action, $ask, $other, $http([])), 403, 'scope_required', 'Only a token made for it may use the AI');
}
fails(fn () => $call('spend', []), 404, 'not_found', 'Unknown actions do not exist');

// What a request looks like and what it costs.
$sent = [];
check($call('ask', $ask, $http($answer(['prompt_tokens' => 1000, 'completion_tokens' => 500, 'cost' => 0.002]))) === ['text' => 'Hi'], 'The answer comes back');
check(count($sent) === 1 && $sent[0]['body']['model'] === 'big' && $sent[0]['body']['max_tokens'] === PLANNER_MAX_TOKENS && $sent[0]['headers'] === ['Authorization: Bearer sk-router'], 'The saved key and the chosen model are used, and the price is not looked up again');
check($spent() === 2000 && $provider('openai_compatible') === 5000, 'The reported cost replaces the booking, for the feature and for the provider');
$call('ask', $ask, $http($answer(['prompt_tokens' => 1000, 'completion_tokens' => 500])));
check($spent() === 5000, 'Without a reported cost, the tokens count');
fails(fn () => $call('ask', $ask, $http(['error' => ['message' => 'Bad key sk-router']], 401)), 502, 'ai_failed', 'A refusal is explained');
check($spent() === 5000, 'A refused request costs nothing');
try { $call('ask', $ask, static fn () => throw new AiException('Could not reach the AI provider.')); } catch (ApiException) {}
$booked = $spent() - 5000;
check($booked > PLANNER_MAX_TOKENS * 4 && $booked < PLANNER_MAX_TOKENS * 4 + 1000, 'A lost answer may have been charged, so its booking stays');

// Live pages.
$sent = [];
$page = ['choices' => [['message' => ['content' => 'x', 'annotations' => [['type' => 'url_citation', 'url_citation' => ['url' => 'https://a.example', 'title' => 'T', 'content' => 'C']], ['type' => 'file']]]]]];
$before = $spent();
check($call('search', ['phrase' => 'desk', 'domains' => ['a.example']], $http($page + ['usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5]])) === ['pages' => [['url' => 'https://a.example', 'title' => 'T', 'text' => 'C']]], 'A search returns pages');
check($spent() - $before > PLANNER_SEARCH_MICROS + PLANNER_SEARCH_BYTES / 2, 'Without a reported cost, the booking of a search stays');
check($sent[0]['body']['messages'] === [['role' => 'user', 'content' => 'desk']] && $sent[0]['body']['plugins'][0]['include_domains'] === ['a.example'], 'The search engine sees only the phrase');
$before = $spent();
$call('search', ['phrase' => 'deadline'], $http($page + ['usage' => ['cost' => 0.02]]));
check(!isset($sent[1]['body']['plugins'][0]['include_domains']) && $spent() === $before + 20000, 'A search may cover the whole web');
foreach ([['phrase' => ''], ['phrase' => 'x', 'domains' => ['https://x']], ['phrase' => 'x', 'domains' => 'a.example']] as $body) fails(fn () => $call('search', $body, $http([])), 422, 'validation_error', 'Refuses ' . json_encode($body));
planner_save($db, ['research' => false, 'region' => 'Testland']);
check($call('', [])['research'] === false && $call('', [])['region'] === 'Testland', 'Research can be switched off');
planner_save($db, ['research' => false, 'stores' => ['https://www.Alpha.example/ca/', 'alpha.example/ca', 'beta.example']]);
check($call('', [])['shopping'] === ['region' => '', 'currency' => LIFE_OS_CURRENCY, 'stores' => [['name' => 'alpha.example/ca', 'domain' => 'alpha.example/ca'], ['name' => 'beta.example', 'domain' => 'beta.example']]], 'The planner gets the stores and the currency');
foreach ([['stores' => 'x'], ['stores' => ['nonsense']], ['stores' => array_fill(0, 13, 'a.example')]] as $body) fails(fn () => planner_save($db, ['research' => true] + $body), 422, 'validation_error', 'Refuses ' . json_encode($body));
fails(fn () => $call('search', ['phrase' => 'desk'], $http([])), 409, 'research_off', 'No search while research is off');
planner_save($db, ['research' => true]);

// One step of an agent: the model chooses, the planner acts.
$tool = ['name' => 'look_up', 'description' => 'd', 'parameters' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]];
$first = [['role' => 'user', 'text' => '{}']];
$chosen = ['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'look_up', 'arguments' => '{"q":"x"}']]]]]], 'usage' => ['total_tokens' => 12, 'cost' => 0.0001]];
$sent = [];
$step = $call('step', ['system' => 's', 'messages' => $first, 'tools' => [$tool]], $http($chosen));
check($step['calls'] === [['id' => 'c1', 'name' => 'look_up', 'input' => ['q' => 'x']]] && $step['tokens'] === 12 && $sent[0]['body']['max_tokens'] === PLANNER_MAX_TOKENS, 'A step returns the calls of the model');
$call('step', ['system' => 's', 'messages' => [...$first, ['role' => 'assistant', 'raw' => $step['raw']], ['role' => 'tools', 'results' => [['id' => 'c1', 'name' => 'look_up', 'content' => ['found' => []]]]]], 'tools' => [$tool]], $http($chosen));
check($sent[1]['body']['messages'][3] === ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => '{"found":[]}'], 'Results go back to the model');
fails(fn () => $call('step', ['system' => 's', 'messages' => $first, 'tools' => [$tool]], $http(['error' => 'no tools'], 404)), 409, 'tools_unsupported', 'A model without tools is recognised');
foreach ([['messages' => []], ['messages' => [['role' => 'system', 'text' => 'x']]], ['messages' => [['role' => 'assistant', 'raw' => []]]], ['tools' => [['name' => 'x']]], ['messages' => [['role' => 'user', 'text' => str_repeat('x', PLANNER_STEP_BYTES)]]]] as $bad) fails(fn () => $call('step', $bad + ['system' => 's', 'messages' => $first, 'tools' => [$tool]], $http([])), 422, 'validation_error', 'Refuses ' . substr(json_encode($bad), 0, 60));
fails(fn () => $call('step', [], $http([]), ['name' => 'Other', 'scopes' => ['todos:read', 'todos:agent']]), 403, 'scope_required', 'Other agents cannot use it');

// Records, as short summaries.
$save = static fn (string $key, array $value) => $db->prepare('REPLACE INTO app_state (user_id, state_key, state_value) VALUES (?, ?, ?)')->execute([life_os_user_id(), $key, json_encode($value)]);
$save('daramd_periods_v1', ['Current' => ['incomes' => [['amount' => 1000]], 'expenses' => [['amount' => 30, 'categoryId' => 'clothing', 'description' => 'A secret gift']], 'categories' => [['id' => 'clothing', 'label' => 'Clothing', 'target' => 150], ['id' => 'food', 'label' => 'Food', 'target' => 0, 'unlimited' => true]]]]);
$budget = $call('records', ['kind' => 'budget']);
check($budget['categories'] == [['category' => 'Clothing', 'limit' => 150, 'left' => 120.0]] && $budget['left_of_income'] == 970 && !str_contains(json_encode($budget), 'secret'), 'The budget has totals, never single expenses');
$near = (new DateTimeImmutable('+3 days'))->format('Y-m-d');
$save('edi_todos_v1', ['tasks' => [['id' => 'a', 'title' => 'Party', 'notes' => 'private note', 'due' => $near, 'done' => false], ['id' => 'b', 'title' => 'Done', 'due' => $near, 'done' => true], ['id' => 'c', 'title' => 'Far', 'due' => '2099-01-01', 'done' => false]]]);
$save('edi_goals_v1', ['goals' => [['id' => 'g', 'title' => 'Run 10 km', 'deadline' => $near, 'notes' => 'private note'], ['id' => 'h', 'title' => 'Old', 'status' => 'archived', 'deadline' => $near]]]);
$schedule = $call('records', ['kind' => 'schedule']);
check(array_column($schedule['due'], 'title') === ['Party', 'Run 10 km'] && !str_contains(json_encode($schedule), 'private'), 'The schedule has open titles and dates only');
check($call('records', ['kind' => 'goals']) === ['goals' => [['title' => 'Run 10 km', 'deadline' => $near]]], 'Open goals');
fails(fn () => $call('records', ['kind' => 'notes']), 422, 'validation_error', 'Notes are not available');
planner_save($db, ['research' => true, 'records' => false]);
fails(fn () => $call('records', ['kind' => 'budget']), 409, 'records_off', 'The user can keep records out');
planner_save($db, ['research' => true]);

// A limit holds before anything is sent, also for requests at the same moment.
$db->exec("UPDATE ai_spending SET spent_micros = 980000 WHERE scope = 'feature:planner'");
check($call('', [])['state'] === 'limit', 'No plan starts without room for a whole one');
$sent = [];
$during = null;
$call('ask', $ask, $http(function () use (&$during, $call, $ask, $http, $answer) {
    try { $call('ask', $ask, $http($answer(['cost' => 0]))); } catch (ApiException $error) { $during = $error->errorCode; }
    return $answer(['cost' => 0.001]);
}));
check($during === 'ai_limit' && count($sent) === 1 && $spent() === 981000, 'A second request cannot use money that is booked');

// The limit of a provider covers every feature that uses it.
ai_provider_limit_save($db, ['id' => $router, 'limit' => 2]);
$db->exec("UPDATE ai_spending SET spent_micros = 1999999 WHERE scope LIKE 'provider:%'");
$before = $spent('chat');
$sent = [];
fails(fn () => $chat($http([])), 409, 'ai_limit', 'Chat stops at the limit of its provider');
check($sent === [] && $spent('chat') === $before && $state('chat') === 'limit' && $state('mail') === 'limit', 'Nothing is sent or booked, and every feature shows it');
$db->exec("UPDATE ai_spending SET month = '2000-01'");
check($spent() === 0 && $call('', [])['state'] === 'ready' && $state('chat') === 'ready', 'Each month starts again');
ai_settings_remove($db, ['id' => $router]);
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'big', 'key' => 'sk-router', 'baseUrl' => AI_OPENROUTER]);
$router = ai_settings_view($db)['connections'][0]['id'];
check(ai_settings_view($db)['connections'][0]['limit'] === null, 'A provider that is added again starts without the old limit');

// Prices.
$feature('chat', ['limit' => 0]);
ai_settings_choose($db, ['feature' => 'chat', 'id' => $router, 'model' => 'free']);
ai_prices_refresh($db, $catalog);
check($state('chat') === 'ready' && $chat($http($answer(['cost' => 0]))) === 'Hi', 'A free model works with a limit of zero');
ai_settings_choose($db, ['feature' => 'chat', 'id' => $router, 'model' => 'auto']);
ai_prices_refresh($db, $catalog);
check($state('chat') === 'no_price', 'A model without a fixed price cannot keep a limit');
fails(fn () => $chat($http([])), 409, 'ai_price_missing', 'It is refused');
ai_settings_choose($db, ['feature' => 'chat', 'id' => $router, 'model' => 'new']);
fails(fn () => $chat(static fn () => throw new AiException('Could not reach the AI provider.')), 502, 'ai_price_unknown', 'Without a known price nothing is sent');
ai_settings_choose($db, ['feature' => 'planner', 'id' => $router, 'model' => 'free']);
$feature('planner', ['limit' => 0]);
ai_prices_refresh($db, $catalog);
check($call('ask', $ask, $http($answer(['cost' => 0])))['text'] === 'Hi', 'A free model can plan');
fails(fn () => $call('search', ['phrase' => 'desk'], $http([])), 409, 'ai_limit', 'A search still costs money');
$stale = json_decode((new StateStore($db))->raw(AI_PRICES_KEY), true);
$stale[$router]['free']['at'] = 1;
ai_document_save($db, AI_PRICES_KEY, $stale);
$sent = [];
$offline = static fn ($method, ...$rest) => $method === 'GET' ? throw new AiException('Offline') : $http($answer(['cost' => 0]))($method, ...$rest);
check($call('ask', $ask, $offline)['text'] === 'Hi' && count($sent) === 1, 'An older price is used when it cannot be read again');
$feature('planner', ['limit' => 1]);

// Other providers.
ai_settings_save($db, ['provider' => 'gemini', 'model' => 'g', 'key' => 'gk']);
ai_settings_save($db, ['provider' => 'openai', 'model' => 'o', 'key' => 'ok']);
ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'c', 'key' => 'ak']);
$ids = array_column(ai_settings_view($db)['connections'], 'id', 'provider');
ai_settings_choose($db, ['feature' => 'planner', 'id' => $ids['gemini'], 'model' => 'g']);
check($state('planner') === 'needs_price', 'Other providers need their prices for a limit');
fails(fn () => $call('ask', $ask, $http([])), 409, 'ai_price_missing', 'Nothing is sent without them');
foreach ([['input' => 1], ['input' => -1, 'output' => 1], ['input' => '1', 'output' => 1]] as $body) fails(fn () => ai_price_save($db, $body + ['id' => $ids['gemini'], 'model' => 'g']), 422, 'validation_error', 'Refuses ' . json_encode($body));
ai_price_save($db, ['id' => $ids['gemini'], 'model' => 'g', 'input' => 1, 'output' => 2.5]);
check($state('planner') === 'ready' && ai_settings_view($db)['features']['planner']['price'] == ['input' => 1, 'output' => 2.5], 'The prices that were entered are used');
$sent = [];
$call('ask', $ask, $http(['candidates' => [['content' => ['parts' => [['text' => 'Hi']]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10, 'thoughtsTokenCount' => 10]]));
check($sent[0]['body']['generationConfig']['maxOutputTokens'] === PLANNER_MAX_TOKENS && $provider('gemini') === 60, 'Gemini is limited, and its thinking counts');
check($call('', [])['research'] === false, 'Research needs OpenRouter');
$feature('chat', ['limit' => 1]);
ai_settings_choose($db, ['feature' => 'chat', 'id' => $ids['openai'], 'model' => 'o']);
ai_price_save($db, ['id' => $ids['openai'], 'model' => 'o', 'input' => 1, 'output' => 1]);
$chat($http($answer(['prompt_tokens' => 1, 'completion_tokens' => 1])));
check($sent[1]['body']['max_completion_tokens'] === AI_LIMITED_REPLY_TOKENS && !isset($sent[1]['body']['max_tokens']) && $provider('openai') === 2, 'OpenAI gets the limit under its own name');
ai_settings_choose($db, ['feature' => 'chat', 'id' => $ids['anthropic'], 'model' => 'c']);
ai_price_save($db, ['id' => $ids['anthropic'], 'model' => 'c', 'input' => 1, 'output' => 5]);
$chat($http(['content' => [['type' => 'text', 'text' => 'Hi']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]]));
check($provider('anthropic') === 20, 'Claude is counted by its tokens');
$feature('chat', ['limit' => null]);
ai_settings_choose($db, ['feature' => 'chat', 'id' => $ids['openai'], 'model' => 'unlimited']);
$sent = [];
$chat($http($answer([])));
check(!isset($sent[0]['body']['max_completion_tokens']) && !isset($sent[0]['body']['usage']), 'Without a limit, requests stay as they were');

// Accounts are separate, and removing a provider never moves a feature to another one.
as_user(2);
check($state('planner') === 'off' && $spent('chat') === 0, 'Another account has its own settings and spending');
fails(fn () => ai_price_save($db, ['id' => $router, 'model' => 'm', 'input' => 1, 'output' => 1]), 404, 'not_found', 'Another account cannot set prices');
as_user(1);
ai_settings_remove($db, ['id' => $ids['gemini']]);
check($call('', [])['state'] === 'no_provider', 'A removed provider is not replaced by the one in use');
fails(fn () => $call('ask', $ask, $http([])), 409, 'planner_unavailable', 'Nothing is sent without the provider');
ai_settings_choose($db, ['feature' => 'planner', 'id' => null]);
check(ai_settings_view($db)['features']['planner']['model'] === 'c', 'The owner can return it to the default');

// Every key that leaves for a feature goes through the gate.
$uses = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/laravel/app', FilesystemIterator::SKIP_DOTS)) as $file) $uses[] = (string) $file;
foreach ([...$uses, ...glob(dirname(__DIR__) . '/lib/*.php')] as $file) {
    if (in_array(basename($file), ['ai_settings.php', 'ai_usage.php'], true)) continue;
    $code = file_get_contents($file);
    $raw = preg_match_all('/ai_settings_(load|key)\(/', $code);
    check($raw === (basename($file) === 'AssistantChatController.php' ? 1 : 0), basename($file) . ' must use ai_feature_config()');
}

echo "Passed $checks AI feature checks\n";
