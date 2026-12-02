// Read-only monitoring of passenger trips + live fleet & coverage-gap map.
(function () {
    const TRD = window.TRD;
    const M = TRD.map;
    const $ = (id) => document.getElementById(id);
    const esc = TRD.esc;

    const mapEl = $('fleet-map');
    const fleetMap = mapEl && M ? M.create('fleet-map') : null;
    if (fleetMap) M.serviceArea(fleetMap);
    const layers = { items: [], tripBounds: new Map(), fitDone: false };

    function renderMap(d) {
        if (!fleetMap) return;
        layers.items.forEach((l) => fleetMap.removeLayer(l));
        layers.items = [];
        layers.tripBounds.clear();

        const alertBox = $('trip-alerts');
        if (alertBox) {
            const alerts = d.alerts || [];
            alertBox.hidden = alerts.length === 0;
            alertBox.innerHTML = alerts.map((a) =>
                '<div class="coverage-alert ' + (a.level === 'warn' ? 'warn' : 'info') + '">' + esc(a.message) + '</div>'
            ).join('');
        }

        const allPts = [];

        // Waiting (open) bookings
        (d.open || []).forEach((b) => {
            const pts = Array.isArray(b.geometry) && b.geometry.length >= 2
                ? b.geometry
                : [[b.pickup.lat, b.pickup.lng], [b.dest.lat, b.dest.lng]];
            const line = L.polyline(pts, { color: '#b45309', weight: 4, opacity: 0.75, dashArray: '6 8' }).addTo(fleetMap);
            const nearTxt = b.nearest_driver_km !== null && b.nearest_driver_km !== undefined
                ? ' · nearest driver ' + Number(b.nearest_driver_km).toFixed(1) + ' km'
                : ' · no nearby driver';
            const pin = M.marker(fleetMap, 'wait', 'W', b.pickup.lat, b.pickup.lng, { interactive: true })
                .bindTooltip(esc(b.code + ' · ' + b.passenger.name) + '<br>' + esc(b.pickup.label) + '<br>' + TRD.money(b.fare) + nearTxt);
            layers.items.push(line, pin);
            layers.tripBounds.set(Number(b.id), { pts, pin });
            pts.forEach((p) => allPts.push(p));
        });

        // Ongoing (live) trips
        (d.live || []).forEach((b) => {
            const pts = Array.isArray(b.geometry) && b.geometry.length >= 2
                ? b.geometry
                : [[b.pickup.lat, b.pickup.lng], [b.dest.lat, b.dest.lng]];
            const line = M.line(fleetMap, pts, '#1858bd');
            const pA = M.marker(fleetMap, 'pickup', 'A', b.pickup.lat, b.pickup.lng, { interactive: true })
                .bindTooltip('Pickup · ' + esc(b.code) + '<br>' + esc(b.pickup.label));
            const pB = M.marker(fleetMap, 'dest', 'B', b.dest.lat, b.dest.lng, { interactive: true })
                .bindTooltip('Drop-off · ' + esc(b.code) + '<br>' + esc(b.dest.label));
            layers.items.push(line, pA, pB);
            layers.tripBounds.set(Number(b.id), { pts, pin: pA });
            pts.forEach((p) => allPts.push(p));
        });

        // Online & on-trip drivers
        (d.drivers || []).forEach((drv) => {
            const kind = drv.status === 'online' ? 'pickup' : 'driver';
            const pin = M.marker(fleetMap, kind, 'D', drv.lat, drv.lng, { interactive: true })
                .bindTooltip(esc(drv.name) + (drv.plate ? ' (' + esc(drv.plate) + ')' : '') + ' · ' + esc(drv.status.replace('_', ' ')));
            layers.items.push(pin);
            allPts.push([drv.lat, drv.lng]);
        });

        if (!layers.fitDone && allPts.length) {
            layers.fitDone = true;
            M.fit(fleetMap, allPts, 15);
        }
    }

    function card(b, focusable) {
        const near = b.status === 'available' && b.nearest_driver_km !== null && b.nearest_driver_km !== undefined
            ? ' &middot; nearest driver ' + Number(b.nearest_driver_km).toFixed(1) + ' km'
            : (b.status === 'available' ? ' &middot; no nearby online driver' : '');
        return '<div class="item"><div class="head"><b>' + esc(b.passenger.name) + '</b><span class="pill ' + esc(b.status) + '">' + esc(TRD.statusLabel(b.status)) + '</span></div>'
            + '<div class="route">' + esc(b.pickup.label) + ' &rarr; ' + esc(b.dest.label) + '</div>'
            + '<div class="meta"><span class="mono">' + esc(b.code) + '</span> &middot; ' + TRD.km(b.distance_km) + ' &middot; ' + TRD.money(b.final_fare !== null ? b.final_fare : b.fare)
            + (b.driver ? ' &middot; ' + esc(b.driver.name) + (b.driver.plate ? ' (' + esc(b.driver.plate) + ')' : '') : near)
            + (b.cancel_reason && ['cancelled', 'rejected'].includes(b.status) ? '<br>' + esc(b.cancel_reason) : '') + '</div>'
            + (focusable ? '<div class="actions"><button type="button" class="small-btn ghost" data-trip-focus="' + b.id + '">Show on map</button></div>' : '')
            + '</div>';
    }

    function fill(id, list, focusable) {
        $(id).innerHTML = list.map((b) => card(b, focusable)).join('');
        $(id + '-empty').hidden = list.length > 0;
    }

    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-trip-focus]');
        if (!btn || !fleetMap) return;
        const entry = layers.tripBounds.get(Number(btn.dataset.tripFocus));
        if (entry) {
            M.fit(fleetMap, entry.pts, 16);
            entry.pin.openTooltip();
        }
        mapEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });

    async function load() {
        const d = await TRD.api('trips_overview.php');
        if (!d.ok) return;
        $('n-open').textContent = d.open.length;
        $('n-live').textContent = d.live.length;
        $('n-online').textContent = d.online_drivers;
        fill('open', d.open, true);
        fill('live', d.live, true);
        fill('recent', d.recent, false);
        renderMap(d);
    }
    TRD.poll(load, 6);
})();
