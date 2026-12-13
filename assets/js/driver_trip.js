// Driver ride detail screen: status, passenger info, fare, and route map.
(function () {
    const TRD = window.TRD;
    const M = TRD.map;
    const $ = (id) => document.getElementById(id);
    const esc = TRD.esc;

    const map = M.create('map');
    const layers = { pickup: null, dest: null, route: null, fitted: false, geoKey: '' };
    let current = null;
    let poller = null;
    const STEP_INDEX = { available: 0, assigned: 1, en_route: 2, in_progress: 3, completed: 4 };
    const STEP_LABELS = ['Requested', 'Accepted', 'On the way', 'On trip', 'Completed'];

    function renderSteps(status) {
        const box = $('steps');
        if (!(status in STEP_INDEX)) { box.hidden = true; return; }
        box.hidden = false;
        const idx = STEP_INDEX[status];
        box.innerHTML = STEP_LABELS.map((label, i) =>
            '<li class="' + (status === 'completed' || i < idx ? 'done' : (i === idx ? 'now' : '')) + '">' + esc(label) + '</li>').join('');
    }

    function renderPassenger(b) {
        const box = $('passenger-card');
        const p = b.passenger;
        if (!p) { box.hidden = true; return; }
        box.hidden = false;
        box.querySelector('dl').innerHTML =
            '<dt>Name</dt><dd>' + esc(p.name) + '</dd>' +
            (p.phone ? '<dt>Call</dt><dd><a href="tel:' + esc(p.phone) + '">' + esc(p.phone) + '</a></dd>' : '') +
            '<dt>Riders</dt><dd>' + b.passengers + '</dd>';
    }

    function drawMap(b) {
        if (!layers.pickup) {
            layers.pickup = M.marker(map, 'pickup', 'A', b.pickup.lat, b.pickup.lng, { interactive: false });
            layers.dest = M.marker(map, 'dest', 'B', b.dest.lat, b.dest.lng, { interactive: false });
        }
        const key = b.geometry.length + ':' + (b.geometry[0] || []).join(',');
        if (layers.geoKey !== key) {
            if (layers.route) map.removeLayer(layers.route);
            layers.route = b.geometry.length > 1 ? M.line(map, b.geometry, '#1858bd') : null;
            layers.geoKey = key;
        }
        if (!layers.fitted) {
            M.fit(map, b.geometry.length > 1 ? b.geometry : [[b.pickup.lat, b.pickup.lng], [b.dest.lat, b.dest.lng]], 17);
            layers.fitted = true;
        }
    }

    function render(b) {
        current = b;
        $('status-pill').className = 'pill ' + b.status;
        $('status-pill').textContent = TRD.statusLabel(b.status);
        $('code').textContent = b.code;
        renderSteps(b.status);

        const headline = {
            assigned: 'You accepted this booking. Head to the pickup point.',
            en_route: 'You are on the way to the passenger.',
            in_progress: 'Trip in progress.',
            completed: 'Trip completed.',
            cancelled: 'This booking was cancelled.',
            rejected: 'This booking was rejected. ' + (b.cancel_reason || ''),
        }[b.status] || '';
        $('headline').textContent = headline;

        $('kv').innerHTML =
            '<dt>From</dt><dd>' + esc(b.pickup.label) + '</dd>' +
            '<dt>To</dt><dd>' + esc(b.dest.label) + '</dd>' +
            '<dt>Distance</dt><dd>' + TRD.km(b.distance_km) + (b.route_source === 'estimate' ? ' (estimate)' : '') + '</dd>' +
            '<dt>' + (b.final_fare !== null ? 'Final fare' : 'Estimated fare') + '</dt><dd><b>' + TRD.money(b.final_fare !== null ? b.final_fare : b.fare) + '</b></dd>' +
            (b.requested_at ? '<dt>Requested</dt><dd>' + esc(b.requested_at) + '</dd>' : '') +
            (b.completed_at ? '<dt>Completed</dt><dd>' + esc(b.completed_at) + '</dd>' : '') +
            (b.notes ? '<dt>Note</dt><dd>' + esc(b.notes) + '</dd>' : '');

        renderPassenger(b);
        drawMap(b);

        $('live-btn').hidden = !b.live;

        if (!b.live && poller) { poller.stop(); poller = null; }
    }

    async function load() {
        const id = TRD.boot.bookingId;
        const data = await TRD.api('booking_status.php?id=' + encodeURIComponent(id));
        if (!data.ok) { $('headline').textContent = data.error || 'Could not load this ride.'; return; }
        render(data.booking);
    }

    poller = TRD.poll(load);
})();
