<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/location.php';

$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException($label); $checks++; }
function environment(string $timezone = '', string $latitude = '', string $longitude = '', string $name = ''): void {
    foreach (['TIMEZONE' => $timezone, 'WEATHER_LATITUDE' => $latitude, 'WEATHER_LONGITUDE' => $longitude, 'WEATHER_LOCATION' => $name] as $key => $value) putenv("LIFEOS_$key=$value");
}

foreach (['system', '{"latitude":45.31,"longitude":-75.9}', '{"latitude":0,"longitude":180}'] as $value) check(life_os_location_valid($value), "Accepts $value");
foreach (['', 'Ottawa', 'null', '[]', '[45,-75]', '{"latitude":45}', '{"latitude":"45","longitude":-75}', '{"latitude":90.1,"longitude":0}', '{"latitude":0,"longitude":-181}', '{"latitude":1e999,"longitude":0}', '{"latitude":45,"longitude":-75,"address":"x"}'] as $value) {
    check(!life_os_location_valid($value), "Rejects $value");
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE app_state (user_id INTEGER, state_key TEXT, state_value TEXT)');
$store = new StateStore($db);

environment();
check(life_os_timezone() === 'UTC', 'Unconfigured timezone is UTC');
check(life_os_workspace_location($store) === null, 'No location is assumed');

environment('America/Toronto', '45.4', '-75.7', 'Ottawa');
check(life_os_timezone() === 'America/Toronto', 'Configured timezone is used');
check(life_os_workspace_location($store) === ['name' => 'Ottawa', 'latitude' => 45.4, 'longitude' => -75.7], 'Server location is the fallback');

$db->exec("INSERT INTO app_state VALUES (1, 'edi_location_v1', '{\"latitude\":45.31,\"longitude\":-75.9}'), (2, 'edi_location_v1', 'system')");
check(life_os_workspace_location($store) === ['name' => '', 'latitude' => 45.31, 'longitude' => -75.9], 'Saved location wins and drops the server name');
$GLOBALS['life_os_request_user_id'] = 2;
check(life_os_workspace_location($store)['name'] === 'Ottawa', 'Another account never sees it');

environment('', '45.4');
try { life_os_weather_coordinates(); $refused = false; } catch (RuntimeException) { $refused = true; }
check($refused, 'Half a location is refused');

echo "location checks passed: $checks\n";
