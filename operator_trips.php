<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
$user = requireRole(['operator', 'officer']);

dashHeader('Passenger trips', 'operator_trips.php', ['maps' => true]);
?>
        <div class="greet"><h2>Passenger trips</h2><p>Live fleet map and booking monitor. Drivers accept bookings themselves, so this view is read-only.</p></div>

        <div class="row stats">
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('ticket') ?></span>Open bookings</div><div class="stat-body"><b id="n-open">0</b></div><span class="trend">Waiting for a driver</span></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('map') ?></span>On trips</div><div class="stat-body"><b id="n-live">0</b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('car') ?></span>Drivers online</div><div class="stat-body"><b id="n-online">0</b></div></div>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Live fleet &amp; trips map</h3>
                <div class="map-legend">
                    <span class="legend-chip"><i style="background:#b45309"></i>Waiting pickup</span>
                    <span class="legend-chip"><i style="background:#1858bd"></i>Ongoing trip</span>
                    <span class="legend-chip"><i style="background:#0b6b23"></i>Online driver</span>
                    <span class="legend-chip"><i style="background:#1d4ed8"></i>On-trip driver</span>
                </div>
            </div>
            <div id="trip-alerts" class="coverage-alerts" hidden></div>
            <div id="fleet-map" class="map"></div>
        </div>

        <div class="split">
            <div class="col-main" style="display:flex;flex-direction:column;gap:12px">
                <div class="panel glass"><h3>Waiting for a driver</h3><div class="list" id="open"></div><div class="empty" id="open-empty" hidden>No open bookings.</div></div>
                <div class="panel glass"><h3>Ongoing trips</h3><div class="list" id="live"></div><div class="empty" id="live-empty" hidden>No trips in progress.</div></div>
            </div>
            <div class="panel glass"><h3>Recent history</h3><div class="list" id="recent"></div><div class="empty" id="recent-empty" hidden>No finished trips yet.</div></div>
        </div>
<?php dashFooter(['operator_trips.js'], [], true);
