// Monitoring of automatic route assignments (Module B), live route network map, officer smart route builder & driver schedules.
(function () {
    const TRD = window.TRD;
    const M = TRD.map;
    const $ = (id) => document.getElementById(id);
    const esc = TRD.esc;

    const time = (s) => String(s || '').slice(11, 16);
    const day = (s) => String(s || '').slice(0, 10);

    // ---- Live Route Network Map (Officer & Operator) ----
    const netEl = $('network-map');
    const netMap = netEl && M ? M.create('network-map') : null;
    if (netMap) M.serviceArea(netMap);
    const netLayers = { routes: new Map(), terminals: [], drivers: [], fitDone: false, data: null };

    function renderNetwork(net) {
        if (!netMap || !net) return;
        netLayers.data = net;

        const alertBox = $('coverage-alerts');
        if (alertBox) {
            const alerts = net.alerts || [];
            alertBox.hidden = alerts.length === 0;
            alertBox.innerHTML = alerts.map((a) =>
                '<div class="coverage-alert ' + (a.level === 'warn' ? 'warn' : 'info') + '">' + esc(a.message) + '</div>'
            ).join('');
        }

        netLayers.routes.forEach((line) => netMap.removeLayer(line));
        netLayers.routes.clear();
        netLayers.terminals.forEach((m) => netMap.removeLayer(m));
        netLayers.terminals = [];
        netLayers.drivers.forEach((m) => netMap.removeLayer(m));
        netLayers.drivers = [];

        const boundsPts = [];

        (net.routes || []).forEach((r) => {
            const pts = Array.isArray(r.geometry) && r.geometry.length >= 2
                ? r.geometry
                : [[r.origin.lat, r.origin.lng], [r.dest.lat, r.dest.lng]];
            const color = !r.is_active ? '#9aa6b2' : (r.active_count > 0 ? '#d97706' : '#0b6b23');
            const line = L.polyline(pts, {
                color,
                weight: !r.is_active ? 3 : 5,
                opacity: !r.is_active ? 0.55 : 0.85,
                dashArray: !r.is_active ? '6 8' : null,
                lineJoin: 'round',
            }).addTo(netMap);
            line.bindTooltip(
                esc(r.code + ' · ' + r.name) + '<br>'
                + r.distance_km.toFixed(1) + ' km · ~' + r.duration_min + ' min'
                + (r.dispatch_mode === 'smart_proximity' ? ' · Smart' : ' · Fair rotation')
            );
            netLayers.routes.set(Number(r.id), line);
            pts.forEach((p) => boundsPts.push(p));
        });

        (net.terminals || []).forEach((t) => {
            const m = M.marker(netMap, 'pickup', 'T', t.lat, t.lng, { interactive: true })
                .bindTooltip(esc(t.name) + (t.address ? '<br>' + esc(t.address) : ''));
            netLayers.terminals.push(m);
            boundsPts.push([t.lat, t.lng]);
        });

        (net.drivers || []).forEach((d) => {
            const m = M.marker(netMap, 'driver', 'D', d.lat, d.lng, { interactive: true })
                .bindTooltip(esc(d.name) + (d.plate ? ' (' + esc(d.plate) + ')' : '') + ' · ' + esc(d.status.replace('_', ' ')));
            netLayers.drivers.push(m);
            boundsPts.push([d.lat, d.lng]);
        });

        if (!netLayers.fitDone && boundsPts.length) {
            netLayers.fitDone = true;
            M.fit(netMap, boundsPts, 15);
        }
    }

    function render(data) {
        $('s-active').textContent = data.stats.active_now || 0;
        $('s-upcoming').textContent = data.stats.upcoming || 0;
        $('s-done').textContent = data.stats.completed_today || 0;
        $('s-missed').textContent = data.stats.missed_today || 0;

        $('assignments').innerHTML = data.assignments.map((a) =>
            '<div class="item"><div class="head"><b>' + esc(a.code) + ' &middot; ' + esc(a.driver_name) + '</b>'
            + '<span class="pill ' + (a.status === 'active' ? 'in_progress' : (a.status === 'scheduled' ? 'assigned' : (a.status === 'completed' ? 'completed' : 'cancelled'))) + '">' + esc(a.status) + '</span></div>'
            + '<div class="route">' + esc(a.origin) + ' &rarr; ' + esc(a.destination) + '</div>'
            + '<div class="meta">' + esc(day(a.start_datetime)) + ' ' + esc(time(a.start_datetime)) + '-' + esc(time(a.end_datetime))
            + (a.plate_number ? ' &middot; ' + esc(a.plate_number) : '') + ' &middot; cycle ' + esc(a.rotation_cycle) + ', position ' + esc(a.queue_position)
            + (a.notes && a.status === 'missed' ? '<br>' + esc(a.notes) : '') + '</div></div>').join('');
        $('assignments-empty').hidden = data.assignments.length > 0;

        const run = data.runs[0];
        $('last-run').textContent = run
            ? 'Last run ' + run.started_at + ' (' + run.run_source + '): ' + run.assigned_count + ' assigned, ' + run.skipped_count + ' skipped, '
              + run.unfilled_count + ' unfilled, ' + run.missed_count + ' missed.' + (run.error_message ? ' Error: ' + run.error_message : '')
            : 'The engine has not run yet.';

        $('decisions').innerHTML = data.decisions.map((d) =>
            '<div class="item"><div class="head"><b>' + esc(d.code || '') + (d.driver_name ? ' &middot; ' + esc(d.driver_name) : '') + '</b>'
            + '<span class="pill ' + (d.decision === 'assigned' ? 'completed' : (d.decision === 'skipped' ? 'pending' : 'cancelled')) + '">' + esc(d.decision) + '</span></div>'
            + '<div class="meta">' + esc(d.slot_start ? d.slot_start.slice(0, 16) : '') + ' &middot; ' + esc(d.reason || '') + '</div></div>').join('');
        $('decisions-empty').hidden = data.decisions.length > 0;

        if (data.network) renderNetwork(data.network);
    }

    async function load() {
        const data = await TRD.api('assignments_overview.php');
        if (data.ok) render(data);
    }

    document.addEventListener('submit', (e) => {
        const form = e.target.closest('form[data-confirm-delete]');
        if (form && !window.confirm(form.dataset.confirmDelete)) {
            e.preventDefault();
        }
    });

    document.addEventListener('click', (e) => {
        const focusBtn = e.target.closest('[data-route-focus]');
        if (!focusBtn || !netMap) return;
        const rid = Number(focusBtn.dataset.routeFocus);
        const line = netLayers.routes.get(rid);
        if (line) {
            netMap.fitBounds(line.getBounds(), { padding: [40, 40], maxZoom: 16 });
            line.openTooltip();
        }
        netEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });

    const run = $('run-now');
    if (run) {
        run.addEventListener('click', async () => {
            run.disabled = true;
            const res = await TRD.api('assignment_tick.php', { method: 'POST', body: {} });
            run.disabled = false;
            TRD.toast(res.ok ? (res.assigned + ' assigned, ' + res.skipped + ' skipped, ' + res.unfilled + ' unfilled.') : (res.error || 'Could not run.'), res.ok ? 'success' : 'error');
            load();
        });
    }

    // ---- Officer route modal (Click-on-Map Start A & Destination B + Waypoints + Rotation Rules + Queue Order) ----
    const modal = $('m-route');
    if (modal && TRD.modal) {
        const titleEl  = $('m-route-title');
        const submitEl = $('r-submit');
        const idEl     = $('r-id');
        const codeEl   = $('r-code');
        const nameEl   = $('r-name');
        const origEl   = $('r-origin');
        const destEl   = $('r-dest');
        const oLatEl   = $('r-olat');
        const oLngEl   = $('r-olng');
        const oLblEl   = $('r-olbl');
        const dLatEl   = $('r-dlat');
        const dLngEl   = $('r-dlng');
        const dLblEl   = $('r-dlbl');
        const oDispEl  = $('r-origin-disp');
        const dDispEl  = $('r-dest-disp');
        const kmEl     = $('r-km');
        const durEl    = $('r-dur');
        const reqEl    = $('r-req');
        const modeEl   = $('r-mode');
        const autoEl   = $('r-auto');
        const maxDayEl = $('r-maxday');
        const restEl   = $('r-rest');
        const leadEl   = $('r-lead');
        const wpEl     = $('r-waypoints');
        const statusEl = $('r-route-status');
        const mapTipEl = $('r-map-tip');
        const s1El     = $('r-s1');
        const e1El     = $('r-e1');
        const s2El     = $('r-s2');
        const e2El     = $('r-e2');
        const drvList  = $('r-drivers');
        const toggleDrvBtn = $('r-toggle-drivers');
        const modeStartBtn = $('r-pick-start');
        const modeDestBtn  = $('r-pick-dest');
        const modeWpBtn    = $('r-pick-wp');

        const termsById = new Map((TRD.boot.terminals || []).map((t) => [Number(t.id), t]));
        const area = TRD.boot.map;
        let lastAutoName = '';
        let pickMode = 'start'; // 'start' | 'dest' | 'wp'
        let startPt = null;     // { lat, lng, label }
        let destPt = null;      // { lat, lng, label }
        let waypoints = [];
        let previewToken = 0;

        let rMap = null;
        let rOriginPin = null;
        let rDestPin = null;
        let rLine = null;
        let rWpPins = [];

        function inArea(lat, lng) {
            return M.inArea ? M.inArea(lat, lng) : TRD.haversineKm(area.center[0], area.center[1], lat, lng) <= area.radiusKm;
        }

        function setPickMode(mode) {
            pickMode = mode;
            modeStartBtn?.classList.toggle('ghost', mode !== 'start');
            modeDestBtn?.classList.toggle('ghost', mode !== 'dest');
            modeWpBtn?.classList.toggle('ghost', mode !== 'wp');
            if (mapTipEl) {
                mapTipEl.textContent = mode === 'start'
                    ? 'Tap the map to set the starting location (A)'
                    : (mode === 'dest' ? 'Tap the map to set the destination (B)' : 'Tap the map to add a via-waypoint along barangay roads');
            }
        }

        function syncPointInputs() {
            oLatEl.value = startPt ? startPt.lat.toFixed(6) : '';
            oLngEl.value = startPt ? startPt.lng.toFixed(6) : '';
            oLblEl.value = startPt ? (startPt.label || '') : '';
            dLatEl.value = destPt ? destPt.lat.toFixed(6) : '';
            dLngEl.value = destPt ? destPt.lng.toFixed(6) : '';
            dLblEl.value = destPt ? (destPt.label || '') : '';
            wpEl.value   = JSON.stringify(waypoints);
            if (oDispEl) oDispEl.textContent = startPt ? (startPt.label || (startPt.lat.toFixed(5) + ', ' + startPt.lng.toFixed(5))) : 'Tap map or choose a terminal';
            if (dDispEl) dDispEl.textContent = destPt ? (destPt.label || (destPt.lat.toFixed(5) + ', ' + destPt.lng.toFixed(5))) : 'Tap map or choose a terminal';
        }

        async function reverseGeocode(kind, pt) {
            try {
                const res = await fetch('https://nominatim.openstreetmap.org/reverse?format=jsonv2&zoom=17&lat=' + pt.lat + '&lon=' + pt.lng, {
                    headers: { Accept: 'application/json' },
                });
                const data = await res.json();
                const name = data.name || String(data.display_name || '').split(',').slice(0, 2).join(', ').trim();
                if (!name) return;
                if (kind === 'start' && startPt === pt) {
                    pt.label = name.slice(0, 80);
                    syncPointInputs();
                    maybeSuggestName();
                } else if (kind === 'dest' && destPt === pt) {
                    pt.label = name.slice(0, 80);
                    syncPointInputs();
                    maybeSuggestName();
                }
            } catch (err) { /* coordinates remain as fallback label */ }
        }

        function setEndpointFromMap(kind, lat, lng) {
            if (!inArea(lat, lng)) {
                statusEl.textContent = 'That point is outside the TRODDAC service area. Pick a spot closer to Dasmariñas.';
                return;
            }
            const pt = { lat: Number(lat.toFixed(6)), lng: Number(lng.toFixed(6)), label: '' };
            if (kind === 'start') {
                startPt = pt;
                origEl.value = ''; // custom map point overrides terminal dropdown
                if (!destPt) setPickMode('dest');
            } else {
                destPt = pt;
                destEl.value = '';
            }
            syncPointInputs();
            reverseGeocode(kind, pt);
            previewRoute(true);
        }

        function refreshQueueBadges() {
            if (!drvList) return;
            const rows = [...drvList.querySelectorAll('.driver-q-row')];
            let pos = 1;
            rows.forEach((row, idx) => {
                const cb = row.querySelector('input[type="checkbox"]');
                const badge = row.querySelector('.q-pos');
                if (badge) badge.textContent = cb && cb.checked ? '#' + (pos++) : '—';
                const up = row.querySelector('[data-q-move="up"]');
                const dn = row.querySelector('[data-q-move="down"]');
                if (up) up.disabled = idx === 0;
                if (dn) dn.disabled = idx === rows.length - 1;
            });
        }

        function sortDriverRowsByOrder(orderedIds) {
            if (!drvList) return;
            const rank = new Map(orderedIds.map((id, idx) => [Number(id), idx]));
            const rows = [...drvList.querySelectorAll('.driver-q-row')];
            rows.sort((a, b) => {
                const ida = Number(a.dataset.driverId);
                const idb = Number(b.dataset.driverId);
                const ra = rank.has(ida) ? rank.get(ida) : 10000 + ida;
                const rb = rank.has(idb) ? rank.get(idb) : 10000 + idb;
                return ra - rb;
            });
            rows.forEach((r) => drvList.appendChild(r));
            refreshQueueBadges();
        }

        function ensureRouteMap() {
            if (!rMap && $('r-map') && M) {
                rMap = M.create('r-map');
                M.serviceArea(rMap);
                rMap.on('click', (ev) => {
                    const { lat, lng } = ev.latlng;
                    if (pickMode === 'start') {
                        setEndpointFromMap('start', lat, lng);
                    } else if (pickMode === 'dest') {
                        setEndpointFromMap('dest', lat, lng);
                    } else {
                        if (!startPt || !destPt) {
                            statusEl.textContent = 'Set starting location (A) and destination (B) first, then add via-waypoints.';
                            return;
                        }
                        if (!inArea(lat, lng)) {
                            statusEl.textContent = 'Waypoints must be inside the TRODDAC service area.';
                            return;
                        }
                        if (waypoints.length >= 8) {
                            statusEl.textContent = 'Maximum of 8 waypoints reached.';
                            return;
                        }
                        waypoints.push([Number(lat.toFixed(6)), Number(lng.toFixed(6))]);
                        syncPointInputs();
                        previewRoute(true);
                    }
                });
            }
            if (rMap) {
                setTimeout(() => { rMap.invalidateSize(); renderPreviewPins(); }, 200);
            }
        }

        function renderPreviewPins() {
            if (!rMap) return;
            if (rOriginPin) { rMap.removeLayer(rOriginPin); rOriginPin = null; }
            if (rDestPin) { rMap.removeLayer(rDestPin); rDestPin = null; }
            rWpPins.forEach((m) => rMap.removeLayer(m));
            rWpPins = [];

            const pts = [];
            if (startPt) {
                rOriginPin = M.marker(rMap, 'pickup', 'A', startPt.lat, startPt.lng, { draggable: true })
                    .bindTooltip('Start: ' + esc(startPt.label || 'Pinned start'));
                rOriginPin.on('dragend', (e) => {
                    const ll = e.target.getLatLng();
                    setEndpointFromMap('start', ll.lat, ll.lng);
                });
                pts.push([startPt.lat, startPt.lng]);
            }
            if (destPt) {
                rDestPin = M.marker(rMap, 'dest', 'B', destPt.lat, destPt.lng, { draggable: true })
                    .bindTooltip('Destination: ' + esc(destPt.label || 'Pinned destination'));
                rDestPin.on('dragend', (e) => {
                    const ll = e.target.getLatLng();
                    setEndpointFromMap('dest', ll.lat, ll.lng);
                });
                pts.push([destPt.lat, destPt.lng]);
            }
            waypoints.forEach((wp, idx) => {
                const icon = L.divIcon({
                    className: '',
                    html: '<div class="dot dot-wp">' + (idx + 1) + '</div>',
                    iconSize: [22, 22],
                    iconAnchor: [11, 11],
                });
                const m = L.marker(wp, { icon, draggable: true }).addTo(rMap);
                m.on('dragend', (e) => {
                    const ll = e.target.getLatLng();
                    waypoints[idx] = [Number(ll.lat.toFixed(6)), Number(ll.lng.toFixed(6))];
                    syncPointInputs();
                    previewRoute(true);
                });
                rWpPins.push(m);
                pts.push(wp);
            });
            if (!rLine && pts.length) M.fit(rMap, pts, 15);
        }

        async function previewRoute(updateFields) {
            ensureRouteMap();
            if (rLine && rMap) { rMap.removeLayer(rLine); rLine = null; }
            renderPreviewPins();

            if (!startPt || !destPt) {
                statusEl.textContent = !startPt
                    ? 'Tap the map (or select a terminal) to set the starting location (A).'
                    : 'Now tap the map (or select a terminal) to set the destination (B).';
                return;
            }

            const token = ++previewToken;
            statusEl.textContent = 'Calculating road route...';
            const res = await TRD.api('route_preview.php', {
                method: 'POST',
                body: {
                    origin: { lat: startPt.lat, lng: startPt.lng },
                    dest: { lat: destPt.lat, lng: destPt.lng },
                    waypoints,
                },
            });
            if (token !== previewToken) return;
            if (!res.ok) {
                statusEl.textContent = res.error || 'Could not calculate route.';
                return;
            }
            if (rMap && Array.isArray(res.geometry) && res.geometry.length >= 2) {
                rLine = M.line(rMap, res.geometry, '#0b6b23');
                M.fit(rMap, res.geometry, 15);
            }
            if (updateFields) {
                kmEl.value = Number(res.distance_km).toFixed(2);
                durEl.value = String(res.duration_min);
            }
            statusEl.textContent = (res.source === 'road' ? 'Road route: ' : 'Estimated route (OSRM offline): ')
                + Number(res.distance_km).toFixed(2) + ' km · ~' + res.duration_min + ' min'
                + (waypoints.length ? ' · ' + waypoints.length + ' via point(s)' : ' · Drag A/B pins or add via-points');
        }

        function maybeSuggestName() {
            if (idEl.value !== '0') return;
            const oTxt = startPt?.label || '';
            const dTxt = destPt?.label || '';
            if (!oTxt || !dTxt) return;
            const clean = (s) => s.replace(/\s+Terminal$/i, '').trim();
            const suggested = (clean(oTxt) + ' - ' + clean(dTxt)).slice(0, 120);
            if (nameEl.value.trim() === '' || nameEl.value === lastAutoName) {
                nameEl.value = suggested;
                lastAutoName = suggested;
            }
        }

        function clearErrors() {
            modal.querySelectorAll('.field-error, .alert').forEach((el) => el.remove());
        }

        function updateToggleLabel() {
            if (!toggleDrvBtn) return;
            const boxes = [...modal.querySelectorAll('#r-drivers input[type="checkbox"]')];
            const allChecked = boxes.length > 0 && boxes.every((b) => b.checked);
            toggleDrvBtn.textContent = allChecked ? 'Clear all' : 'Select all';
            refreshQueueBadges();
        }

        function openCreate() {
            clearErrors();
            titleEl.textContent  = 'Add official route';
            submitEl.textContent = 'Create route';
            idEl.value   = '0';
            codeEl.value = '';
            nameEl.value = '';
            origEl.value = '';
            destEl.value = '';
            startPt      = null;
            destPt       = null;
            waypoints    = [];
            kmEl.value   = '4.50';
            durEl.value  = '15';
            reqEl.value  = '1';
            if (modeEl) modeEl.value = 'smart_proximity';
            if (autoEl) autoEl.checked = true;
            if (maxDayEl) maxDayEl.value = '2';
            if (restEl) restEl.value = '30';
            if (leadEl) leadEl.value = '60';
            s1El.value   = '06:00';
            e1El.value   = '10:00';
            s2El.value   = '';
            e2El.value   = '';
            lastAutoName = '';
            syncPointInputs();
            setPickMode('start');
            modal.querySelectorAll('#r-days input[type="checkbox"]').forEach((cb) => {
                cb.checked = Number(cb.value) <= 6;
            });
            sortDriverRowsByOrder([]);
            modal.querySelectorAll('#r-drivers input[type="checkbox"]').forEach((cb) => {
                cb.checked = true;
            });
            updateToggleLabel();
            TRD.modal.open(modal);
            if (rLine && rMap) { rMap.removeLayer(rLine); rLine = null; }
            ensureRouteMap();
            statusEl.textContent = 'Tap the map to drop Starting Location (A), then Destination (B) — or choose existing terminals below.';
        }

        function openEdit(r) {
            clearErrors();
            titleEl.textContent  = 'Edit official route';
            submitEl.textContent = 'Save changes';
            idEl.value   = String(r.id || 0);
            codeEl.value = r.code || '';
            nameEl.value = r.name || '';
            origEl.value = String(r.origin_terminal_id || '');
            destEl.value = String(r.destination_terminal_id || '');
            const oTerm  = termsById.get(Number(r.origin_terminal_id));
            const dTerm  = termsById.get(Number(r.destination_terminal_id));
            startPt      = oTerm ? { lat: oTerm.lat, lng: oTerm.lng, label: oTerm.name } : null;
            destPt       = dTerm ? { lat: dTerm.lat, lng: dTerm.lng, label: dTerm.name } : null;
            kmEl.value   = r.distance_km || '4.50';
            durEl.value  = String(r.est_duration_min || 15);
            reqEl.value  = String(r.drivers_required || 1);
            if (modeEl) modeEl.value = r.dispatch_mode || 'fair_rotation';
            if (autoEl) autoEl.checked = r.auto_assign_enabled !== 0 && r.auto_assign_enabled !== false;
            if (maxDayEl) maxDayEl.value = String(r.max_assignments_per_driver_day ?? 2);
            if (restEl) restEl.value = String(r.min_rest_minutes ?? 30);
            if (leadEl) leadEl.value = String(r.assignment_lead_minutes ?? 60);
            waypoints = Array.isArray(r.waypoints) ? r.waypoints.map((p) => [Number(p[0]), Number(p[1])]) : [];
            syncPointInputs();
            setPickMode('wp');
            s1El.value   = r.start_time || '06:00';
            e1El.value   = r.end_time || '10:00';
            s2El.value   = r.start_time_2 || '';
            e2El.value   = r.end_time_2 || '';
            lastAutoName = '';
            const daySet = new Set((r.days || []).map(Number));
            modal.querySelectorAll('#r-days input[type="checkbox"]').forEach((cb) => {
                cb.checked = daySet.has(Number(cb.value));
            });
            const orderedIds = (r.driver_ids || []).map(Number);
            const drvSet = new Set(orderedIds);
            sortDriverRowsByOrder(orderedIds);
            modal.querySelectorAll('#r-drivers input[type="checkbox"]').forEach((cb) => {
                cb.checked = drvSet.has(Number(cb.value));
            });
            updateToggleLabel();
            TRD.modal.open(modal);
            previewRoute(false);
        }

        $('new-route')?.addEventListener('click', openCreate);
        $('new-route-inline')?.addEventListener('click', openCreate);
        modeStartBtn?.addEventListener('click', () => setPickMode('start'));
        modeDestBtn?.addEventListener('click', () => setPickMode('dest'));
        modeWpBtn?.addEventListener('click', () => setPickMode('wp'));

        origEl?.addEventListener('change', () => {
            const t = termsById.get(Number(origEl.value));
            startPt = t ? { lat: t.lat, lng: t.lng, label: t.name } : null;
            if (startPt && !destPt) setPickMode('dest');
            syncPointInputs();
            maybeSuggestName();
            previewRoute(true);
        });
        destEl?.addEventListener('change', () => {
            const t = termsById.get(Number(destEl.value));
            destPt = t ? { lat: t.lat, lng: t.lng, label: t.name } : null;
            syncPointInputs();
            maybeSuggestName();
            previewRoute(true);
        });

        $('r-clear-wp')?.addEventListener('click', () => {
            if (waypoints.length) {
                waypoints = [];
            } else {
                startPt = null; destPt = null; origEl.value = ''; destEl.value = '';
                setPickMode('start');
            }
            syncPointInputs();
            previewRoute(true);
        });

        drvList?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-q-move]');
            if (!btn) return;
            e.preventDefault();
            const row = btn.closest('.driver-q-row');
            if (!row) return;
            if (btn.dataset.qMove === 'up' && row.previousElementSibling) {
                drvList.insertBefore(row, row.previousElementSibling);
            } else if (btn.dataset.qMove === 'down' && row.nextElementSibling) {
                drvList.insertBefore(row.nextElementSibling, row);
            }
            refreshQueueBadges();
        });

        document.addEventListener('click', (e) => {
            const editBtn = e.target.closest('[data-route-edit]');
            if (!editBtn) return;
            try { openEdit(JSON.parse(editBtn.dataset.routeEdit)); } catch (err) { console.error(err); }
        });

        toggleDrvBtn?.addEventListener('click', () => {
            const boxes = [...modal.querySelectorAll('#r-drivers input[type="checkbox"]')];
            const turnOn = !boxes.every((b) => b.checked);
            boxes.forEach((b) => { b.checked = turnOn; });
            updateToggleLabel();
        });

        modal.addEventListener('change', (e) => {
            if (e.target.closest('#r-drivers')) updateToggleLabel();
        });
        updateToggleLabel();

        if (modal.hasAttribute('open')) {
            if (oLatEl.value && oLngEl.value) startPt = { lat: parseFloat(oLatEl.value), lng: parseFloat(oLngEl.value), label: oLblEl.value };
            if (dLatEl.value && dLngEl.value) destPt  = { lat: parseFloat(dLatEl.value), lng: parseFloat(dLngEl.value), label: dLblEl.value };
            try { waypoints = JSON.parse(wpEl.value || '[]'); } catch (e) { waypoints = []; }
            syncPointInputs();
            previewRoute(false);
        }
    }

    // ---- Officer driver schedule modal ----
    const sModal = $('m-driver-sched');
    if (sModal && TRD.modal) {
        const sTitle  = $('m-dsched-title');
        const sDrvId  = $('ds-driver-id');
        const sRestr  = $('ds-restrict');
        const sFields = $('ds-fields');
        const sStart  = $('ds-start');
        const sEnd    = $('ds-end');

        function syncSchedFields() {
            if (sFields && sRestr) sFields.hidden = !sRestr.checked;
        }
        sRestr?.addEventListener('change', syncSchedFields);
        syncSchedFields();

        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-driver-sched]');
            if (!btn) return;
            try {
                const d = JSON.parse(btn.dataset.driverSched);
                sModal.querySelectorAll('.field-error, .alert').forEach((el) => el.remove());
                sTitle.textContent = 'Schedule: ' + (d.name || 'Driver');
                sDrvId.value       = String(d.id || 0);
                sRestr.checked     = Boolean(d.restricted);
                sStart.value       = d.start || '05:00';
                sEnd.value         = d.end || '21:00';
                const daySet       = new Set((d.days || [1, 2, 3, 4, 5, 6]).map(Number));
                sModal.querySelectorAll('#ds-days input[type="checkbox"]').forEach((cb) => {
                    cb.checked = daySet.has(Number(cb.value));
                });
                syncSchedFields();
                TRD.modal.open(sModal);
            } catch (err) {
                console.error(err);
            }
        });
    }

    // ---- Terminal modal map pin picker ----
    const tModal = $('m-terminal');
    if (tModal && M) {
        let tMap = null;
        let tPin = null;
        const tLat = $('t-lat');
        const tLng = $('t-lng');

        function ensureTerminalMap() {
            const lat = parseFloat(tLat?.value) || TRD.boot.map.center[0];
            const lng = parseFloat(tLng?.value) || TRD.boot.map.center[1];
            if (!tMap && $('t-map')) {
                tMap = M.create('t-map', { center: [lat, lng], zoom: 14 });
                M.serviceArea(tMap);
                tPin = M.marker(tMap, 'pickup', 'T', lat, lng, { draggable: true });
                tPin.on('dragend', (ev) => {
                    const ll = ev.target.getLatLng();
                    if (M.inArea && !M.inArea(ll.lat, ll.lng)) {
                        tPin.setLatLng([parseFloat(tLat.value) || lat, parseFloat(tLng.value) || lng]);
                        return;
                    }
                    tLat.value = ll.lat.toFixed(7);
                    tLng.value = ll.lng.toFixed(7);
                });
                tMap.on('click', (ev) => {
                    if (M.inArea && !M.inArea(ev.latlng.lat, ev.latlng.lng)) return;
                    tPin.setLatLng(ev.latlng);
                    tLat.value = ev.latlng.lat.toFixed(7);
                    tLng.value = ev.latlng.lng.toFixed(7);
                });
            }
            if (tMap) {
                setTimeout(() => {
                    tMap.invalidateSize();
                    if (tPin) tPin.setLatLng([lat, lng]);
                    tMap.setView([lat, lng], 14);
                }, 180);
            }
        }

        document.addEventListener('click', (e) => {
            if (e.target.closest('[data-open="m-terminal"]')) ensureTerminalMap();
        });
        if (tModal.hasAttribute('open')) ensureTerminalMap();
    }

    TRD.poll(load, 10);
})();
