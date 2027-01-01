<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AssistantChatController extends BrowserEndpoint
{
    private const TODOS = 'edi_todos_v1';
    private const PENDING = 'assistant_chat_pending';
    private const JSON_ONLY = 'assistant_chat_json_only_';

    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/state_store.php';
        require_once dirname(__DIR__, 4).'/lib/goals.php';

        if (! $this->csrf($request)) {
            return $this->reply(['error' => 'Invalid request token.'], 403);
        }
        require_once dirname(__DIR__, 4).'/lib/workspace_ai.php';
        require_once dirname(__DIR__, 4).'/lib/assistant_tools.php';
        require_once dirname(__DIR__, 4).'/lib/assistant_conversations.php';
        try {
            $db = $this->database->connection();
            // Confirming or cancelling asks no model, so that works at the limit too.
            $config = $request->route('action') === 'message' ? ai_feature_config($db, 'chat') : ai_settings_load($db, 'chat');
            if ($config === null) {
                return $this->reply(['error' => 'Configure AI in Settings first.'], 403);
            }
            $store = new StateStore($db);
            return $this->reply(life_os_with_workspace_dates($store, function () use ($request, $store, $db, $config): array {
                $body = $this->body($request);
                $result = $request->route('action') === 'message'
                    ? $this->message($request, $store, $db, $body, $config)
                    : $this->decision($request, $store, $db, $body);
                $said = $result['reply'].(isset($result['proposal']) ? "\n\nProposed, not applied yet:\n• ".implode("\n• ", $result['proposal']['changes']) : '');
                $entries = [['role' => 'assistant', 'content' => mb_substr($said, 0, ASSISTANT_REPLY_LENGTH), 'partial' => $result['partial'] ?? false, 'handoffs' => $result['handoffs'] ?? []]];
                if ($request->route('action') === 'message') {
                    array_unshift($entries, ['role' => 'user', 'content' => $body['message']]);
                }
                // A decision without a conversation belonged to one that was deleted.
                $saved = $request->route('action') !== 'message' && $result['conversation'] === null ? null
                    : conversation_record($db, $result['conversation'], $this->modelKey($config), $entries);
                if (isset($result['proposal'])) {
                    // The decision belongs to the same conversation.
                    $request->session()->put(self::PENDING.'.conversation', $saved);
                }
                $result['conversation'] = $saved;
                return $result;
            }));
        } catch (ApiException $error) {
            return $this->reply(['error' => $error->getMessage()], $error->status);
        } catch (\AiException $error) {
            // These messages are written for the user and never contain the key.
            return $this->reply(['error' => $error->getMessage()], 502);
        } catch (Throwable $error) {
            error_log('LifeOS Assistant Chat: '.get_class($error));
            return $this->reply(['error' => 'Assistant is temporarily unavailable.'], 503);
        }
    }

    private function message(Request $request, StateStore $store, \PDO $db, array $body, array $config): array
    {
        api_fields($body, ['message', 'view', 'conversation']);
        $text = api_text($body['message'] ?? '', 'message', 2000, true);
        $session = $request->session();
        $session->forget(self::PENDING);
        $conversation = isset($body['conversation']) ? conversation_require($db, api_text($body['conversation'], 'conversation', 36, true))['id'] : null;
        $history = $conversation === null ? [] : conversation_history($db, $conversation, $this->modelKey($config));

        return $this->answer($request, $store, $db, $config, $text, $history, $body['view'] ?? null) + compact('conversation');
    }

    private function answer(Request $request, StateStore $store, \PDO $db, array $config, string $text, array $history, mixed $view): array
    {
        $session = $request->session();
        $dates = ['today'=>api_today(), ...life_os_effective_dates()];
        // A model that cannot use tools gets the older one-decision prompt, and is not asked twice.
        $jsonOnly = self::JSON_ONLY.$this->modelKey($config);
        $result = $session->get($jsonOnly) === true ? null
            : assistant_run($config, $text, $history, assistant_view($store, $view), $store, $db, $dates);
        if (isset($result['reply'])) return $result;
        if (isset($result['pending'])) return $this->propose($request, $result['pending']);
        $intent = workspace_chat_intent($config, $text, null, $history, $dates);
        $session->put($jsonOnly, true);
        $action = $intent['action'];
        if ($action === 'query') {
            require_once dirname(__DIR__, 4).'/lib/workspace_chat_query.php';
            if (!is_array($intent['queries'] ?? null)) throw new ApiException(422, 'validation_error', 'Invalid workspace query.');
            $context = workspace_chat_query($store, $db, $intent['queries']);
            return ['reply' => workspace_chat_answer($config, $text, $context + ['recent_conversation'=>$history])];
        }
        if ($action === 'reply') {
            return ['reply' => api_text($intent['text'] ?? '', 'text', 4000, true)];
        }
        if ($action === 'tasks' || $action === 'today') {
            $tasks = $store->get(self::TODOS, ['tasks' => []])['tasks'] ?? [];
            $today = $action === 'today' ? api_today() : null;
            $titles = array_column(array_filter($tasks, static fn (array $task): bool =>
                empty($task['done']) && ($today === null || (!empty($task['due']) && $task['due'] <= $today))), 'title');
            return ['reply' => $today === null
                ? $this->listReply($titles, 'Open tasks:', 'No open tasks.')
                : $this->listReply($titles, 'Open tasks due today or earlier:', 'No open tasks due today or earlier.')];
        }
        if ($action === 'goals') {
            $goals = goals_api($store, 'GET', null, [], $db);
            $items = array_map(static fn (array $goal): string => $goal['title'].' — '.($goal['progress']['percent'] ?? '—').'%',
                array_filter($goals, static fn (array $goal): bool => $goal['effectiveStatus'] !== 'archived'));
            return ['reply' => $this->listReply($items, 'Goals:', 'No goals yet.')];
        }

        if ($action === 'expense_categories') {
            return ['reply' => assistant_expense_categories($store)];
        }

        if (!in_array($action, ASSISTANT_CHANGES, true)) {
            throw new \AiException('The model gave an answer LifeOS could not use. Try again or choose another model.');
        }
        try {
            return $this->propose($request, assistant_prepare($db, $store, [$intent]));
        } catch (ApiException $error) {
            if ($error->errorCode !== 'no_match') throw $error;
            return ['reply' => $error->getMessage()];
        }
    }

    private function propose(Request $request, array $pending): array
    {
        $request->session()->put(self::PENDING, $pending);
        $count = count($pending['changes']);
        return ['reply' => $count === 1 ? 'Confirm to make this change.' : "Confirm to make these $count changes.", 'proposal' => assistant_proposal($pending)];
    }

    private function decision(Request $request, StateStore $store, \PDO $db, array $body): array
    {
        $cancel = $request->route('action') === 'cancel';
        api_fields($body, $cancel ? ['id'] : ['id', 'revisions']);
        $id = api_text($body['id'] ?? '', 'id', 128, true);
        $session = $request->session();
        $pending = $session->get(self::PENDING);
        if (!is_array($pending) || $pending['id'] !== $id || $pending['account'] !== life_os_user_id() || $pending['expires'] <= time()) {
            throw new ApiException(409, 'proposal_expired', 'This proposal expired or was already used. Ask again.');
        }
        $session->forget(self::PENDING);
        if ($cancel) {
            return ['reply' => 'Cancelled. Nothing changed.', 'conversation' => $pending['conversation'] ?? null];
        }
        if (!is_array($body['revisions'] ?? null)) throw assistant_stale();
        return assistant_apply($db, $store, $pending, $body['revisions']) + ['conversation' => $pending['conversation'] ?? null];
    }

    private function modelKey(array $config): string
    {
        return hash('sha256', json_encode([$config['provider'], $config['model'], $config['baseUrl']], JSON_THROW_ON_ERROR));
    }

    private function decode(?string $raw, array $default): array
    {
        if ($raw === null) return $default;
        $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new ApiException(409, 'invalid_workspace_state', 'The workspace document could not be read safely.');
        return $value;
    }

    private function listReply(array $items, string $heading, string $empty): string
    {
        if (!$items) return $empty;
        return $heading."\n• ".implode("\n• ", array_slice($items, 0, 10))
            .(count($items) > 10 ? "\n… and more." : '');
    }
}
