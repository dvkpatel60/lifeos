<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The user's own notes on how to handle kinds of to-dos. */
final class PlannerNotesController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/todo_playbooks.php';
        $this->method($request, ['GET', 'POST']);
        try {
            $database = $this->database->connection();
            if ($request->isMethod('GET')) {
                return $this->envelope(playbooks_list($database));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }
            $body = $this->body($request);
            api_fields($body, ['discipline', 'note']);

            return $this->envelope(playbook_note_save($database, $body['discipline'] ?? null, $body['note'] ?? null));
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS planner notes: '.get_class($error));

            return $this->failure(503, 'planner_notes_unavailable', 'Unable to load or save the notes.');
        }
    }
}
