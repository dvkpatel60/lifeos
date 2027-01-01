<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Without an ID: the ranked list, where PATCH sets one weekly minimum. With ?id=: one todo's plan, which PATCH changes. */
final class TodoPlansController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/todo_plans.php';
        $id = $request->query('id');
        $this->method($request, ['GET', 'PATCH']);
        try {
            $database = $this->database->connection();
            $store = new StateStore($database);
            $id = $id === null ? null : api_text($id, 'id', 100, true);
            if ($request->isMethod('GET')) {
                return $this->envelope($id === null ? todo_ranking($database, $store) : todo_plan_read($database, $store, $id));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }
            if ($id === null) {
                $body = $this->body($request);
                api_fields($body, ['dimension_id', 'weekly_minimum']);
                todo_floor_save($database, api_text($body['dimension_id'] ?? null, 'dimension_id', 20, true), $body['weekly_minimum'] ?? null);

                return $this->envelope(todo_ranking($database, $store));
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
