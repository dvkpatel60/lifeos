<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** GET shows the planner's settings and spending, POST changes them. */
final class PlannerSettingsController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/planner_ai.php';
        $this->method($request, ['GET', 'POST']);
        try {
            $database = $this->database->connection();
            if ($request->isMethod('GET')) {
                return $this->envelope(planner_view($database));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }

            return $this->envelope(planner_save($database, $this->body($request)));
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS planner settings: '.get_class($error));

            return $this->failure(503, 'planner_unavailable', 'Unable to load or save the planner settings.');
        }
    }
}
