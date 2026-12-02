<?php
// GET  -  read-only picture of Module B for operators and officers: assignments, engine runs and decisions.
require __DIR__ . '/../config/auth.php';
require __DIR__ . '/../config/api.php';
require __DIR__ . '/../lib/AssignmentEngine.php';
requireApiRole(['operator', 'officer'], false, true);
$pdo = db();
AssignmentEngine::runIfDue($pdo);

$stats = $pdo->query("SELECT
        SUM(status = 'active') AS active_now,
        SUM(status = 'scheduled' AND end_datetime > NOW()) AS upcoming,
        SUM(status = 'completed' AND assignment_date = CURDATE()) AS completed_today,
        SUM(status = 'missed' AND assignment_date = CURDATE()) AS missed_today
    FROM route_assignments")->fetch();

$rows = $pdo->query("SELECT ra.id, ra.status, ra.source, ra.start_datetime, ra.end_datetime, ra.rotation_cycle, ra.queue_position, ra.notes,
                            r.code, r.name AS route_name, ot.name AS origin, dt.name AS destination,
                            u.full_name AS driver_name, COALESCE(tu.plate_number, tu.body_number) AS plate_number
                       FROM route_assignments ra
                       JOIN routes r ON r.id = ra.route_id
                       JOIN terminals ot ON ot.id = r.origin_terminal_id
                       JOIN terminals dt ON dt.id = r.destination_terminal_id
                       JOIN drivers d ON d.id = ra.driver_id
                       JOIN users u ON u.id = d.user_id
                       LEFT JOIN tricycle_units tu ON tu.id = ra.unit_id
                      WHERE ra.assignment_date >= CURDATE() OR ra.status IN ('scheduled','active')
                      ORDER BY FIELD(ra.status, 'active', 'scheduled', 'completed', 'missed', 'cancelled'), ra.start_datetime
                      LIMIT 120")->fetchAll();

$runs = $pdo->query("SELECT id, started_at, now_used, run_source, assigned_count, skipped_count, unfilled_count, activated_count, completed_count, missed_count, error_message
                       FROM engine_runs ORDER BY id DESC LIMIT 5")->fetchAll();

$decisions = $pdo->query("SELECT x.created_at, x.decision, x.reason, x.slot_start, r.code, u.full_name AS driver_name
                            FROM engine_decisions x
                            LEFT JOIN routes r ON r.id = x.route_id
                            LEFT JOIN drivers d ON d.id = x.driver_id
                            LEFT JOIN users u ON u.id = d.user_id
                           WHERE x.decision IN ('assigned','skipped','unfilled','missed')
                           ORDER BY x.id DESC LIMIT 40")->fetchAll();

// ---- Live route network + smart coverage alerts for the map ----
$terminals = [];
foreach ($pdo->query('SELECT id, name, address, latitude, longitude FROM terminals WHERE is_active = 1 ORDER BY name') as $t) {
    $terminals[] = [
        'id'      => (int)$t['id'],
        'name'    => $t['name'],
        'address' => $t['address'],
        'lat'     => (float)$t['latitude'],
        'lng'     => (float)$t['longitude'],
    ];
}

$hasMode = schemaHas('rotation_settings', 'dispatch_mode');
$modeCol = $hasMode ? "COALESCE(rs.dispatch_mode, 'fair_rotation')" : "'fair_rotation'";
$netRoutesSql = "SELECT r.id, r.code, r.name, r.distance_km, r.est_duration_min, r.is_active, r.path_json,
                        $modeCol AS dispatch_mode,
                        ot.name AS origin_name, ot.latitude AS o_lat, ot.longitude AS o_lng,
                        dt.name AS dest_name, dt.latitude AS d_lat, dt.longitude AS d_lng,
                        (SELECT COUNT(*) FROM route_assignments ra
                          WHERE ra.route_id = r.id AND ra.status IN ('active','scheduled') AND ra.end_datetime > NOW()) AS active_count,
                        (SELECT COUNT(*) FROM driver_route_eligibility e
                           JOIN drivers d ON d.id = e.driver_id
                           JOIN users u ON u.id = d.user_id
                          WHERE e.route_id = r.id AND e.is_eligible = 1 AND d.is_active = 1 AND u.is_active = 1) AS eligible_count
                   FROM routes r
                   JOIN terminals ot ON ot.id = r.origin_terminal_id
                   JOIN terminals dt ON dt.id = r.destination_terminal_id
                   LEFT JOIN rotation_settings rs ON rs.route_id = r.id
                  ORDER BY r.is_active DESC, r.code ASC";

$netRoutes = [];
foreach ($pdo->query($netRoutesSql) as $r) {
    $geo = json_decode((string)($r['path_json'] ?? ''), true);
    if (!is_array($geo) || count($geo) < 2) {
        $geo = [[(float)$r['o_lat'], (float)$r['o_lng']], [(float)$r['d_lat'], (float)$r['d_lng']]];
    }
    $netRoutes[] = [
        'id'             => (int)$r['id'],
        'code'           => $r['code'],
        'name'           => $r['name'],
        'distance_km'    => (float)$r['distance_km'],
        'duration_min'   => (int)$r['est_duration_min'],
        'is_active'      => (int)$r['is_active'] === 1,
        'dispatch_mode'  => $r['dispatch_mode'],
        'origin'         => ['name' => $r['origin_name'], 'lat' => (float)$r['o_lat'], 'lng' => (float)$r['o_lng']],
        'dest'           => ['name' => $r['dest_name'], 'lat' => (float)$r['d_lat'], 'lng' => (float)$r['d_lng']],
        'geometry'       => $geo,
        'active_count'   => (int)$r['active_count'],
        'eligible_count' => (int)$r['eligible_count'],
    ];
}

$netDrivers = [];
foreach ($pdo->query("SELECT d.id, u.full_name, d.status, COALESCE(tu.plate_number, tu.body_number) AS plate,
                             d.last_latitude, d.last_longitude, d.last_seen_at
                        FROM drivers d
                        JOIN users u ON u.id = d.user_id
                        LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
                       WHERE d.is_active = 1 AND u.is_active = 1
                         AND d.status IN ('online','on_trip')
                         AND d.last_latitude IS NOT NULL AND d.last_longitude IS NOT NULL
                       ORDER BY u.full_name") as $d) {
    $netDrivers[] = [
        'id'      => (int)$d['id'],
        'name'    => $d['full_name'],
        'status'  => $d['status'],
        'plate'   => $d['plate'],
        'lat'     => (float)$d['last_latitude'],
        'lng'     => (float)$d['last_longitude'],
        'seen_at' => $d['last_seen_at'],
    ];
}

$unfilledRoutes = $pdo->query("SELECT DISTINCT r.id, r.code
                                 FROM engine_decisions x
                                 JOIN routes r ON r.id = x.route_id
                                WHERE x.decision = 'unfilled' AND r.is_active = 1
                                  AND x.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchAll(PDO::FETCH_KEY_PAIR);

$alerts = [];
foreach ($netRoutes as $r) {
    if (!$r['is_active']) {
        continue;
    }
    if ($r['eligible_count'] === 0) {
        $alerts[] = ['level' => 'warn', 'code' => $r['code'], 'message' => 'Route ' . $r['code'] . ' has no eligible drivers in its queue.'];
    }
    if (isset($unfilledRoutes[$r['id']])) {
        $alerts[] = ['level' => 'warn', 'code' => $r['code'], 'message' => 'Route ' . $r['code'] . ' had unfilled slot(s) in the last 24 hours.'];
    }
    $nearby = false;
    foreach ($netDrivers as $drv) {
        if ($drv['status'] === 'online' && haversineKm($drv['lat'], $drv['lng'], $r['origin']['lat'], $r['origin']['lng']) <= 3.0) {
            $nearby = true;
            break;
        }
    }
    if (!$nearby) {
        $alerts[] = ['level' => 'info', 'code' => $r['code'], 'message' => 'No online drivers are within 3 km of ' . $r['origin']['name'] . ' (' . $r['code'] . ').'];
    }
}

jsonOut([
    'ok'          => true,
    'stats'       => array_map('intval', $stats),
    'assignments' => $rows,
    'runs'        => $runs,
    'decisions'   => $decisions,
    'network'     => [
        'terminals' => $terminals,
        'routes'    => $netRoutes,
        'drivers'   => $netDrivers,
        'alerts'    => $alerts,
    ],
]);
