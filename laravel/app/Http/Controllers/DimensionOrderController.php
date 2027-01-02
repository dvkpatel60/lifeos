<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use ApiException;
use Illuminate\Http\Request;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The user's order of the parts of life. Only "save" changes anything; "preview" and "check" answer questions about it. */
final class DimensionOrderController extends BrowserEndpoint
{
    public function handle(Request $request): Response
    {
        require_once dirname(__DIR__, 4).'/lib/dimension_order.php';
        $this->method($request, ['GET', 'POST']);
        try {
            $database = $this->database->connection();
            $store = new StateStore($database);
            if ($request->isMethod('GET')) {
                return $this->envelope(dimension_order_view($database, $store));
            }
            if (! $this->csrf($request)) {
                throw new ApiException(403, 'invalid_request_token', 'Reload before saving.');
            }
            $body = $this->body($request);
            api_fields($body, ['action', 'order', 'choices']);

            return $this->envelope(match ($body['action'] ?? null) {
                'save' => dimension_order_save($database, $store, $body['order'] ?? null),
                'preview' => dimension_order_preview($database, $store, $body['order'] ?? null),
                'check' => dimension_check($database, $store, $body['choices'] ?? null),
                default => throw new ApiException(422, 'validation_error', 'action must be save, preview or check.'),
            });
        } catch (ApiException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage());
        } catch (Throwable $error) {
            error_log('LifeOS dimension order: '.get_class($error));

            return $this->failure(503, 'dimension_order_unavailable', 'Unable to load or save your order.');
        }
    }
}
