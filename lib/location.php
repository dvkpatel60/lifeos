<?php
declare(strict_types=1);

require_once __DIR__ . '/runtime_config.php';
require_once __DIR__ . '/state_store.php';

const LIFE_OS_LOCATION_KEY = 'edi_location_v1';

/** @return array{latitude:float, longitude:float}|null */
function life_os_location_parse(string $value): ?array
{
    $data = json_decode($value, true);
    if (!is_array($data) || count($data) !== 2) return null;
    foreach (['latitude' => 90, 'longitude' => 180] as $key => $limit) {
        if (!is_int($data[$key] ?? null) && !is_float($data[$key] ?? null)) return null;
        if (!is_finite((float) $data[$key]) || abs($data[$key]) > $limit) return null;
    }
    return ['latitude' => (float) $data['latitude'], 'longitude' => (float) $data['longitude']];
}

/** "system" follows the location configured on the server, if any. */
function life_os_location_valid(string $value): bool
{
    return $value === 'system' || life_os_location_parse($value) !== null;
}

/**
 * The account's own location, else the server's. Null when neither is set.
 * @return array{name:string, latitude:float, longitude:float}|null
 */
function life_os_workspace_location(StateStore $store): ?array
{
    $saved = life_os_location_parse($store->raw(LIFE_OS_LOCATION_KEY) ?? '');
    if ($saved !== null) return ['name' => ''] + $saved;
    $configured = life_os_weather_coordinates();
    if ($configured === null) return null;
    return ['name' => (string) life_os_setting('weather_location', 'LIFEOS_WEATHER_LOCATION', '')] + $configured;
}
