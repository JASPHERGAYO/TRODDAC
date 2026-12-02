<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['operator']);
$pdo = db();

require __DIR__ . '/lib/Bookings.php';
Bookings::expireStale($pdo);
$pending = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'available'")->fetchColumn();
$live    = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status IN ('assigned','en_route','in_progress')")->fetchColumn();
$online  = (int)$pdo->query("SELECT COUNT(*) FROM drivers WHERE status = 'online' AND is_active = 1")->fetchColumn();
$board   = $pdo->query('SELECT driver_name, availability, default_unit_plate, active_booking_code, next_route_code, next_route_start FROM v_driver_board ORDER BY driver_name')->fetchAll();

// Smart routing coverage warnings (routes without eligible drivers or unfilled slots in the last 24h)
$routesWithoutDrivers = $pdo->query("SELECT r.code, r.name FROM routes r
                                      WHERE r.is_active = 1
                                        AND NOT EXISTS (
                                            SELECT 1 FROM driver_route_eligibility e
                                              JOIN drivers d ON d.id = e.driver_id
                                              JOIN users u ON u.id = d.user_id
                                             WHERE e.route_id = r.id AND e.is_eligible = 1 AND d.is_active = 1 AND u.is_active = 1
                                        )
                                      ORDER BY r.code")->fetchAll();
$unfilledCount = (int)$pdo->query("SELECT COUNT(*) FROM engine_decisions
                                    WHERE decision = 'unfilled' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();

dashHeader('Operator Dashboard', 'operator_dashboard.php');
?>
        <div class="greet"><div><h2>Hello, <?= e($user['full_name']) ?></h2><p>Monitoring overview.</p></div></div>
        <div class="panel glass cta-panel">
            <div class="cta-lead">
                <span class="cta-ico"><?= icon('map') ?></span>
                <div><b><?= $pending ?> open booking(s) waiting for a driver</b><div class="hint" style="margin:0">Online drivers accept bookings themselves. You can follow every trip here.</div></div>
            </div>
            <a class="btn" href="operator_trips.php">View trips</a>
        </div>
        <?php if ($routesWithoutDrivers || $unfilledCount > 0): ?>
            <div class="panel glass">
                <div class="panel-head">
                    <h3>Route coverage alerts</h3>
                    <a href="operator_assignments.php">Open Official routes</a>
                </div>
                <div class="coverage-alerts" style="margin-bottom:0">
                    <?php foreach ($routesWithoutDrivers as $rw): ?>
                        <div class="coverage-alert warn">Route <?= e($rw['code']) ?> (<?= e($rw['name']) ?>) has no eligible drivers in its rotation queue.</div>
                    <?php endforeach; ?>
                    <?php if ($unfilledCount > 0): ?>
                        <div class="coverage-alert info"><?= $unfilledCount ?> unfilled route slot event(s) recorded in the last 24 hours.</div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="row stats">
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('ticket') ?></span>Open bookings</div><div class="stat-body"><b><?= $pending ?></b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('map') ?></span>Trips in progress</div><div class="stat-body"><b><?= $live ?></b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('car') ?></span>Drivers online</div><div class="stat-body"><b><?= $online ?></b></div></div>
        </div>
        <div class="panel glass scroll">
            <h3>Driver availability board</h3>
            <table>
                <thead><tr><th>Driver</th><th>Availability</th><th>Unit</th><th>Passenger trip</th><th>Next official route</th></tr></thead>
                <tbody>
                <?php foreach ($board as $d): ?>
                    <tr><td><?= e($d['driver_name']) ?></td><td><span class="pill <?= $d['availability'] === 'offline' ? 'off' : 'operator' ?>"><?= e(str_replace('_', '-', $d['availability'])) ?></span></td>
                        <td><?= e($d['default_unit_plate']) ?></td><td class="mono"><?= e($d['active_booking_code']) ?></td>
                        <td><?= e($d['next_route_code'] ? $d['next_route_code'] . ' at ' . $d['next_route_start'] : '') ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$board): ?><tr><td colspan="5" class="hint">No drivers registered.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
<?php dashFooter();
