<?php
declare(strict_types=1);

/** Operator settings are independent of the database-backed sign-in account. */
function life_os_setting(string $key, string $environment, mixed $default): mixed
{
    $value = getenv($environment);
    if ($value !== false && $value !== '') return $value;
    if (function_exists('life_os_config')) return life_os_config()[$key] ?? $default;
    return $default;
}

function life_os_timezone_valid(string $value): bool
{
    static $identifiers;
    $identifiers ??= array_fill_keys(DateTimeZone::listIdentifiers(), true);
    return isset($identifiers[$value]);
}

function life_os_timezone(): string
{
    $value = (string) life_os_setting('timezone', 'LIFEOS_TIMEZONE', '');
    if ($value === '') return 'UTC';
    if (!life_os_timezone_valid($value)) throw new RuntimeException('Invalid configured timezone.');
    return $value;
}

/** Null when the server has no location of its own. */
function life_os_weather_coordinates(): ?array
{
    $result = [];
    foreach ([['latitude', 'LIFEOS_WEATHER_LATITUDE', 90], ['longitude', 'LIFEOS_WEATHER_LONGITUDE', 180]] as [$key,$environment,$limit]) {
        $value = life_os_setting('weather_' . $key, $environment, '');
        if ($value === '' || $value === null) continue;
        if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > $limit) throw new RuntimeException('Invalid weather ' . $key . '.');
        $result[$key] = (float) $value;
    }
    if (count($result) === 1) throw new RuntimeException('Set both weather coordinates or neither.');
    return $result ?: null;
}
