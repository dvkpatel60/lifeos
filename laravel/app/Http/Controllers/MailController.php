<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class MailController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/mail.php';
        $query = $request->query();
        try {
            $db = $this->database->connection();
            $method = $request->method();
            $this->method($request, ['GET', 'POST']);
            if ($method === 'GET') {
                $view = (string) ($query['view'] ?? 'settings');
                $account = mail_account($db);
                if ($view === 'settings') {
                    return $this->envelope(mail_settings_view($account));
                }
                if ($account === null) {
                    throw new ApiException(404, 'mail_not_connected', 'Connect your email in Settings.');
                }
                if ($view === 'inbox') {
                    set_time_limit(90);

                    return $this->envelope(mail_inbox($db, $account, ($query['refresh'] ?? '') === '1'));
                }
                if ($view === 'digest') {
                    return $this->envelope(['digest' => mail_digest($db), 'aiReady' => ai_settings_for($db, 'mail')[0] !== null, 'aiState' => ai_feature_state($db, 'mail')]);
                }
                throw new ApiException(404, 'not_found', 'Unknown view.');
            }

            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Invalid request token. Reload and try again.');
            }
            $body = $this->body($request);
            $action = (string) ($body['action'] ?? '');
            if ($action === 'save') {
                set_time_limit(90);

                return $this->envelope(mail_save_settings($db, $body));
            }
            if ($action === 'disconnect') {
                return $this->envelope(mail_disconnect($db));
            }
            if ($action === 'digest') {
                $account = mail_account($db);
                if ($account === null) {
                    throw new ApiException(404, 'mail_not_connected', 'Connect your email in Settings.');
                }
                set_time_limit(240);

                return $this->envelope(['digest' => mail_generate_digest($db, $account), 'aiReady' => true]);
            }
            throw new ApiException(422, 'validation_error', 'Unknown action.');
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (HttpResponseException $response) {
            throw $response;
        } catch (Throwable $error) {
            error_log('LifeOS mail: '.get_class($error));

            return $this->failure(503, 'mail_failed', 'Email is unavailable right now. Please try again.');
        }
    }
}
