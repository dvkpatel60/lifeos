<?php

declare(strict_types=1);

namespace LifeOS\Http\Controllers;

use Illuminate\Http\Request;
use LifeOS\Infrastructure\Database;
use LifeOS\Infrastructure\WeatherForecast;
use StateStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class WeatherController extends BrowserEndpoint
{
    public function __construct(Database $database, private WeatherForecast $forecast)
    {
        parent::__construct($database);
    }

    public function handle(Request $request): Response
    {
        if (! $request->isMethod('GET')) {
            return $this->reply(['error' => 'Method not allowed.'], 405, ['Allow' => 'GET']);
        }
        require_once dirname(__DIR__, 4).'/lib/date_preferences.php';
        require_once dirname(__DIR__, 4).'/lib/location.php';

        try {
            $store = new StateStore($this->database->connection());
            $timezone = life_os_workspace_dates($store)['timezone'];
            $location = life_os_workspace_location($store);
            if ($location === null) {
                return $this->reply(['weather' => null, 'marine' => null, 'location' => '', 'timezone' => $timezone, 'needs_location' => true]);
            }
            $result = $this->forecast->fetch($location, $timezone);

            return $this->reply($result, $result['weather'] === null && $result['marine'] === null ? 502 : 200);
        } catch (Throwable $e) {
            error_log('LifeOS weather unavailable: '.get_class($e));

            return $this->reply(['error' => 'Weather service unavailable.'], 503);
        }
    }
}
