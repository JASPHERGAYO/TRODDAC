<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['officer']);
$pdo  = db();

function parseYmd(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    return ($d && $d->format('Y-m-d') === $raw) ? $raw : '';
}

function csvSafe(?string $val): string
{
    $s = (string)($val ?? '');
    return ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) ? "'" . $s : $s;
}

function dtFilter(string $col, ?string $startDt, ?string $endDt): array
{
    if ($startDt !== null && $endDt !== null) {
        return ["$col >= ? AND $col <= ?", [$startDt, $endDt]];
    }
    return ['1=1', []];
}

$curDateStr = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
$curDate    = new DateTimeImmutable($curDateStr);

$range   = (string)($_GET['range'] ?? '30d');
$fromRaw = parseYmd((string)($_GET['from'] ?? ''));
$toRaw   = parseYmd((string)($_GET['to'] ?? ''));
$allowedRanges = ['7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 90 days', 'all' => 'All time'];

if ($fromRaw !== '' || $toRaw !== '') {
    $fromDate = $fromRaw !== '' ? $fromRaw : ($toRaw !== '' ? $toRaw : $curDateStr);
    $toDate   = $toRaw !== '' ? $toRaw : $curDateStr;
    if ($fromDate > $toDate) {
        [$fromDate, $toDate] = [$toDate, $fromDate];
    }
    $range   = 'custom';
    $startDt = $fromDate . ' 00:00:00';
    $endDt   = $toDate . ' 23:59:59';
    $periodLabel = $fromDate . ' to ' . $toDate;
} else {
    if (!isset($allowedRanges[$range])) {
        $range = '30d';
    }
    if ($range === 'all') {
        $fromDate = '';
        $toDate   = '';
        $startDt  = null;
        $endDt    = null;
        $periodLabel = 'All time';
    } else {
        $daysBack = match ($range) {
            '7d'  => 6,
            '90d' => 89,
            default => 29,
        };
        $fromDate = $curDate->modify('-' . $daysBack . ' days')->format('Y-m-d');
        $toDate   = $curDateStr;
        $startDt  = $fromDate . ' 00:00:00';
        $endDt    = $toDate . ' 23:59:59';
        $periodLabel = $allowedRanges[$range];
    }
}

$hasReports      = schemaHas('passenger_reports');
$hasDecisions    = schemaHas('engine_decisions');
$hasDispatchMode = schemaHas('rotation_settings', 'dispatch_mode');

[$bWhere, $bParams] = dtFilter('requested_at', $startDt, $endDt);
[$aWhere, $aParams] = dtFilter('start_datetime', $startDt, $endDt);
[$rWhere, $rParams] = dtFilter('r.created_at', $startDt, $endDt);
[$dWhere, $dParams] = dtFilter('created_at', $startDt, $endDt);

/* 1. Bookings KPI summary */
$bkKpiSt = $pdo->prepare(
    "SELECT COUNT(*) AS total_bookings,
            COALESCE(SUM(status = 'completed'), 0) AS completed_cnt,
            COALESCE(SUM(status IN ('cancelled','rejected')), 0) AS cancelled_cnt,
            COALESCE(SUM(CASE WHEN status = 'completed' THEN COALESCE(final_fare, estimated_fare) ELSE 0 END), 0) AS revenue,
            COALESCE(SUM(CASE WHEN status = 'completed' THEN distance_km ELSE 0 END), 0) AS total_km,
            ROUND(AVG(CASE WHEN assigned_at IS NOT NULL THEN GREATEST(0, TIMESTAMPDIFF(MINUTE, requested_at, assigned_at)) END), 1) AS avg_assign_min
       FROM bookings
      WHERE $bWhere"
);
$bkKpiSt->execute($bParams);
$bkKpi = $bkKpiSt->fetch() ?: [];

/* 2. Route assignment KPI summary */
$raKpiSt = $pdo->prepare(
    "SELECT COUNT(*) AS total_assign,
            COALESCE(SUM(status = 'completed'), 0) AS completed_assign,
            COALESCE(SUM(status = 'missed'), 0) AS missed_assign,
            COALESCE(SUM(status = 'active'), 0) AS active_assign,
            COALESCE(SUM(status = 'scheduled'), 0) AS scheduled_assign
       FROM route_assignments
      WHERE $aWhere"
);
$raKpiSt->execute($aParams);
$raKpi = $raKpiSt->fetch() ?: [];

/* 3. Passenger reports KPI summary */
$rpKpi = ['total_reports' => 0, 'open_reports' => 0];
if ($hasReports) {
    $rpKpiSt = $pdo->prepare(
        "SELECT COUNT(*) AS total_reports,
                COALESCE(SUM(r.status IN ('new','in_review')), 0) AS open_reports
           FROM passenger_reports r
          WHERE $rWhere"
    );
    $rpKpiSt->execute($rParams);
    $rpKpi = $rpKpiSt->fetch() ?: $rpKpi;
}

/* 4. Per-driver performance & rotation fairness */
$rpJoin = '';
$drvParams = array_merge($bParams, $aParams);
if ($hasReports) {
    $rpJoin = "LEFT JOIN (
                   SELECT b.driver_id, COUNT(*) AS report_count
                     FROM passenger_reports r
                     JOIN bookings b ON b.id = r.booking_id
                    WHERE r.status <> 'dismissed' AND b.driver_id IS NOT NULL AND $rWhere
                    GROUP BY b.driver_id
               ) rp ON rp.driver_id = d.id";
    $drvParams = array_merge($drvParams, $rParams);
}
$drvSt = $pdo->prepare(
    "SELECT d.id AS driver_id, u.full_name, u.username, d.status AS driver_status,
            COALESCE(tu.body_number, tu.plate_number, '') AS unit_no,
            COALESCE(bk.trips_completed, 0) AS trips_completed,
            COALESCE(bk.trips_cancelled, 0) AS trips_cancelled,
            COALESCE(bk.trips_km, 0) AS trips_km,
            COALESCE(bk.fare_revenue, 0) AS fare_revenue,
            COALESCE(ra.assign_total, 0) AS assign_total,
            COALESCE(ra.assign_completed, 0) AS assign_completed,
            COALESCE(ra.assign_missed, 0) AS assign_missed,
            ra.last_assigned_at,
            " . ($hasReports ? 'COALESCE(rp.report_count, 0)' : '0') . " AS report_count
       FROM drivers d
       JOIN users u ON u.id = d.user_id
       LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
       LEFT JOIN (
           SELECT driver_id,
                  COALESCE(SUM(status = 'completed'), 0) AS trips_completed,
                  COALESCE(SUM(status IN ('cancelled','rejected')), 0) AS trips_cancelled,
                  COALESCE(SUM(CASE WHEN status = 'completed' THEN distance_km ELSE 0 END), 0) AS trips_km,
                  COALESCE(SUM(CASE WHEN status = 'completed' THEN COALESCE(final_fare, estimated_fare) ELSE 0 END), 0) AS fare_revenue
             FROM bookings
            WHERE driver_id IS NOT NULL AND $bWhere
            GROUP BY driver_id
       ) bk ON bk.driver_id = d.id
       LEFT JOIN (
           SELECT driver_id,
                  COUNT(*) AS assign_total,
                  COALESCE(SUM(status = 'completed'), 0) AS assign_completed,
                  COALESCE(SUM(status = 'missed'), 0) AS assign_missed,
                  MAX(start_datetime) AS last_assigned_at
             FROM route_assignments
            WHERE $aWhere
            GROUP BY driver_id
       ) ra ON ra.driver_id = d.id
       $rpJoin
      WHERE d.is_active = 1 AND u.is_active = 1
      ORDER BY assign_total DESC, trips_completed DESC, u.full_name ASC"
);
$drvSt->execute($drvParams);
$driverRows = $drvSt->fetchAll();

/* 5. Per-route utilization & reliability */
$edJoin = '';
$rtParams = $aParams;
if ($hasDecisions) {
    $edJoin = "LEFT JOIN (
                   SELECT route_id, COUNT(*) AS unfilled_events
                     FROM engine_decisions
                    WHERE decision = 'unfilled' AND route_id IS NOT NULL AND $dWhere
                    GROUP BY route_id
               ) ed ON ed.route_id = r.id";
    $rtParams = array_merge($rtParams, $dParams);
}
$dispatchExpr = $hasDispatchMode ? "COALESCE(rs.dispatch_mode, 'fair_rotation')" : "'fair_rotation'";
$rtSt = $pdo->prepare(
    "SELECT r.id AS route_id, r.code, r.name, r.is_active,
            $dispatchExpr AS dispatch_mode,
            COALESCE(rs.auto_assign_enabled, 1) AS auto_assign_enabled,
            COALESCE(el.eligible_drivers, 0) AS eligible_drivers,
            COALESCE(ra.assign_total, 0) AS assign_total,
            COALESCE(ra.assign_completed, 0) AS assign_completed,
            COALESCE(ra.assign_missed, 0) AS assign_missed,
            " . ($hasDecisions ? 'COALESCE(ed.unfilled_events, 0)' : '0') . " AS unfilled_events
       FROM routes r
       LEFT JOIN rotation_settings rs ON rs.route_id = r.id
       LEFT JOIN (
           SELECT e.route_id, COUNT(*) AS eligible_drivers
             FROM driver_route_eligibility e
             JOIN drivers d ON d.id = e.driver_id
             JOIN users u ON u.id = d.user_id
            WHERE e.is_eligible = 1 AND d.is_active = 1 AND u.is_active = 1
            GROUP BY e.route_id
       ) el ON el.route_id = r.id
       LEFT JOIN (
           SELECT route_id,
                  COUNT(*) AS assign_total,
                  COALESCE(SUM(status = 'completed'), 0) AS assign_completed,
                  COALESCE(SUM(status = 'missed'), 0) AS assign_missed
             FROM route_assignments
            WHERE $aWhere
            GROUP BY route_id
       ) ra ON ra.route_id = r.id
       $edJoin
      ORDER BY r.is_active DESC, assign_total DESC, r.code ASC"
);
$rtSt->execute($rtParams);
$routeRows = $rtSt->fetchAll();

/* CSV exports before any HTML output */
$export = (string)($_GET['export'] ?? '');
if ($export === 'drivers' || $export === 'routes') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="troddac-' . $export . '-' . $curDateStr . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    if ($export === 'drivers') {
        fputcsv($out, [
            'Driver', 'Username', 'Unit No.', 'Status',
            'Trips Completed', 'Trips Cancelled', 'Total Distance (km)', 'Fare Revenue (PHP)',
            'Route Assignments', 'Routes Completed', 'Routes Missed', 'Passenger Reports',
        ]);
        foreach ($driverRows as $row) {
            fputcsv($out, [
                csvSafe((string)$row['full_name']),
                csvSafe((string)$row['username']),
                csvSafe((string)$row['unit_no']),
                csvSafe((string)$row['driver_status']),
                (string)(int)$row['trips_completed'],
                (string)(int)$row['trips_cancelled'],
                number_format((float)$row['trips_km'], 2, '.', ''),
                number_format((float)$row['fare_revenue'], 2, '.', ''),
                (string)(int)$row['assign_total'],
                (string)(int)$row['assign_completed'],
                (string)(int)$row['assign_missed'],
                (string)(int)$row['report_count'],
            ]);
        }
    } else {
        fputcsv($out, [
            'Route Code', 'Route Name', 'Active', 'Dispatch Mode', 'Auto-Assign',
            'Eligible Drivers', 'Assignments', 'Completed', 'Missed', 'Unfilled Slots', 'Reliability (%)',
        ]);
        foreach ($routeRows as $row) {
            $finished = (int)$row['assign_completed'] + (int)$row['assign_missed'];
            $rel = $finished > 0 ? number_format(((int)$row['assign_completed'] / $finished) * 100, 1, '.', '') : '100.0';
            fputcsv($out, [
                csvSafe((string)$row['code']),
                csvSafe((string)$row['name']),
                (int)$row['is_active'] === 1 ? 'Yes' : 'No',
                csvSafe((string)$row['dispatch_mode']),
                (int)$row['auto_assign_enabled'] === 1 ? 'On' : 'Off',
                (string)(int)$row['eligible_drivers'],
                (string)(int)$row['assign_total'],
                (string)(int)$row['assign_completed'],
                (string)(int)$row['assign_missed'],
                (string)(int)$row['unfilled_events'],
                $rel,
            ]);
        }
    }
    fclose($out);
    exit;
}

/* 6. Daily booking trend (last 14 active days inside period) */
$dailySt = $pdo->prepare(
    "SELECT DATE(requested_at) AS day,
            COUNT(*) AS total_cnt,
            COALESCE(SUM(status = 'completed'), 0) AS completed_cnt,
            COALESCE(SUM(CASE WHEN status = 'completed' THEN COALESCE(final_fare, estimated_fare) ELSE 0 END), 0) AS revenue
       FROM bookings
      WHERE $bWhere
      GROUP BY DATE(requested_at)
      ORDER BY day DESC
      LIMIT 14"
);
$dailySt->execute($bParams);
$dailyRows = array_reverse($dailySt->fetchAll());
$maxDaily  = max(1, ...array_map(static fn(array $r): int => (int)$r['total_cnt'], $dailyRows ?: [['total_cnt' => 1]]));

/* 7. Peak booking hours + top corridors */
$hourSt = $pdo->prepare(
    "SELECT HOUR(requested_at) AS hr, COUNT(*) AS cnt, COALESCE(SUM(status = 'completed'), 0) AS completed_cnt
       FROM bookings
      WHERE $bWhere
      GROUP BY HOUR(requested_at)
      ORDER BY cnt DESC, hr ASC
      LIMIT 8"
);
$hourSt->execute($bParams);
$hourRows = $hourSt->fetchAll();
$maxHour  = max(1, ...array_map(static fn(array $r): int => (int)$r['cnt'], $hourRows ?: [['cnt' => 1]]));

$corrSt = $pdo->prepare(
    "SELECT pickup_label, dest_label, COUNT(*) AS cnt,
            ROUND(AVG(CASE WHEN status = 'completed' THEN COALESCE(final_fare, estimated_fare) ELSE estimated_fare END), 2) AS avg_fare
       FROM bookings
      WHERE $bWhere
      GROUP BY pickup_label, dest_label
      ORDER BY cnt DESC
      LIMIT 5"
);
$corrSt->execute($bParams);
$corridors = $corrSt->fetchAll();

/* Fairness summary calculations across active drivers */
$assignCounts = array_map(static fn(array $d): int => (int)$d['assign_total'], $driverRows);
$minAssign = $assignCounts ? min($assignCounts) : 0;
$maxAssign = $assignCounts ? max($assignCounts) : 0;
$avgAssign = $assignCounts ? array_sum($assignCounts) / count($assignCounts) : 0.0;
$spread    = $maxAssign - $minAssign;
$maxDriverShifts = max(1, $maxAssign);

$fairnessLabel = $spread <= 1 ? 'Balanced' : ($spread <= 3 ? 'Moderate spread' : 'Needs review');
$fairnessClass = $spread <= 1 ? 'completed' : ($spread <= 3 ? 'pending' : 'expired-badge');

$totalBookings  = (int)($bkKpi['total_bookings'] ?? 0);
$completedTrips = (int)($bkKpi['completed_cnt'] ?? 0);
$cancelledTrips = (int)($bkKpi['cancelled_cnt'] ?? 0);
$revenueTotal   = (float)($bkKpi['revenue'] ?? 0);
$avgFare        = $completedTrips > 0 ? $revenueTotal / $completedTrips : 0.0;
$completionRate = $totalBookings > 0 ? round(($completedTrips / $totalBookings) * 100, 1) : 0.0;
$avgAssignMin   = $bkKpi['avg_assign_min'] !== null ? number_format((float)$bkKpi['avg_assign_min'], 1) . ' min' : 'N/A';

$queryBase = $range === 'custom'
    ? ['from' => $fromDate, 'to' => $toDate]
    : ['range' => $range];
$exportDriversHref = 'officer_analytics.php?' . http_build_query($queryBase + ['export' => 'drivers']);
$exportRoutesHref  = 'officer_analytics.php?' . http_build_query($queryBase + ['export' => 'routes']);

dashHeader('Association analytics', 'officer_analytics.php');
?>
        <div class="greet">
            <div>
                <h2>Association analytics &amp; fairness</h2>
                <p>Trip volume, route utilization, and rotation fairness &middot; <?= e($periodLabel) ?></p>
            </div>
            <div class="cta-actions">
                <a class="btn ghost" href="<?= e($exportDriversHref) ?>">Export Drivers CSV</a>
                <a class="btn ghost" href="<?= e($exportRoutesHref) ?>">Export Routes CSV</a>
            </div>
        </div>

        <div class="panel glass">
            <div class="range-bar">
                <div class="range-chips" role="navigation" aria-label="Time window">
                    <?php foreach ($allowedRanges as $rk => $rLabel): ?>
                        <a class="range-chip<?= $range === $rk ? ' active' : '' ?>" href="officer_analytics.php?range=<?= e($rk) ?>"><?= e($rLabel) ?></a>
                    <?php endforeach; ?>
                </div>
                <form method="get" action="officer_analytics.php" class="range-custom">
                    <input type="date" name="from" value="<?= e($fromDate) ?>" aria-label="From date">
                    <input type="date" name="to" value="<?= e($toDate) ?>" aria-label="To date">
                    <button class="btn" type="submit">Apply</button>
                </form>
            </div>
        </div>

        <div class="row stats">
            <div class="stat-card glass">
                <div class="stat-top"><span class="chip"><?= icon('ticket') ?></span>Completed trips</div>
                <div class="stat-body"><b><?= $completedTrips ?></b><span class="trend"><?= $completionRate ?>% of <?= $totalBookings ?> &middot; <?= $cancelledTrips ?> cancelled</span></div>
            </div>
            <div class="stat-card glass">
                <div class="stat-top"><span class="chip"><?= icon('coin') ?></span>Fare revenue</div>
                <div class="stat-body"><b>&#8369;<?= number_format($revenueTotal, 0) ?></b><span class="trend">Avg &#8369;<?= number_format($avgFare, 2) ?> &middot; <?= number_format((float)($bkKpi['total_km'] ?? 0), 1) ?> km</span></div>
            </div>
            <div class="stat-card glass">
                <div class="stat-top"><span class="chip"><?= icon('clock') ?></span>Pickup response</div>
                <div class="stat-body"><b><?= e($avgAssignMin) ?></b><span class="trend">Avg request to assign</span></div>
            </div>
            <div class="stat-card glass">
                <div class="stat-top"><span class="chip"><?= icon('map') ?></span>Route shifts</div>
                <div class="stat-body"><b><?= (int)($raKpi['completed_assign'] ?? 0) ?> / <?= (int)($raKpi['total_assign'] ?? 0) ?></b><span class="trend"><?= (int)($raKpi['missed_assign'] ?? 0) ?> missed &middot; <?= (int)($raKpi['active_assign'] ?? 0) ?> live</span></div>
            </div>
            <div class="stat-card glass">
                <div class="stat-top"><span class="chip"><?= icon('users') ?></span>Rotation spread</div>
                <div class="stat-body"><b><?= $spread ?></b><span class="trend"><span class="pill <?= $fairnessClass ?>"><?= e($fairnessLabel) ?></span></span></div>
            </div>
            <div class="stat-card glass<?= ((int)$rpKpi['open_reports']) > 0 ? ' attn' : '' ?>">
                <div class="stat-top"><span class="chip"><?= icon('flag') ?></span>Reports in period</div>
                <div class="stat-body"><b><?= (int)$rpKpi['total_reports'] ?></b><span class="trend"><?= (int)$rpKpi['open_reports'] ?> open</span></div>
            </div>
        </div>

        <section class="panel glass scroll" aria-labelledby="driver-fairness-title">
            <div class="panel-head">
                <h3 id="driver-fairness-title">Driver performance &amp; rotation fairness</h3>
                <span class="pill <?= $fairnessClass ?>"><?= e($fairnessLabel) ?> &middot; <?= $minAssign ?>–<?= $maxAssign ?> shifts</span>
            </div>
            <p class="fairness-banner">
                Across <?= count($driverRows) ?> active drivers, official route assignments range from <b><?= $minAssign ?></b> to <b><?= $maxAssign ?></b>
                (average <b><?= number_format($avgAssign, 1) ?></b> shifts per driver).
            </p>
            <?php if ($driverRows): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Driver</th>
                            <th>Unit</th>
                            <th>Status</th>
                            <th>Trips</th>
                            <th>Revenue</th>
                            <th>Route shifts</th>
                            <th style="min-width:130px">Rotation share</th>
                            <th>Missed</th>
                            <th>Reports</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($driverRows as $dr):
                            $shifts = (int)$dr['assign_total'];
                            $pct    = (int)round(($shifts / $maxDriverShifts) * 100);
                            $missed = (int)$dr['assign_missed'];
                            $reps   = (int)$dr['report_count'];
                        ?>
                            <tr>
                                <td><b><?= e($dr['full_name']) ?></b><br><span class="muted mono">@<?= e($dr['username']) ?></span></td>
                                <td class="mono"><?= $dr['unit_no'] !== '' ? e($dr['unit_no']) : '<span class="muted">—</span>' ?></td>
                                <td><span class="pill <?= $dr['driver_status'] === 'online' ? 'completed' : ($dr['driver_status'] === 'on_trip' ? 'assigned' : 'off') ?>"><?= e(str_replace('_', ' ', $dr['driver_status'])) ?></span></td>
                                <td><?= (int)$dr['trips_completed'] ?> <span class="muted">(<?= number_format((float)$dr['trips_km'], 1) ?> km)</span></td>
                                <td>&#8369;<?= number_format((float)$dr['fare_revenue'], 2) ?></td>
                                <td><b><?= $shifts ?></b> <span class="muted">(<?= (int)$dr['assign_completed'] ?> done)</span></td>
                                <td>
                                    <div class="bar-track" title="<?= $shifts ?> route shifts">
                                        <div class="bar-fill" style="width:<?= $pct ?>%"></div>
                                    </div>
                                </td>
                                <td><?php if ($missed > 0): ?><span class="pill expired-badge"><?= $missed ?></span><?php else: ?>0<?php endif; ?></td>
                                <td><?php if ($reps > 0): ?><a class="pill <?= $reps >= 2 ? 'expired-badge' : 'pending' ?>" href="officer_reports.php?<?= e(http_build_query(['status' => 'all', 'driver_id' => (int)$dr['driver_id']])) ?>" style="text-decoration:none"><?= $reps ?></a><?php else: ?>0<?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty">No active drivers found.</div>
            <?php endif; ?>
        </section>

        <section class="panel glass scroll" aria-labelledby="route-util-title">
            <div class="panel-head">
                <h3 id="route-util-title">Route utilization &amp; reliability</h3>
                <a class="small-btn ghost" href="operator_assignments.php">Manage routes</a>
            </div>
            <?php if ($routeRows): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Route</th>
                            <th>Mode</th>
                            <th>Eligible drivers</th>
                            <th>Assignments</th>
                            <th>Completed</th>
                            <th>Missed</th>
                            <th>Unfilled slots</th>
                            <th style="min-width:140px">Reliability</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($routeRows as $rt):
                            $finished = (int)$rt['assign_completed'] + (int)$rt['assign_missed'];
                            $rel      = $finished > 0 ? round(((int)$rt['assign_completed'] / $finished) * 100, 1) : 100.0;
                            $relClass = $rel >= 90 ? '' : ($rel >= 70 ? ' warn' : ' danger');
                            $modeLbl  = $rt['dispatch_mode'] === 'smart_proximity' ? 'Smart Proximity' : 'Fair Rotation';
                        ?>
                            <tr>
                                <td><span class="mono"><b><?= e($rt['code']) ?></b></span> &middot; <?= e($rt['name']) ?><?= (int)$rt['is_active'] === 0 ? ' <span class="pill off">Disabled</span>' : '' ?></td>
                                <td><span class="pill <?= $rt['dispatch_mode'] === 'smart_proximity' ? 'assigned' : 'passenger' ?>"><?= e($modeLbl) ?></span></td>
                                <td><?= (int)$rt['eligible_drivers'] ?></td>
                                <td><?= (int)$rt['assign_total'] ?></td>
                                <td><?= (int)$rt['assign_completed'] ?></td>
                                <td><?= (int)$rt['assign_missed'] ?></td>
                                <td><?= (int)$rt['unfilled_events'] ?></td>
                                <td>
                                    <div class="dd-flex">
                                        <div class="bar-track" style="flex:1;min-width:72px"><div class="bar-fill<?= $relClass ?>" style="width:<?= (int)round($rel) ?>%"></div></div>
                                        <span class="mono"><?= number_format($rel, 1) ?>%</span>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty">No official routes configured yet.</div>
            <?php endif; ?>
        </section>

        <div class="row two">
            <section class="panel glass" aria-labelledby="daily-trend-title">
                <h3 id="daily-trend-title">Recent daily booking volume</h3>
                <?php if ($dailyRows): ?>
                    <div class="mini-bars">
                        <?php foreach ($dailyRows as $dy):
                            $pct = (int)round(((int)$dy['total_cnt'] / $maxDaily) * 100);
                        ?>
                            <div class="mini-bar-row">
                                <span class="mini-bar-label mono"><?= e($dy['day']) ?></span>
                                <div class="bar-track"><div class="bar-fill" style="width:<?= $pct ?>%"></div></div>
                                <span class="mini-bar-val"><?= (int)$dy['completed_cnt'] ?>/<?= (int)$dy['total_cnt'] ?> &middot; &#8369;<?= number_format((float)$dy['revenue'], 0) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty">No bookings in this period.</div>
                <?php endif; ?>
            </section>

            <section class="panel glass" aria-labelledby="peak-hours-title">
                <h3 id="peak-hours-title">Peak hours &amp; top corridors</h3>
                <?php if ($hourRows): ?>
                    <div class="mini-bars">
                        <?php foreach ($hourRows as $hr):
                            $pct = (int)round(((int)$hr['cnt'] / $maxHour) * 100);
                            $hLabel = sprintf('%02d:00', (int)$hr['hr']);
                        ?>
                            <div class="mini-bar-row">
                                <span class="mini-bar-label mono"><?= e($hLabel) ?></span>
                                <div class="bar-track"><div class="bar-fill" style="width:<?= $pct ?>%"></div></div>
                                <span class="mini-bar-val"><?= (int)$hr['cnt'] ?> trips (<?= (int)$hr['completed_cnt'] ?> done)</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="empty">No booking timestamps in this period.</div>
                <?php endif; ?>

                <?php if ($corridors): ?>
                    <h3 style="margin-top:16px">Most requested corridors</h3>
                    <div class="list">
                        <?php foreach ($corridors as $co): ?>
                            <div class="item">
                                <div class="head">
                                    <b><?= e($co['pickup_label']) ?> &rarr; <?= e($co['dest_label']) ?></b>
                                    <span class="pill completed"><?= (int)$co['cnt'] ?> trips</span>
                                </div>
                                <div class="meta">Avg fare &#8369;<?= number_format((float)$co['avg_fare'], 2) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
<?php dashFooter();
