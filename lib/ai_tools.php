<?php

declare(strict_types=1);

require_once __DIR__ . '/ai_client.php';

/**
 * One step of a conversation in which the model may call tools.
 *
 * $messages is a list of ['role' => 'user', 'text' => …], ['role' => 'assistant', 'raw' => …] (returned by an earlier step, sent back as it came)
 * and ['role' => 'tools', 'results' => [['id' => …, 'name' => …, 'content' => array], …]].
 * $mustAnswer keeps the tools described but stops the model from calling them.
 *
 * @param list<array{name:string, description:string, parameters:array}> $tools
 * @return array{text:string, calls:list<array{id:string, name:string, input:?array}>, raw:array, tokens:int}
 */
function ai_tool_step(array $config, string $system, array $messages, array $tools, bool $mustAnswer = false, ?callable $http = null): array
{
    $model = ai_model_id($config['model']);
    $arguments = [$config, $model, $system, $messages, $tools, $mustAnswer, $http ?? $config['send'] ?? 'ai_http'];
    $step = match ($config['provider']) {
        'anthropic' => ai_tool_step_anthropic(...$arguments),
        'gemini' => ai_tool_step_gemini(...$arguments),
        'openai', 'openai_compatible' => ai_tool_step_openai(...$arguments),
        default => throw new AiException('Choose an AI provider.'),
    };
    $step['text'] = trim($step['text']);
    // Servers that do not count tokens still have to stay inside the limit.
    $step['tokens'] = $step['tokens'] ?: intdiv(strlen(ai_json([$system, $messages, $step['raw']])), 4);
    return $step;
}

function ai_json(array $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/** PHP decodes {} and [] alike; providers accept only an object here. */
function ai_object(mixed $value): array|stdClass
{
    return is_array($value) && $value !== [] ? $value : new stdClass();
}

function ai_tool_step_anthropic(array $config, string $model, string $system, array $messages, array $tools, bool $mustAnswer, callable $http): array
{
    $history = array_map(static fn ($message) => match ($message['role']) {
        'user' => ['role' => 'user', 'content' => $message['text']],
        'assistant' => ['role' => 'assistant', 'content' => array_map(static fn ($block) => ($block['type'] ?? '') === 'tool_use' ? ['input' => ai_object($block['input'] ?? null)] + $block : $block, $message['raw'])],
        'tools' => ['role' => 'user', 'content' => array_map(static fn ($result) => ['type' => 'tool_result', 'tool_use_id' => $result['id'], 'content' => ai_json($result['content'])], $message['results'])],
    }, $messages);
    $body = ['model' => $model, 'max_tokens' => 16000, 'system' => $system, 'messages' => $history,
        'tools' => array_map(static fn ($tool) => ['name' => $tool['name'], 'description' => $tool['description'], 'input_schema' => $tool['parameters']], $tools),
        'tool_choice' => ['type' => $mustAnswer ? 'none' : 'auto']];
    $data = ai_call($http, 'POST', 'https://api.anthropic.com/v1/messages', ai_anthropic_headers($config['key']), ai_json($body), $config['key']);
    if (($data['stop_reason'] ?? '') === 'refusal') throw new AiException('The model declined this request.');
    $text = [];
    $calls = [];
    foreach ($data['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'text') $text[] = (string) $block['text'];
        if (($block['type'] ?? '') === 'tool_use') $calls[] = ['id' => (string) $block['id'], 'name' => (string) $block['name'], 'input' => is_array($block['input'] ?? null) ? $block['input'] : null];
    }
    return ['text' => implode("\n", $text), 'calls' => $calls, 'raw' => $data['content'] ?? [], 'tokens' => (int) ($data['usage']['input_tokens'] ?? 0) + (int) ($data['usage']['output_tokens'] ?? 0)];
}

function ai_tool_step_gemini(array $config, string $model, string $system, array $messages, array $tools, bool $mustAnswer, callable $http): array
{
    $history = array_map(static fn ($message) => match ($message['role']) {
        'user' => ['role' => 'user', 'parts' => [['text' => $message['text']]]],
        // Thought signatures in these parts have to come back unchanged.
        'assistant' => ['role' => 'model', 'parts' => array_map(static fn ($part) => isset($part['functionCall']) ? ['functionCall' => ['args' => ai_object($part['functionCall']['args'] ?? null)] + $part['functionCall']] + $part : $part, $message['raw'])],
        'tools' => ['role' => 'user', 'parts' => array_map(static fn ($result) => ['functionResponse' => ['name' => $result['name'], 'response' => ['result' => $result['content']]] + ($result['id'] === '' ? [] : ['id' => $result['id']])], $message['results'])],
    }, $messages);
    $body = ['systemInstruction' => ['parts' => [['text' => $system]]], 'contents' => $history,
        'tools' => [['functionDeclarations' => array_map(static fn ($tool) => ['name' => $tool['name'], 'description' => $tool['description']] + ((array) $tool['parameters']['properties'] === [] ? [] : ['parameters' => $tool['parameters']]), $tools)]],
        'toolConfig' => ['functionCallingConfig' => ['mode' => $mustAnswer ? 'NONE' : 'AUTO']]];
    $data = ai_call($http, 'POST', 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', ['x-goog-api-key: ' . $config['key']], ai_json($body), $config['key']);
    if (!empty($data['promptFeedback']['blockReason'])) throw new AiException('The model declined this request.');
    $parts = $data['candidates'][0]['content']['parts'] ?? [];
    $text = '';
    $calls = [];
    foreach ($parts as $part) {
        if (isset($part['text']) && empty($part['thought'])) $text .= $part['text'];
        if (isset($part['functionCall']['name'])) $calls[] = ['id' => (string) ($part['functionCall']['id'] ?? ''), 'name' => (string) $part['functionCall']['name'], 'input' => is_array($part['functionCall']['args'] ?? []) ? $part['functionCall']['args'] ?? [] : null];
    }
    return ['text' => $text, 'calls' => $calls, 'raw' => $parts, 'tokens' => (int) ($data['usageMetadata']['totalTokenCount'] ?? 0)];
}

function ai_tool_step_openai(array $config, string $model, string $system, array $messages, array $tools, bool $mustAnswer, callable $http): array
{
    $history = [['role' => 'system', 'content' => $system]];
    foreach ($messages as $message) {
        if ($message['role'] === 'user') $history[] = ['role' => 'user', 'content' => $message['text']];
        elseif ($message['role'] === 'assistant') $history[] = $message['raw'];
        else foreach ($message['results'] as $result) $history[] = ['role' => 'tool', 'tool_call_id' => $result['id'], 'content' => ai_json($result['content'])];
    }
    $body = ['model' => $model, 'messages' => $history, 'tool_choice' => $mustAnswer ? 'none' : 'auto',
        'tools' => array_map(static fn ($tool) => ['type' => 'function', 'function' => $tool], $tools)];
    if ($config['provider'] === 'openai_compatible') $body['max_tokens'] = AI_MAX_REPLY_TOKENS;
    $base = $config['provider'] === 'openai' ? 'https://api.openai.com/v1' : ai_base_url($config['baseUrl'] ?? '');
    $data = ai_call($http, 'POST', $base . '/chat/completions', $config['key'] !== '' ? ['Authorization: Bearer ' . $config['key']] : [], ai_json($body), $config['key']);
    $reply = $data['choices'][0]['message'] ?? [];
    $calls = [];
    foreach (is_array($reply['tool_calls'] ?? null) ? $reply['tool_calls'] : [] as $call) {
        $arguments = $call['function']['arguments'] ?? '{}';
        $input = is_array($arguments) ? $arguments : json_decode(trim((string) $arguments) ?: '{}', true);
        $calls[] = ['id' => (string) ($call['id'] ?? ''), 'name' => (string) ($call['function']['name'] ?? ''), 'input' => is_array($input) ? $input : null];
    }
    if (!$calls && trim((string) ($reply['content'] ?? '')) === '' && ($data['choices'][0]['finish_reason'] ?? '') === 'length') {
        throw new AiException('The model reached its reply limit before answering. Choose another model.');
    }
    // Only what the next request needs. OpenRouter asks for its reasoning details back.
    $raw = ['role' => 'assistant', 'content' => $reply['content'] ?? null] + array_filter(['tool_calls' => $reply['tool_calls'] ?? null, 'reasoning_details' => $reply['reasoning_details'] ?? null]);
    return ['text' => (string) ($reply['content'] ?? ''), 'calls' => $calls, 'raw' => $raw, 'tokens' => (int) ($data['usage']['total_tokens'] ?? 0)];
}
