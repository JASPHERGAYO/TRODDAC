// Leaflet helpers shared by the passenger, driver, operator and officer screens.
(function () {
    const TRD = window.TRD;
    const cfg = TRD.boot.map;

    const M = {};

    function cityBounds() {
        return Array.isArray(cfg.bounds) && cfg.bounds.length === 2 ? cfg.bounds : null;
    }

    function cityPolygon() {
        return Array.isArray(cfg.polygon) && cfg.polygon.length >= 3 ? cfg.polygon : null;
    }

    function pointInPolygon(lat, lng, poly) {
        let inside = false;
        for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
            const yi = poly[i][0], xi = poly[i][1];
            const yj = poly[j][0], xj = poly[j][1];
            if (((yi > lat) !== (yj > lat)) && (lng < (xj - xi) * (lat - yi) / (yj - yi) + xi)) {
                inside = !inside;
            }
        }
        return inside;
    }

    M.inArea = function (lat, lng) {
        const b = cityBounds();
        if (b) {
            const [[s, w], [n, e]] = b;
            if (lat < s || lat > n || lng < w || lng > e) return false;
        }
        const poly = cityPolygon();
        if (poly) {
            return pointInPolygon(lat, lng, poly);
        }
        return TRD.haversineKm(cfg.center[0], cfg.center[1], lat, lng) <= cfg.radiusKm;
    };

    M.create = function (elementId, options = {}) {
        const b = cityBounds();
        const poly = cityPolygon();
        const mapOpts = {
            zoomControl: true,
            tap: true,
            minZoom: options.minZoom || cfg.minZoom || 12,
            maxZoom: options.maxZoom || 19,
        };
        if (b) {
            mapOpts.maxBounds = L.latLngBounds(b).pad(0.06);
            mapOpts.maxBoundsViscosity = 1.0;
        }
        const initialCenter = options.center || cfg.viewCenter || cfg.center;
        const map = L.map(elementId, mapOpts).setView(initialCenter, options.zoom || cfg.zoom);
        L.tileLayer(cfg.tileUrl, {
            minZoom: mapOpts.minZoom,
            maxZoom: mapOpts.maxZoom,
            attribution: cfg.attribution,
        }).addTo(map);

        // Visually mask everything outside Dasmarinas City, Cavite so the map is cut out to the city.
        if (poly || b) {
            const outer = [[90, -180], [90, 180], [-90, 180], [-90, -180]];
            const hole = poly || [[b[0][0], b[0][1]], [b[1][0], b[0][1]], [b[1][0], b[1][1]], [b[0][0], b[1][1]]];
            L.polygon([outer, hole], {
                stroke: true,
                color: '#1f6feb',
                weight: 2,
                opacity: 0.65,
                fillColor: '#eef2f6',
                fillOpacity: 0.85,
                interactive: false,
            }).addTo(map);
        }

        // Leaflet measures the box on creation; re-measure once layout has settled (phones rotate, panels resize).
        setTimeout(() => map.invalidateSize(), 250);
        window.addEventListener('resize', () => map.invalidateSize());
        window.addEventListener('orientationchange', () => setTimeout(() => map.invalidateSize(), 300));
        return map;
    };

    M.serviceArea = function (map) {
        const poly = cityPolygon();
        if (poly) {
            return L.polygon(poly, { color: '#1f6feb', weight: 1.5, opacity: 0.35, fill: false, dashArray: '5 6', interactive: false }).addTo(map);
        }
        return L.circle(cfg.center, { radius: cfg.radiusKm * 1000, color: '#3f8cff', weight: 1, fill: false, dashArray: '6 8', interactive: false }).addTo(map);
    };

    M.icon = function (kind, text) {
        return L.divIcon({
            className: '',
            html: '<div class="dot dot-' + kind + '">' + TRD.esc(text || '') + '</div>',
            iconSize: kind === 'me' ? [18, 18] : [28, 28],
            iconAnchor: kind === 'me' ? [9, 9] : [14, 14],
        });
    };

    M.marker = function (map, kind, text, lat, lng, options = {}) {
        return L.marker([lat, lng], Object.assign({ icon: M.icon(kind, text) }, options)).addTo(map);
    };

    M.fit = function (map, points, maxZoom) {
        const valid = points.filter((p) => p && Number.isFinite(p[0]) && Number.isFinite(p[1]));
        if (valid.length === 0) return;
        if (valid.length === 1) { map.setView(valid[0], maxZoom || 16); return; }
        map.fitBounds(L.latLngBounds(valid), { padding: [36, 36], maxZoom: maxZoom || 17 });
    };

    M.line = function (map, points, color) {
        return L.polyline(points, { color: color || '#1858bd', weight: 5, opacity: 0.85, lineJoin: 'round' }).addTo(map);
    };

    TRD.map = M;
})();
