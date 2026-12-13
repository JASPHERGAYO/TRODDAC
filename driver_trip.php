<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['driver']);
$pdo  = db();

$st = $pdo->prepare('SELECT id FROM drivers WHERE user_id = ?');
$st->execute([$user['id']]);
$driverId = (int)$st->fetchColumn();
if ($driverId === 0) {
    redirect('driver_dashboard.php');
}

$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT id FROM bookings WHERE id = ? AND driver_id = ?');
$st->execute([$id, $driverId]);
if (!$st->fetchColumn()) {
    flash('error', 'Ride not found.');
    redirect('driver_history.php');
}

dashHeader('Ride details', 'driver_history.php', ['maps' => true]);
?>
        <div class="panel glass">
            <div class="head" style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
                <h3 style="margin:0">Ride <span id="code" class="mono"></span></h3>
                <span id="status-pill" class="pill">Loading</span>
            </div>
            <p id="headline" class="note" style="margin-top:.6rem">Loading ride details...</p>
            <ol class="steps" id="steps" hidden></ol>
        </div>

        <div class="split">
            <div class="col-main" style="display:flex;flex-direction:column;gap:12px">
                <div class="panel glass" id="passenger-card" hidden>
                    <h3>Passenger</h3>
                    <dl class="kv"></dl>
                </div>
                <div class="panel glass">
                    <h3>Ride details</h3>
                    <dl class="kv" id="kv"></dl>
                    <div class="actions">
                        <a class="btn ghost" href="driver_history.php">Back to my rides</a>
                        <a class="btn" id="live-btn" href="driver_dashboard.php" hidden>Open live controls</a>
                    </div>
                </div>
            </div>
            <div id="map" class="map"></div>
        </div>
<?php dashFooter(['driver_trip.js'], ['bookingId' => $id], true);
