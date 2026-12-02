<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['officer']);
$pdo = db();

$counts = ['passenger' => 0, 'driver' => 0, 'operator' => 0, 'officer' => 0];
foreach ($pdo->query('SELECT role, COUNT(*) c FROM users WHERE is_active = 1 GROUP BY role') as $r) {
    $counts[$r['role']] = (int)$r['c'];
}
$routes    = (int)$pdo->query('SELECT COUNT(*) FROM routes WHERE is_active = 1')->fetchColumn();
$terminals = (int)$pdo->query('SELECT COUNT(*) FROM terminals WHERE is_active = 1')->fetchColumn();
$fare      = $pdo->query('SELECT name, base_fare, base_distance_km, per_km_rate, minimum_fare FROM fare_matrices WHERE is_active = 1')->fetch();

// Live operations pulse
$driverPulse = $pdo->query("SELECT COALESCE(SUM(d.status = 'online'), 0) AS online_now,
                                   COALESCE(SUM(d.status = 'on_trip'), 0) AS on_trip_now,
                                   COUNT(*) AS total_drivers
                              FROM drivers d JOIN users u ON u.id = d.user_id
                             WHERE d.is_active = 1 AND u.is_active = 1")->fetch();

$tripPulse = $pdo->query("SELECT COALESCE(SUM(status = 'completed' AND DATE(completed_at) = CURDATE()), 0) AS done_today,
                                 COALESCE(SUM(CASE WHEN status = 'completed' AND DATE(completed_at) = CURDATE() THEN COALESCE(final_fare, estimated_fare) ELSE 0 END), 0) AS revenue_today,
                                 COALESCE(SUM(status IN ('available','assigned','en_route','in_progress')), 0) AS open_live
                            FROM bookings")->fetch();

$routePulse = $pdo->query("SELECT COALESCE(SUM(status = 'active'), 0) AS routes_active,
                                  COALESCE(SUM(status = 'scheduled' AND end_datetime > NOW()), 0) AS routes_upcoming
                             FROM route_assignments")->fetch();

// Compliance & fleet alerts
$alerts = [];

$expiringLicenses = $pdo->query("SELECT u.full_name, d.license_number, d.license_expiry, DATEDIFF(d.license_expiry, CURDATE()) AS days_left
                                   FROM drivers d JOIN users u ON u.id = d.user_id
                                  WHERE d.is_active = 1 AND u.is_active = 1
                                    AND d.license_expiry IS NOT NULL
                                    AND d.license_expiry <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                                  ORDER BY d.license_expiry ASC LIMIT 10")->fetchAll();
foreach ($expiringLicenses as $lic) {
    $days = (int)$lic['days_left'];
    if ($days < 0) {
        $alerts[] = [
            'level' => 'danger',
            'text'  => 'License expired for ' . $lic['full_name'] . ' (' . $lic['license_number'] . ') on ' . $lic['license_expiry'] . '.',
            'href'  => 'officer_users.php',
            'link'  => 'View users',
        ];
    } else {
        $alerts[] = [
            'level' => 'warn',
            'text'  => 'License for ' . $lic['full_name'] . ' expires in ' . $days . ' day' . ($days === 1 ? '' : 's') . ' (' . $lic['license_expiry'] . ').',
            'href'  => 'officer_users.php',
            'link'  => 'View users',
        ];
    }
}

$noUnitDrivers = $pdo->query("SELECT u.full_name
                                FROM drivers d JOIN users u ON u.id = d.user_id
                               WHERE d.is_active = 1 AND u.is_active = 1 AND d.default_unit_id IS NULL
                               ORDER BY u.full_name LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
foreach ($noUnitDrivers as $dName) {
    $alerts[] = [
        'level' => 'warn',
        'text'  => $dName . ' has no tricycle unit assigned.',
        'href'  => 'officer_users.php',
        'link'  => 'View users',
    ];
}

$maintUnits = $pdo->query("SELECT COALESCE(plate_number, body_number) AS unit_label
                             FROM tricycle_units WHERE status = 'maintenance' ORDER BY id LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
foreach ($maintUnits as $uLbl) {
    $alerts[] = [
        'level' => 'info',
        'text'  => 'Tricycle unit ' . $uLbl . ' is marked in maintenance.',
        'href'  => 'officer_fleet.php',
        'link'  => 'Manage fleet',
    ];
}

$routesNoDrivers = $pdo->query("SELECT r.code, r.name FROM routes r
                                 WHERE r.is_active = 1
                                   AND NOT EXISTS (
                                       SELECT 1 FROM driver_route_eligibility e
                                         JOIN drivers d ON d.id = e.driver_id
                                         JOIN users u ON u.id = d.user_id
                                        WHERE e.route_id = r.id AND e.is_eligible = 1 AND d.is_active = 1 AND u.is_active = 1
                                   )
                                 ORDER BY r.code LIMIT 10")->fetchAll();
foreach ($routesNoDrivers as $rw) {
    $alerts[] = [
        'level' => 'warn',
        'text'  => 'Route ' . $rw['code'] . ' (' . $rw['name'] . ') has no eligible drivers in its queue.',
        'href'  => 'operator_assignments.php',
        'link'  => 'Fix route',
    ];
}

if (schemaHas('engine_decisions')) {
    $unfilled24 = (int)$pdo->query("SELECT COUNT(*) FROM engine_decisions
                                     WHERE decision = 'unfilled' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    if ($unfilled24 > 0) {
        $alerts[] = [
            'level' => 'info',
            'text'  => $unfilled24 . ' unfilled route slot event' . ($unfilled24 === 1 ? '' : 's') . ' in the last 24 hours.',
            'href'  => 'operator_assignments.php',
            'link'  => 'View routes',
        ];
    }
}

// Passenger reports (the table exists only after migration 012; the dashboard still loads without it).
$hasReports = schemaHas('passenger_reports');
$reportCounts = ['new' => 0, 'in_review' => 0];
$latestReports = [];
if ($hasReports) {
    foreach ($pdo->query("SELECT status, COUNT(*) c FROM passenger_reports WHERE status IN ('new','in_review') GROUP BY status") as $r) {
        $reportCounts[$r['status']] = (int)$r['c'];
    }
    $latestReports = $pdo->query("SELECT r.report_code, r.category, r.subject, r.status, r.created_at, p.full_name
                                    FROM passenger_reports r JOIN users p ON p.id = r.passenger_id
                                   WHERE r.status IN ('new','in_review') ORDER BY r.status = 'new' DESC, r.created_at DESC LIMIT 5")->fetchAll();
}

dashHeader('Officer Dashboard', 'officer_dashboard.php');
?>
        <div class="greet">
            <div>
                <h2>Operations overview</h2>
                <p><?= e($user['full_name']) ?> &middot; Live fleet, compliance, and passenger reports</p>
            </div>
            <a class="small-btn" href="operator_trips.php">Live fleet map</a>
        </div>

        <div class="row stats">
            <a class="stat-card glass" href="operator_trips.php">
                <div class="stat-top"><span class="chip"><?= icon('car') ?></span>Drivers online</div>
                <div class="stat-body"><b><?= (int)$driverPulse['online_now'] ?></b><span class="trend"><?= (int)$driverPulse['on_trip_now'] ?> on trip &middot; <?= (int)$driverPulse['total_drivers'] ?> active</span></div>
            </a>
            <a class="stat-card glass" href="operator_trips.php">
                <div class="stat-top"><span class="chip"><?= icon('ticket') ?></span>Completed today</div>
                <div class="stat-body"><b><?= (int)$tripPulse['done_today'] ?></b><span class="trend">&#8369;<?= number_format((float)$tripPulse['revenue_today'], 0) ?> &middot; <?= (int)$tripPulse['open_live'] ?> live/open</span></div>
            </a>
            <a class="stat-card glass" href="operator_assignments.php">
                <div class="stat-top"><span class="chip"><?= icon('map') ?></span>Official routes</div>
                <div class="stat-body"><b><?= $routes ?> / <?= $terminals ?></b><span class="trend"><?= (int)$routePulse['routes_active'] ?> live &middot; <?= (int)$routePulse['routes_upcoming'] ?> upcoming</span></div>
            </a>
            <a class="stat-card glass<?= $reportCounts['new'] > 0 ? ' attn' : '' ?>" href="#reports">
                <div class="stat-top"><span class="chip"><?= icon('flag') ?></span>Open reports</div>
                <div class="stat-body"><b><?= $reportCounts['new'] + $reportCounts['in_review'] ?></b><span class="trend"><?= $reportCounts['new'] ?> new</span></div>
            </a>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Compliance &amp; fleet alerts</h3>
                <span class="pill <?= $alerts ? 'pending' : 'completed' ?>"><?= $alerts ? count($alerts) . ' alert' . (count($alerts) === 1 ? '' : 's') : 'All clear' ?></span>
            </div>
            <?php if ($alerts): ?>
                <div class="coverage-alerts" style="margin-bottom:0">
                    <?php foreach ($alerts as $al): ?>
                        <div class="coverage-alert <?= e($al['level']) ?> alert-row">
                            <span><?= e($al['text']) ?></span>
                            <?php if ($al['href']): ?><a href="<?= e($al['href']) ?>"><?= e($al['link']) ?></a><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty">No license, fleet, or route coverage issues right now.</div>
            <?php endif; ?>
        </div>

        <div class="row two">
            <div class="panel glass">
                <h3>Active fare rate</h3>
                <?php if ($fare): ?>
                    <p class="note"><b><?= e($fare['name']) ?></b></p>
                    <p class="fare-rate"><b>&#8369;<?= e($fare['per_km_rate']) ?></b> per km</p>
                    <p class="note"><?php if ((float)$fare['base_fare'] > 0): ?>Starting fare &#8369;<?= e($fare['base_fare']) ?> covers the first <?= e(rtrim(rtrim((string)$fare['base_distance_km'], '0'), '.')) ?> km.<br><?php endif; ?>Minimum fare &#8369;<?= e($fare['minimum_fare']) ?>.</p>
                <?php else: ?>
                    <p class="note">No fare rate is active. Passengers cannot book until one is activated.</p>
                <?php endif; ?>
                <p class="panel-foot"><a class="small-btn ghost" href="officer_fares.php">Manage fare rates</a></p>
            </div>
            <div class="panel glass">
                <h3>Association directory</h3>
                <dl class="kv compact">
                    <dt>Active drivers</dt><dd><?= $counts['driver'] ?></dd>
                    <dt>Operators</dt><dd><?= $counts['operator'] ?></dd>
                    <dt>Passengers</dt><dd><?= $counts['passenger'] ?></dd>
                    <dt>Routes / terminals</dt><dd><?= $routes ?> / <?= $terminals ?></dd>
                </dl>
                <div class="actions">
                    <a class="small-btn ghost" href="officer_users.php">Manage users</a>
                    <a class="small-btn ghost" href="operator_assignments.php">Manage routes</a>
                    <a class="small-btn ghost" href="officer_analytics.php">Association analytics</a>
                </div>
            </div>
        </div>

        <div class="panel glass" id="reports">
            <div class="panel-head">
                <h3>Passenger reports</h3>
                <?php if ($hasReports): ?><span class="pill pending"><?= $reportCounts['new'] ?> new</span><?php endif; ?>
            </div>
            <?php if (!$hasReports): ?>
                <p class="note"><?= e(SCHEMA_HELP) ?></p>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($latestReports as $r): ?>
                        <a class="item" href="officer_reports.php">
                            <div class="head"><span class="mono"><?= e($r['report_code']) ?></span><span class="pill <?= $r['status'] === 'new' ? 'pending' : 'assigned' ?>"><?= $r['status'] === 'new' ? 'New' : 'In review' ?></span></div>
                            <div class="route"><b><?= e($r['subject']) ?></b></div>
                            <div class="meta"><?= e($r['full_name']) ?> &middot; <?= timeTag($r['created_at']) ?></div>
                        </a>
                    <?php endforeach; ?>
                    <?php if (!$latestReports): ?><div class="empty">No open reports. Nice and quiet.</div><?php endif; ?>
                </div>
                <p class="panel-foot"><a href="officer_reports.php">Open all reports (<?= $reportCounts['new'] + $reportCounts['in_review'] ?> open)</a></p>
            <?php endif; ?>
        </div>
<?php dashFooter();
