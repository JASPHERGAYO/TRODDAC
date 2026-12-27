<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['operator']);
$pdo = db();

require __DIR__ . '/lib/Bookings.php';
require __DIR__ . '/lib/AssignmentEngine.php';
Bookings::expireStale($pdo);
AssignmentEngine::runIfDue($pdo, 60);

$hasOpCol = schemaHas('drivers', 'operator_id');
$pending = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'available'")->fetchColumn();
$live    = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status IN ('assigned','en_route','in_progress')")->fetchColumn();
if ($hasOpCol) {
    $stOnline = $pdo->prepare("SELECT COUNT(*) FROM drivers WHERE status = 'online' AND is_active = 1 AND operator_id = ?");
    $stOnline->execute([$user['id']]);
    $online = (int)$stOnline->fetchColumn();
    $stBoard = $pdo->prepare("SELECT v.driver_name, v.availability, v.default_unit_plate, v.active_booking_code, v.next_route_code, v.next_route_start
                                FROM v_driver_board v
                                JOIN drivers d ON d.id = v.driver_id
                               WHERE d.operator_id = ?
                               ORDER BY v.driver_name");
    $stBoard->execute([$user['id']]);
    $board = $stBoard->fetchAll();
} else {
    $online = (int)$pdo->query("SELECT COUNT(*) FROM drivers WHERE status = 'online' AND is_active = 1")->fetchColumn();
    $board  = $pdo->query('SELECT driver_name, availability, default_unit_plate, active_booking_code, next_route_code, next_route_start FROM v_driver_board ORDER BY driver_name')->fetchAll();
}
$auto24h = (int)$pdo->query("SELECT COUNT(*) FROM engine_decisions WHERE decision = 'assigned' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();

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

// Terminal demand (mataong lugar) and driver shortage overview
$demandMap = AssignmentEngine::terminalDemand($pdo);
$assignedByTerm = [];
foreach ($pdo->query("SELECT r.origin_terminal_id, COUNT(*) AS c
                        FROM route_assignments ra
                        JOIN routes r ON r.id = ra.route_id
                       WHERE ra.assignment_date = CURDATE() AND ra.status IN ('scheduled','active')
                       GROUP BY r.origin_terminal_id") as $row) {
    $assignedByTerm[(int)$row['origin_terminal_id']] = (int)$row['c'];
}
$requiredByTerm = [];
$reqSt = $pdo->prepare("SELECT r.origin_terminal_id, COALESCE(SUM(rs.drivers_required), 0) AS c
                          FROM route_schedules rs
                          JOIN routes r ON r.id = rs.route_id
                         WHERE r.is_active = 1 AND rs.is_active = 1 AND rs.day_of_week = ?
                         GROUP BY r.origin_terminal_id");
$reqSt->execute([(int)date('N')]);
foreach ($reqSt->fetchAll() as $row) {
    $requiredByTerm[(int)$row['origin_terminal_id']] = (int)$row['c'];
}
$terminals = $pdo->query('SELECT id, name FROM terminals WHERE is_active = 1 ORDER BY name')->fetchAll();
$terminalRows = [];
foreach ($terminals as $t) {
    $tid      = (int)$t['id'];
    $d        = $demandMap[$tid] ?? ['waiting' => 0, 'recent' => 0, 'score' => 0];
    $assigned = $assignedByTerm[$tid] ?? 0;
    $required = $requiredByTerm[$tid] ?? 0;
    $shortage = max(0, $required - $assigned);
    $terminalRows[] = [
        'name'     => $t['name'],
        'waiting'  => (int)$d['waiting'],
        'recent'   => (int)$d['recent'],
        'assigned' => $assigned,
        'required' => $required,
        'shortage' => $shortage,
        'score'    => (int)$d['score'],
    ];
}
usort($terminalRows, static fn(array $a, array $b): int => ($b['shortage'] <=> $a['shortage']) ?: ($b['score'] <=> $a['score']));

$lastRun = $pdo->query('SELECT started_at, run_source FROM engine_runs ORDER BY id DESC LIMIT 1')->fetch();
$recentDecisions = $pdo->query("SELECT ed.decision, ed.reason, ed.slot_start, ed.created_at,
                                       r.code AS route_code, ot.name AS terminal_name, u.full_name AS driver_name
                                  FROM engine_decisions ed
                                  LEFT JOIN routes r ON r.id = ed.route_id
                                  LEFT JOIN terminals ot ON ot.id = r.origin_terminal_id
                                  LEFT JOIN drivers d ON d.id = ed.driver_id
                                  LEFT JOIN users u ON u.id = d.user_id
                                 WHERE ed.decision IN ('assigned','unfilled')
                                 ORDER BY ed.id DESC
                                 LIMIT 6")->fetchAll();

dashHeader('Operator Dashboard', 'operator_dashboard.php');
?>
        <div class="greet"><div><h2>Hello, <?= e($user['full_name']) ?></h2><p>Smart Routing &amp; Fleet Overview<?= $lastRun ? ' &middot; Auto-engine last ran ' . e(date('g:i A', strtotime((string)$lastRun['started_at']))) : '' ?>.</p></div></div>
        <div class="panel glass cta-panel">
            <div class="cta-lead">
                <span class="cta-ico"><?= icon('map') ?></span>
                <div><b><?= $pending ?> open booking(s) waiting for a driver</b><div class="hint" style="margin:0">Drivers are automatically prioritized by terminal demand and shortage. Follow live trips here.</div></div>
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
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('clock') ?></span>Auto-assigned (24h)</div><div class="stat-body"><b><?= $auto24h ?></b></div></div>
        </div>
        <div class="row two">
            <div class="panel glass">
                <div class="panel-head">
                    <h3>Terminal demand &amp; coverage</h3>
                    <a href="operator_assignments.php">Official routes</a>
                </div>
                <div class="list">
                    <?php foreach ($terminalRows as $tr): ?>
                        <div class="item">
                            <div class="head">
                                <b><?= e($tr['name']) ?></b>
                                <?php if ($tr['shortage'] > 0): ?>
                                    <span class="pill expired-badge">Shortage (-<?= $tr['shortage'] ?>)</span>
                                <?php elseif ($tr['waiting'] > 0): ?>
                                    <span class="pill en_route">High demand</span>
                                <?php else: ?>
                                    <span class="pill completed">Covered</span>
                                <?php endif; ?>
                            </div>
                            <div class="hint" style="margin:4px 0 0">
                                <?= $tr['waiting'] ?> waiting (<?= $tr['recent'] ?>/30m) &middot;
                                <span class="mono"><?= $tr['assigned'] ?> / <?= $tr['required'] ?></span> drivers
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$terminalRows): ?><div class="hint">No active terminals configured.</div><?php endif; ?>
                </div>
            </div>
            <div class="panel glass">
                <div class="panel-head">
                    <h3>Smart routing decisions</h3>
                    <a href="operator_assignments.php">Engine log</a>
                </div>
                <div class="list">
                    <?php foreach ($recentDecisions as $dec): ?>
                        <div class="item">
                            <div class="head">
                                <b><?= e($dec['terminal_name'] ?: ($dec['route_code'] ?: 'Route')) ?><?= $dec['route_code'] ? ' (' . e($dec['route_code']) . ')' : '' ?></b>
                                <span class="pill <?= $dec['decision'] === 'assigned' ? 'completed' : 'expired-badge' ?>">
                                    <?= $dec['decision'] === 'assigned' ? e($dec['driver_name'] ?: 'Assigned') : 'Unfilled' ?>
                                </span>
                            </div>
                            <div class="hint" style="margin:4px 0 0"><?= e($dec['reason']) ?></div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$recentDecisions): ?><div class="hint">No automatic routing decisions recorded yet.</div><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="panel glass">
            <h3>Driver availability board</h3>
            <div class="list board-cards">
                <?php foreach ($board as $d): ?>
                    <div class="item">
                        <div class="head">
                            <b><?= e($d['driver_name']) ?></b>
                            <span class="pill <?= $d['availability'] === 'offline' ? 'off' : 'operator' ?>"><?= e(str_replace('_', '-', $d['availability'])) ?></span>
                        </div>
                        <div class="hint" style="margin:4px 0 0">
                            Unit: <span class="mono"><?= e($d['default_unit_plate'] ?: 'None') ?></span>
                            <?php if (!empty($d['active_booking_code'])): ?>
                                &middot; Trip <span class="mono"><?= e($d['active_booking_code']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($d['next_route_code'])): ?>
                                &middot; Next: <?= e($d['next_route_code'] . ' at ' . $d['next_route_start']) ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php if (!$board): ?><div class="hint"><?= $hasOpCol ? 'No drivers assigned to your fleet yet.' : 'No drivers registered.' ?></div><?php endif; ?>
            </div>
            <div class="board-table">
                <table>
                    <thead><tr><th>Driver</th><th>Availability</th><th>Unit</th><th>Passenger trip</th><th>Next official route</th></tr></thead>
                    <tbody>
                    <?php foreach ($board as $d): ?>
                        <tr><td><?= e($d['driver_name']) ?></td><td><span class="pill <?= $d['availability'] === 'offline' ? 'off' : 'operator' ?>"><?= e(str_replace('_', '-', $d['availability'])) ?></span></td>
                            <td><?= e($d['default_unit_plate']) ?></td><td class="mono"><?= e($d['active_booking_code']) ?></td>
                            <td><?= e($d['next_route_code'] ? $d['next_route_code'] . ' at ' . $d['next_route_start'] : '') ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$board): ?><tr><td colspan="5" class="hint"><?= $hasOpCol ? 'No drivers assigned to your fleet yet.' : 'No drivers registered.' ?></td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
<?php dashFooter();
