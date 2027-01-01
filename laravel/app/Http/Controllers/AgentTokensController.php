<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** GET lists the account's agents, POST adds one and shows its token once, DELETE ?id= revokes one. */
final class AgentTokensController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/agent_tokens.php';
        $this->method($request, ['GET', 'POST', 'DELETE']);
        try {
            $database = $this->database->connection();
            if ($request->isMethod('GET')) {
                return $this->envelope(agent_tokens_list($database));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }
            if ($request->isMethod('POST')) {
                return $this->envelope(agent_token_create($database, $this->body($request)), 201);
            }

            return $this->envelope(agent_token_revoke($database, api_text($request->query('id'), 'id', 36, true)));
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS agent tokens: '.get_class($error));

            return $this->failure(503, 'agent_tokens_unavailable', 'Unable to load or save agents.');
        }
    }
}
