<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** What the user wrote about their situation, for the planner. */
final class AboutYouController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/about_you.php';
        $this->method($request, ['GET', 'POST']);
        try {
            $database = $this->database->connection();
            $store = new StateStore($database);
            if ($request->isMethod('GET')) {
                return $this->envelope(about_read($store));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }
            $body = $this->body($request);
            if (($body['action'] ?? null) === 'remember') {
                api_fields($body, ['action', 'todo_id', 'text']);

                return $this->envelope(about_remember($database, $store, api_text($body['todo_id'] ?? null, 'todo_id', 128, true), $body['text'] ?? null));
            }
            api_fields($body, ['action', 'dimension_id', 'better', 'lines']);
            if (($body['action'] ?? null) !== 'save') {
                throw new ApiException(422, 'validation_error', 'action must be save or remember.');
            }

            return $this->envelope(about_save($database, $store, $body));
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS about you: '.get_class($error));

            return $this->failure(503, 'about_you_unavailable', 'Unable to load or save this.');
        }
    }
}
