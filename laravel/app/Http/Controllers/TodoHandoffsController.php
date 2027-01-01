<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use PDO;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Without an ID: what waits for the user. With ?id=: one todo's handoff, which POST {action} changes. */
final class TodoHandoffsController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/todo_handoff.php';
        $id = $request->query('id');
        $this->method($request, $id === null ? ['GET'] : ['GET', 'POST']);
        try {
            $database = $this->database->connection();
            $store = new StateStore($database);
            if ($id === null) {
                return $this->envelope(handoff_waiting($database, $store));
            }
            $id = api_text($id, 'id', 100, true);
            if ($request->isMethod('GET')) {
                return $this->envelope(handoff_read($database, $store, $id));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }

            return $this->envelope($this->change($database, $store, $id, $this->body($request)));
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS todo handoffs: '.get_class($error));

            return $this->failure(503, 'todo_handoffs_unavailable', 'Unable to load or save the handoff.');
        }
    }

    private function change(PDO $database, StateStore $store, string $id, array $body): ?array
    {
        api_fields($body, ['action', 'purpose', 'answer']);
        $action = api_enum($body['action'] ?? null, 'action', ['give', 'take_back', 'answer']);
        if ($action === 'give') {
            return handoff_give($database, $store, $id, api_enum($body['purpose'] ?? 'work', 'purpose', HANDOFF_PURPOSES));
        }
        if ($action === 'answer') {
            return handoff_answer($database, $store, $id, api_text($body['answer'] ?? null, 'answer', 2000, true));
        }
        // A dismissed suggestion has no todo to read afterwards.
        handoff_take_back($database, $id);

        return null;
    }
}
