<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Saved chat conversations. Without an ID: the list. With ?id=: read or delete one. */
final class AssistantChatsController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/assistant_conversations.php';
        $id = $request->query('id');
        $this->method($request, $id === null ? ['GET'] : ['GET', 'DELETE']);
        try {
            $database = $this->database->connection();
            if ($id === null) {
                return $this->envelope(conversations_list($database));
            }
            $id = api_text($id, 'id', 36, true);
            if ($request->isMethod('GET')) {
                return $this->envelope(conversation_read($database, $id));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before deleting.');
            }
            conversation_delete($database, $id);

            return $this->envelope(null);
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS saved chats: '.get_class($error));

            return $this->failure(503, 'chats_unavailable', 'Unable to load or delete the conversation.');
        }
    }
}
