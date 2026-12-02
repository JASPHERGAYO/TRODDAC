<?php
// GET  -  read-only view of passenger trips, live fleet positions and coverage-gap alerts for operators and officers.
require __DIR__ . '/../config/auth.php';
require __DIR__ . '/../config/api.php';
require __DIR__ . '/../lib/Bookings.php';
requireApiRole(['operator', 'officer'], false, true);
$pdo = db();
Bookings::expireStale($pdo);

$map = static function (array $b, bool $withGeometry = false): array {
    $p = bookingPayload($b, $withGeometry);
    $p['passenger'] = ['name' => $b['passenger_name'], 'phone' => $b['passenger_phone']];
    $p['driver'] = driverBlock($b);
    return $p;
};
$liveRows   = $pdo->query(BOOKING_SELECT . " WHERE b.status IN ('assigned','en_route','in_progress') ORDER BY b.assigned_at DESC LIMIT 50")->fetchAll();
$openRows   = $pdo->query(BOOKING_SELECT . " WHERE b.status = 'available' ORDER BY b.requested_at ASC LIMIT 50")->fetchAll();
$recentRows = $pdo->query(BOOKING_SELECT . " WHERE b.status IN ('completed','cancelled','rejected') ORDER BY b.updated_at DESC, b.id DESC LIMIT 30")->fetchAll();
$online     = (int)$pdo->query("SELECT COUNT(*) FROM drivers d JOIN users u ON u.id = d.user_id WHERE d.status = 'online' AND d.is_active = 1 AND u.is_active = 1")->fetchColumn();

$drivers = [];
foreach ($pdo->query("SELECT d.id, u.full_name, d.status, COALESCE(tu.plate_number, tu.body_number) AS plate,
                             d.last_latitude, d.last_longitude, d.last_seen_at
                        FROM drivers d
                        JOIN users u ON u.id = d.user_id
                        LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
                       WHERE d.is_active = 1 AND u.is_active = 1
                         AND d.status IN ('online','on_trip')
                         AND d.last_latitude IS NOT NULL AND d.last_longitude IS NOT NULL
                       ORDER BY u.full_name") as $d) {
    $drivers[] = [
        'id'      => (int)$d['id'],
        'name'    => $d['full_name'],
        'status'  => $d['status'],
        'plate'   => $d['plate'],
        'lat'     => (float)$d['last_latitude'],
        'lng'     => (float)$d['last_longitude'],
        'seen_at' => $d['last_seen_at'],
    ];
}

$open   = array_map(static fn(array $b) => $map($b, true), $openRows);
$live   = array_map(static fn(array $b) => $map($b, true), $liveRows);
$recent = array_map(static fn(array $b) => $map($b, false), $recentRows);

$alerts = [];
if (count($open) > 0 && $online === 0) {
    $alerts[] = ['level' => 'warn', 'message' => count($open) . ' open booking(s) waiting, but no drivers are currently online.'];
}

$nowTs = time();
foreach ($open as &$b) {
    $nearestKm = null;
    foreach ($drivers as $drv) {
        if ($drv['status'] !== 'online') {
            continue;
        }
        $km = haversineKm($drv['lat'], $drv['lng'], $b['pickup']['lat'], $b['pickup']['lng']);
        if ($nearestKm === null || $km < $nearestKm) {
            $nearestKm = round($km, 2);
        }
    }
    $b['nearest_driver_km'] = $nearestKm;
    $waitMin = !empty($b['requested_at']) ? max(0, (int)floor(($nowTs - strtotime((string)$b['requested_at'])) / 60)) : 0;
    $b['waiting_min'] = $waitMin;

    if ($online > 0 && ($nearestKm === null || $nearestKm > 3.0)) {
        $alerts[] = [
            'level'      => 'warn',
            'booking_id' => $b['id'],
            'message'    => 'Booking ' . $b['code'] . ' (' . $b['pickup']['label'] . ') has no online driver within 3 km.',
        ];
    } elseif ($waitMin >= 5) {
        $alerts[] = [
            'level'      => 'info',
            'booking_id' => $b['id'],
            'message'    => 'Booking ' . $b['code'] . ' has been waiting ' . $waitMin . ' min for a driver.',
        ];
    }
}
unset($b);

jsonOut([
    'ok'             => true,
    'online_drivers' => $online,
    'open'           => $open,
    'live'           => $live,
    'recent'         => $recent,
    'drivers'        => $drivers,
    'alerts'         => $alerts,
]);
