// Officer Fleet & Terminals Manager: unit modal, terminal map picker, delete confirmations.
(function () {
    const TRD = window.TRD;
    const M = TRD.map;
    const $ = (id) => document.getElementById(id);

    // ---- Tricycle Unit Modal ----
    const uModal = $('m-unit');
    if (uModal && TRD.modal) {
        const uTitle = $('m-unit-title');
        const uId    = $('u-id');
        const uBody  = $('u-body');
        const uPlate = $('u-plate');
        const uModel = $('u-model');
        const uColor = $('u-color');
        const uCap   = $('u-cap');
        const uStat  = $('u-status');
        const uDrv   = $('u-driver');

        function clearErr(dlg) {
            dlg.querySelectorAll('.field-error, .alert').forEach((el) => el.remove());
        }

        $('new-unit')?.addEventListener('click', () => {
            clearErr(uModal);
            uTitle.textContent = 'Add tricycle unit';
            uId.value    = '0';
            uBody.value  = '';
            uPlate.value = '';
            uModel.value = '';
            uColor.value = '';
            uCap.value   = '3';
            uStat.value  = 'active';
            uDrv.value   = '0';
            TRD.modal.open(uModal);
        });

        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-unit-edit]');
            if (!btn) return;
            try {
                const u = JSON.parse(btn.dataset.unitEdit);
                clearErr(uModal);
                uTitle.textContent = 'Edit unit ' + (u.body_number || '');
                uId.value    = String(u.id || 0);
                uBody.value  = u.body_number || '';
                uPlate.value = u.plate_number || '';
                uModel.value = u.make_model || '';
                uColor.value = u.color || '';
                uCap.value   = String(u.capacity || 3);
                uStat.value  = u.status || 'active';
                uDrv.value   = String(u.driver_id || 0);
                TRD.modal.open(uModal);
            } catch (err) { console.error(err); }
        });
    }

    // ---- Terminal Modal + Leaflet Pin Picker ----
    const tModal = $('m-fleet-term');
    if (tModal && TRD.modal) {
        const tTitle  = $('m-ft-title');
        const tId     = $('ft-id');
        const tName   = $('ft-name');
        const tAddr   = $('ft-addr');
        const tLat    = $('ft-lat');
        const tLng    = $('ft-lng');
        const tActive = $('ft-active');
        let ftMap = null;
        let ftPin = null;

        function ensureTerminalMap() {
            const lat = parseFloat(tLat?.value) || TRD.boot.map.center[0];
            const lng = parseFloat(tLng?.value) || TRD.boot.map.center[1];
            if (!ftMap && $('ft-map') && M) {
                ftMap = M.create('ft-map', { center: [lat, lng], zoom: 14 });
                M.serviceArea(ftMap);
                ftPin = M.marker(ftMap, 'pickup', 'T', lat, lng, { draggable: true });
                ftPin.on('dragend', (ev) => {
                    const ll = ev.target.getLatLng();
                    if (M.inArea && !M.inArea(ll.lat, ll.lng)) {
                        ftPin.setLatLng([parseFloat(tLat.value) || lat, parseFloat(tLng.value) || lng]);
                        return;
                    }
                    tLat.value = ll.lat.toFixed(7);
                    tLng.value = ll.lng.toFixed(7);
                });
                ftMap.on('click', (ev) => {
                    if (M.inArea && !M.inArea(ev.latlng.lat, ev.latlng.lng)) return;
                    ftPin.setLatLng(ev.latlng);
                    tLat.value = ev.latlng.lat.toFixed(7);
                    tLng.value = ev.latlng.lng.toFixed(7);
                });
            }
            if (ftMap) {
                setTimeout(() => {
                    ftMap.invalidateSize();
                    if (ftPin) ftPin.setLatLng([lat, lng]);
                    ftMap.setView([lat, lng], 14);
                }, 180);
            }
        }

        $('new-terminal')?.addEventListener('click', () => {
            tModal.querySelectorAll('.field-error, .alert').forEach((el) => el.remove());
            tTitle.textContent = 'Add terminal';
            tId.value       = '0';
            tName.value     = '';
            tAddr.value     = '';
            tLat.value      = String(TRD.boot.map.center[0]);
            tLng.value      = String(TRD.boot.map.center[1]);
            tActive.checked = true;
            TRD.modal.open(tModal);
            ensureTerminalMap();
        });

        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-term-edit]');
            if (!btn) return;
            try {
                const t = JSON.parse(btn.dataset.termEdit);
                tModal.querySelectorAll('.field-error, .alert').forEach((el) => el.remove());
                tTitle.textContent = 'Edit terminal';
                tId.value       = String(t.id || 0);
                tName.value     = t.name || '';
                tAddr.value     = t.address || '';
                tLat.value      = String(t.latitude || TRD.boot.map.center[0]);
                tLng.value      = String(t.longitude || TRD.boot.map.center[1]);
                tActive.checked = t.is_active !== 0 && t.is_active !== false;
                TRD.modal.open(tModal);
                ensureTerminalMap();
            } catch (err) { console.error(err); }
        });

        if (tModal.hasAttribute('open')) ensureTerminalMap();
    }

    document.addEventListener('submit', (e) => {
        const form = e.target.closest('form[data-confirm-delete]');
        if (form && !window.confirm(form.dataset.confirmDelete)) {
            e.preventDefault();
        }
    });
})();
