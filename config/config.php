<?php
// Central configuration for the TRODDAC system (XAMPP defaults).
$dasmaBoundary = require __DIR__ . '/dasmarinas_boundary.php';

$config = [
    'timezone'    => 'Asia/Manila',
    'db_timezone' => '+08:00',

    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'troddac',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // The browser version of database/migrate.php only answers to these addresses.
    'tools_allowed_ips' => ['127.0.0.1', '::1'],

    // Road routing. The public OSRM demo server is fine for testing; for real use host your own
    // (https://project-osrm.org) or change this URL. If the service cannot be reached the system
    // falls back to a straight-line estimate x fallback_road_factor and marks it as an estimate.
    'routing' => [
        'osrm_base'            => 'https://router.project-osrm.org',
        'timeout_seconds'      => 6,
        'fallback_road_factor' => 1.3,
        'avg_speed_kmh'        => 20,
    ],

    // Bookings must start and end inside Dasmarinas City, Cavite.
    'service_area' => [
        'center_lat' => 14.3294,
        'center_lng' => 120.9367,
        'radius_km'  => 10,
    ],
    // An available booking nobody accepts within this many minutes is closed (the passenger can book again).
    'booking_expiry_minutes' => 15,

    'min_trip_km' => 0.1,
    'max_trip_km' => 30,

    'map' => [
        'tile_url'     => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
        'attribution'  => '&copy; OpenStreetMap contributors',
        'default_zoom' => 13,
        'min_zoom'     => 12,
        'view_center'  => $dasmaBoundary['center'],
        // Exact Dasmarinas City, Cavite administrative boundary (OSM relation/1488071)
        'bounds'       => $dasmaBoundary['bounds'],
        'polygon'      => $dasmaBoundary['polygon'],
    ],

    // How often the browser asks the server for updates.
    'poll_seconds' => 4,
];

$envMap = [
    'TRODDAC_DB_HOST' => 'host',
    'TRODDAC_DB_PORT' => 'port',
    'TRODDAC_DB_NAME' => 'name',
    'TRODDAC_DB_USER' => 'user',
    'TRODDAC_DB_PASS' => 'pass',
];
foreach ($envMap as $envKey => $dbKey) {
    $val = getenv($envKey);
    if ($val !== false && $val !== '') {
        $config['db'][$dbKey] = $dbKey === 'port' ? (int)$val : $val;
    }
}

$localFile = __DIR__ . '/config.local.php';
if (is_file($localFile)) {
    $local = require $localFile;
    if (is_array($local)) {
        if (isset($local['db']) && is_array($local['db'])) {
            $config['db'] = array_replace($config['db'], $local['db']);
        }
        foreach ($local as $key => $value) {
            if ($key === 'db') {
                continue;
            }
            if (isset($config[$key]) && is_array($config[$key]) && is_array($value) && !array_is_list($config[$key])) {
                $config[$key] = array_replace($config[$key], $value);
            } else {
                $config[$key] = $value;
            }
        }
    }
}

return $config;
