<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['driver']);

$pdo = db();
$st = $pdo->prepare('SELECT id FROM drivers WHERE user_id = ?');
$st->execute([$user['id']]);
$driverId = (int)$st->fetchColumn();

$rows = [];
if ($driverId > 0) {
    $st = $pdo->prepare('SELECT b.id, b.booking_code, b.pickup_label, b.dest_label, b.distance_km, b.estimated_fare, b.final_fare,
                                b.status, b.requested_at, b.completed_at, p.full_name AS passenger_name
                           FROM bookings b
                           JOIN users p ON p.id = b.passenger_id
                           WHERE b.driver_id = ?
                           ORDER BY COALESCE(b.completed_at, b.assigned_at, b.requested_at) DESC, b.id DESC
                           LIMIT 100');
    $st->execute([$driverId]);
    $rows = $st->fetchAll();
}

dashHeader('My rides', 'driver_history.php');
if ($driverId === 0): ?>
        <div class="greet"><h2>My rides</h2></div>
        <div class="panel glass"><p class="note">Your driver profile has not been set up yet. Ask the Association Officer.</p></div>
<?php dashFooter(); return; endif; ?>
        <div class="greet">
            <div><h2>My rides</h2><p>Your recent ride history.</p></div>
            <a class="small-btn" href="driver_dashboard.php">Back to dashboard</a>
        </div>
        <div class="panel glass">
            <div class="list">
                <?php foreach ($rows as $b): ?>
                    <a class="item" href="driver_trip.php?id=<?= (int)$b['id'] ?>">
                        <div class="head"><span class="mono"><?= e($b['booking_code']) ?></span><span class="pill <?= e($b['status']) ?>"><?= e(str_replace('_', ' ', $b['status'])) ?></span></div>
                        <div class="route"><?= routeStops((string)$b['pickup_label'], (string)$b['dest_label']) ?></div>
                        <div class="meta"><span><?= timeTag($b['completed_at'] ?? $b['requested_at']) ?> &middot; <?= e($b['distance_km']) ?> km &middot; <?= e($b['passenger_name']) ?></span><strong>&#8369;<?= e($b['final_fare'] ?? $b['estimated_fare']) ?></strong></div>
                    </a>
                <?php endforeach; ?>
                <?php if (!$rows): ?><div class="empty">No rides yet. <a href="driver_dashboard.php">Go to your dashboard</a> to accept bookings.</div><?php endif; ?>
            </div>
        </div>
<?php dashFooter();
