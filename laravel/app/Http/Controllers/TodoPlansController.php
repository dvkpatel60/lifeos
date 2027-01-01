<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Without an ID: the ranked list. With ?id=: one todo's plan, which PATCH changes. */
final class TodoPlansController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/todo_plans.php';
        $id = $request->query('id');
        $this->method($request, $id === null ? ['GET'] : ['GET', 'PATCH']);
        try {
            $database = $this->database->connection();
            $store = new StateStore($database);
            if ($id === null) {
                return $this->envelope(todo_ranking($database, $store));
            }
            $id = api_text($id, 'id', 100, true);
            if ($request->isMethod('GET')) {
                return $this->envelope(todo_plan_read($database, $store, $id));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }

            return $this->envelope(todo_plan_save($database, $store, $id, $this->body($request)));
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS todo plans: '.get_class($error));

            return $this->failure(503, 'todo_plans_unavailable', 'Unable to load or save task plans.');
        }
    }
}
