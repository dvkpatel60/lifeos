<?php

declare(strict_types=1);

// Connected AI providers against in-memory SQLite; no config.php, network or real key is used.
putenv('LIFEOS_SECRET_KEY=ai-settings-test-only-key');
require_once dirname(__DIR__) . '/lib/ai_settings.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE ai_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, provider TEXT NOT NULL, base_url TEXT NOT NULL DEFAULT '', model TEXT NOT NULL, secret TEXT NULL, active INTEGER NOT NULL DEFAULT 0, UNIQUE (user_id, provider, base_url))");
$db->exec('CREATE TABLE ai_spending (user_id INTEGER NOT NULL, month TEXT NOT NULL, scope TEXT NOT NULL, spent_micros INTEGER NOT NULL, PRIMARY KEY (user_id, month, scope))');
$db->exec('CREATE TABLE app_state (user_id INTEGER NOT NULL DEFAULT 1, state_key TEXT NOT NULL, state_value TEXT NOT NULL, PRIMARY KEY (user_id, state_key))');
$checks = 0;
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException('FAIL: ' . $label); $checks++; }
function fails(callable $action, int $status, string $label): void {
    try { $action(); } catch (ApiException $error) {
        check($error->status === $status, $label . ' (got ' . $error->status . ': ' . $error->getMessage() . ')');
        return;
    }
    throw new RuntimeException('FAIL: expected error: ' . $label);
}
function as_user(int $id): void { $GLOBALS['life_os_request_user_id'] = $id; }
$row = static fn (int $user) => $db->query('SELECT * FROM ai_connections WHERE active = 1 AND user_id = ' . $user)->fetch() ?: null;

as_user(1);
check(ai_settings_load($db, 'chat') === null, 'A new account has no AI configuration');
$view = ai_settings_view($db);
check($view['provider'] === '' && $view['model'] === '' && $view['hasKey'] === false, 'The empty view is explicit');
check(array_column($view['providers'], 'id') === ['anthropic', 'openai', 'gemini', 'openai_compatible'], 'All four providers are offered');

// Saving, encryption at rest and what the browser may see.
ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => 'sk-owner-secret']);
check(ai_settings_load($db, 'chat') === ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => 'sk-owner-secret', 'baseUrl' => ''], 'Saved settings load for a provider call');
check(str_starts_with($row(1)['secret'], 'v1:') && !str_contains(json_encode($row(1)), 'sk-owner-secret'), 'The key is encrypted at rest');
$view = ai_settings_view($db);
check($view['hasKey'] === true && !str_contains(json_encode($view), 'sk-owner') && !str_contains(json_encode($view), $row(1)['secret']), 'The view returns neither the key nor its ciphertext');

// A blank key keeps the saved one only for the same destination.
ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-other', 'key' => '']);
check(ai_settings_load($db, 'chat')['key'] === 'sk-owner-secret' && ai_settings_load($db, 'chat')['model'] === 'claude-other', 'Changing only the model keeps the key');
fails(fn () => ai_settings_save($db, ['provider' => 'openai', 'model' => 'gpt-test', 'key' => '']), 422, 'Another provider requires its own key');
check(ai_settings_load($db, 'chat')['provider'] === 'anthropic', 'A rejected change leaves the saved settings alone');
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'm', 'key' => 'compat-key', 'baseUrl' => 'https://one.example.org/v1/']);
check(ai_settings_load($db, 'chat')['baseUrl'] === 'https://one.example.org/v1', 'The address is normalized');
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'm2', 'key' => '', 'baseUrl' => 'https://one.example.org/v1']);
check(ai_settings_load($db, 'chat')['key'] === 'compat-key', 'The same address keeps the key');
fails(fn () => ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'm', 'key' => '', 'baseUrl' => 'https://two.example.org/v1']), 422, 'Changing address requires a new key');
fails(fn () => ai_settings_connection($db, ['provider' => 'openai_compatible', 'key' => '', 'baseUrl' => 'https://two.example.org/v1']), 422, 'Listing models never sends the saved key to another address');
check(ai_settings_connection($db, ['provider' => 'openai_compatible', 'key' => '', 'baseUrl' => 'https://one.example.org/v1'])['key'] === 'compat-key', 'Listing models can reuse the saved key for its own address');

// Validation.
fails(fn () => ai_settings_save($db, ['provider' => 'unknown', 'model' => 'm', 'key' => 'k']), 422, 'Unknown provider');
fails(fn () => ai_settings_save($db, ['provider' => 'openai', 'model' => 'bad model', 'key' => 'k']), 422, 'Invalid model');
fails(fn () => ai_settings_save($db, ['provider' => 'openai', 'model' => 'm', 'key' => "k\r\nX-Injected: 1"]), 422, 'Header injection in the key');
fails(fn () => ai_settings_save($db, ['provider' => 'openai', 'model' => 'm', 'key' => ['k']]), 422, 'Non-text key');
foreach (['http://example.org/v1', 'https://user:pass@example.org/v1', 'https://2130706433/v1', 'https://localdomain/v1', ''] as $address) {
    fails(fn () => ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'm', 'key' => 'k', 'baseUrl' => $address]), 422, 'Rejected address: ' . $address);
}
ai_settings_save($db, ['provider' => 'openai', 'model' => 'gpt-test', 'key' => 'sk-second', 'baseUrl' => 'https://ignored.example.org']);
check(ai_settings_load($db, 'chat')['baseUrl'] === '', 'Built-in providers never keep a custom address');
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'local', 'key' => '', 'baseUrl' => 'http://localhost:11434/v1']);
check(ai_settings_load($db, 'chat')['key'] === '' && ai_settings_view($db)['hasKey'] === false, 'A local model server needs no key and does not inherit one');

// Accounts are isolated, including when ciphertext is copied between rows.
ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => 'sk-owner-secret']);
as_user(2);
check(ai_settings_load($db, 'chat') === null && ai_settings_view($db)['hasKey'] === false, 'Another account sees nothing');
fails(fn () => ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => '']), 422, 'Another account cannot reuse the saved key');
$db->exec("INSERT INTO ai_connections (user_id, provider, model, secret, active) SELECT 2, provider, model, secret, 1 FROM ai_connections WHERE user_id = 1 AND active = 1");
fails(fn () => ai_settings_load($db, 'chat'), 409, 'Copied ciphertext cannot be opened by another account');
fails(fn () => ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => '']), 409, 'An unreadable key must be entered again');
ai_settings_save($db, ['provider' => 'gemini', 'model' => 'gemini-test', 'key' => 'member-key']);
ai_settings_clear($db);
check($row(2) === null && ai_settings_load($db, 'chat') === null, 'Clear deletes the row');
as_user(1);
check(ai_settings_load($db, 'chat')['key'] === 'sk-owner-secret', 'Clearing one account leaves the other');

// Several providers stay connected; exactly one is in use.
as_user(3);
$ids = fn () => array_column(ai_settings_view($db)['connections'], 'id', 'provider');
$using = fn () => array_column(array_filter(ai_settings_view($db)['connections'], fn ($c) => $c['active']), 'provider');
ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => 'first-key']);
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'vendor/model:free', 'key' => 'second-key', 'baseUrl' => 'https://openrouter.ai/api/v1']);
check(count($ids()) === 2 && $using() === ['openai_compatible'], 'A new provider joins the others and is used');
check(!preg_match('/first-key|second-key|v1:/', json_encode(ai_settings_view($db))), 'No connection exposes its key or ciphertext');
ai_settings_use($db, ['id' => $ids()['anthropic']]);
check($using() === ['anthropic'] && ai_settings_load($db, 'chat')['key'] === 'first-key' && ai_settings_view($db)['provider'] === 'anthropic', 'Switching uses the other provider with its own key');
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'vendor/other', 'key' => '', 'baseUrl' => 'https://openrouter.ai/api/v1']);
check(count($ids()) === 2 && ai_settings_load($db, 'chat')['key'] === 'second-key' && ai_settings_load($db, 'chat')['model'] === 'vendor/other', 'Editing keeps one row per address and its key');
$foreign = $ids()['anthropic'];
as_user(1);
fails(fn () => ai_settings_use($db, ['id' => $foreign]), 404, 'Another account cannot use it');
fails(fn () => ai_settings_remove($db, ['id' => $foreign]), 404, 'Another account cannot remove it');
as_user(3);
foreach ([null, '1', 0, 999999, [$foreign]] as $id) fails(fn () => ai_settings_use($db, ['id' => $id]), 404, 'Invalid connection id');
ai_settings_remove($db, ['id' => $ids()['openai_compatible']]);
check($using() === [] && ai_settings_load($db, 'chat') === null && array_keys($ids()) === ['anthropic'], 'Removing the provider in use never switches to another unasked');
fails(fn () => ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'm', 'key' => '', 'baseUrl' => 'https://openrouter.ai/api/v1']), 422, 'A removed key does not come back');

// Each feature can use another provider or model without changing the others.
as_user(4);
ai_settings_save($db, ['provider' => 'openai_compatible', 'model' => 'vendor/free', 'key' => 'router-key', 'baseUrl' => 'https://openrouter.ai/api/v1']);
ai_settings_save($db, ['provider' => 'anthropic', 'model' => 'claude-test', 'key' => 'claude-key']);
$uses = fn () => array_map(fn ($f) => $f['model'], ai_settings_view($db)['features']);
check($uses() === ['chat' => 'claude-test', 'mail' => 'claude-test', 'finance' => 'claude-test', 'planner' => 'claude-test'], 'Features follow Settings at first');
$router = $ids()['openai_compatible'];
ai_settings_choose($db, ['feature' => 'chat', 'id' => $router, 'model' => 'vendor/other:free']);
check($uses() === ['chat' => 'vendor/other:free', 'mail' => 'claude-test', 'finance' => 'claude-test', 'planner' => 'claude-test'], 'Chat can use another model alone');
check(ai_settings_load($db, 'chat')['key'] === 'router-key' && ai_settings_load($db, 'mail')['key'] === 'claude-key', 'Each feature sends the matching key');
check(!preg_match('/router-key|claude-key|v1:/', json_encode(ai_settings_view($db))), 'Feature choices expose no keys');
fails(fn () => ai_settings_choose($db, ['feature' => 'chat', 'id' => $foreign, 'model' => 'm']), 404, 'Another account\'s provider cannot be chosen');
fails(fn () => ai_settings_choose($db, ['feature' => 'other', 'id' => $router, 'model' => 'm']), 422, 'Unknown feature');
fails(fn () => ai_settings_choose($db, ['feature' => 'chat', 'id' => $router, 'model' => 'bad model']), 422, 'Invalid feature model');
ai_settings_choose($db, ['feature' => 'mail', 'id' => $router, 'model' => 'vendor/free']);
ai_settings_choose($db, ['feature' => 'chat', 'id' => null]);
check($uses()['chat'] === 'claude-test' && $uses()['mail'] === 'vendor/free', 'A feature can return to the Settings choice alone');
ai_settings_remove($db, ['id' => $router]);
check(ai_settings_view($db)['features']['mail']['state'] === 'no_provider' && ai_settings_load($db, 'mail') === null && $uses()['finance'] === 'claude-test', 'Removing a chosen provider pauses that feature instead of moving its data to another');

// Replies are limited, so a small balance is enough, and refusals say why.
$sent = [];
$router = ['provider' => 'openai_compatible', 'model' => 'm', 'key' => 'secret-key', 'baseUrl' => 'https://openrouter.ai/api/v1'];
$reply = function (int $status, array $body) use (&$sent) { return function ($method, $url, $headers, $request) use ($status, $body, &$sent) { $sent = json_decode($request, true); return ['status' => $status, 'body' => json_encode($body)]; }; };
$ok = ['choices' => [['message' => ['content' => 'ok']]]];
check(ai_complete($router, 's', 'p', $reply(200, $ok)) === 'ok' && $sent['max_tokens'] === AI_MAX_REPLY_TOKENS, 'Compatible providers receive a reply limit');
ai_complete(['provider' => 'openai'] + $router, 's', 'p', $reply(200, $ok));
check(!isset($sent['max_tokens']), 'OpenAI requests are unchanged');
foreach ([[402, ['error' => ['message' => 'secret-key needs credits']], 'enough credit'], [200, ['choices' => [['message' => ['content' => ''], 'finish_reason' => 'length']]], 'reply limit']] as [$status, $body, $expected]) {
    try { ai_complete($router, 's', 'p', $reply($status, $body)); throw new RuntimeException('FAIL: ' . $expected); }
    catch (AiException $error) { check(str_contains($error->getMessage(), $expected) && !str_contains($error->getMessage(), 'secret-key'), 'Explains: ' . $expected); }
}

// Free models are recognized from OpenRouter prices, and only when they write text.
$list = fn (array $data) => ai_list_models(['provider' => 'openai_compatible', 'key' => 'k', 'baseUrl' => 'https://openrouter.ai/api/v1'], fn () => ['status' => 200, 'body' => json_encode(['data' => $data])]);
$free = ['prompt' => '0', 'completion' => '0'];
$models = array_column($list([
    ['id' => 'a/free', 'name' => 'A Free', 'pricing' => $free, 'architecture' => ['output_modalities' => ['text']]],
    ['id' => 'b/music', 'pricing' => $free, 'architecture' => ['output_modalities' => ['text', 'audio']]],
    ['id' => 'c/paid', 'pricing' => ['prompt' => '0', 'completion' => '0.000001'], 'architecture' => ['output_modalities' => ['text']]],
    ['id' => 'd/router', 'pricing' => ['prompt' => '-1', 'completion' => '-1']],
    ['id' => 'e/local'],
]), null, 'id');
check($models['a/free'] === ['id' => 'a/free', 'name' => 'A Free', 'free' => true], 'A zero-price text model is free');
check(!$models['b/music']['free'] && !$models['c/paid']['free'] && !$models['d/router']['free'], 'Music, paid and variable-price models are not');
check(!isset($models['e/local']['free']), 'A server without prices makes no claim');

check(ai_model_id('~vendor/latest:free') === '~vendor/latest:free', 'OpenRouter alias IDs can be saved');

// Free models come first: JSON support, then benchmarks, then size and age. The rest keep ID order.
$entry = fn (string $id, bool $free, array $more = []) => ['id' => $id, 'pricing' => ['prompt' => $free ? '0' : '1', 'completion' => $free ? '0' : '1']] + $more;
$scored = fn (array $scores) => ['supported_parameters' => ['response_format'], 'benchmarks' => ['artificial_analysis' => $scores]];
$listed = ai_list_models(['provider' => 'openai_compatible', 'key' => '', 'baseUrl' => 'https://openrouter.ai/api/v1'], fn () => ['status' => 200, 'body' => json_encode(['data' => [
    $entry('b/paid', false), $entry('a/paid', false),
    $entry('x/no-json:free', true, ['benchmarks' => ['artificial_analysis' => ['engineering_index' => 90]]]),
    $entry('x/weak:free', true, $scored(['intelligence_index' => 13, 'openness_index' => 99])),
    $entry('x/tiny-1.7b:free', true, ['supported_parameters' => ['response_format'], 'created' => 900]),
    $entry('x/old:free', true, ['supported_parameters' => ['response_format'], 'created' => 100]),
    $entry('x/new-30b:free', true, ['supported_parameters' => ['structured_outputs'], 'created' => 500]),
    $entry('x/strong:free', true, $scored(['engineering_index' => 34, 'intelligence_index' => null])),
]])]);
check(array_column($listed, 'id') === ['x/strong:free', 'x/weak:free', 'x/new-30b:free', 'x/old:free', 'x/tiny-1.7b:free', 'x/no-json:free', 'a/paid', 'b/paid'], 'Free models are listed best first');
check(array_keys($listed[0]) === ['id', 'name', 'free'], 'Ranking details stay on the server');

echo "ai settings checks passed: $checks\n";
