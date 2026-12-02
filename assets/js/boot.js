// Shared helpers for every dashboard script: TRD.boot, TRD.api, TRD.esc, TRD.poll, TRD.toast, TRD.beep.
(function () {
    const node = document.getElementById('boot');
    let boot = {};
    try { boot = node ? JSON.parse(node.textContent) : {}; } catch (e) { boot = {}; }

    const TRD = { boot };

    TRD.esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    TRD.money = (n) => '\u20B1' + Number(n || 0).toFixed(2);
    TRD.km = (n) => Number(n || 0).toFixed(2) + ' km';

    TRD.statusLabel = (s) => ({
        available: 'Looking for a driver', pending: 'Looking for a driver', assigned: 'Driver accepted', en_route: 'Driver on the way',
        in_progress: 'On trip', completed: 'Completed', cancelled: 'Cancelled', rejected: 'No driver available',
    }[s] || s);

    /** Calls /api/<path>. Always resolves to an object with ok, status and (on failure) error. */
    TRD.api = async function (path, options = {}) {
        const method = options.method || 'GET';
        const init = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (method !== 'GET') {
            init.headers['Content-Type'] = 'application/json';
            init.headers['X-CSRF-Token'] = boot.csrf || '';
            init.body = JSON.stringify(options.body || {});
        }
        let res;
        try {
            res = await fetch('api/' + path, init);
        } catch (e) {
            return { ok: false, status: 0, error: 'No connection. Check your internet and try again.' };
        }
        if (res.status === 401) {
            window.location.href = 'login.php';
            return { ok: false, status: 401, error: 'Please log in again.' };
        }
        let data;
        try { data = await res.json(); } catch (e) { data = { ok: false, error: 'Unexpected response from the server.' }; }
        data.status = res.status;
        if (res.status === 419) { data.error = 'Your session expired. Reload the page.'; }
        return data;
    };

    /** Runs fn now and then every few seconds while the tab is visible. Returns { stop }. */
    TRD.poll = function (fn, seconds) {
        let timer = null;
        let stopped = false;
        const delay = (seconds || boot.poll || 4) * 1000;
        const run = async () => {
            if (stopped) return;
            if (!document.hidden) {
                try { await fn(); } catch (e) { console.error(e); }
            }
            if (!stopped) timer = setTimeout(run, delay);
        };
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && !stopped) { clearTimeout(timer); run(); }
        });
        run();
        return { stop() { stopped = true; clearTimeout(timer); } };
    };

    // Sonner-inspired toast stack: CSS transitions, hover/visibility pause, swipe-to-dismiss.
    function ensureToastBox() {
        let box = document.getElementById('toasts');
        if (!box) {
            box = document.createElement('div');
            box.id = 'toasts';
            box.className = 'trd-toasts';
            box.setAttribute('aria-live', 'polite');
            document.body.appendChild(box);
        }
        return box;
    }

    function dismissToast(t, immediate) {
        if (!t || t.dataset.state === 'closing') return;
        clearTimeout(t._timer);
        t.dataset.state = 'closing';
        t.style.transform = '';
        t.style.transition = '';
        if (immediate) { t.remove(); return; }
        setTimeout(() => t.remove(), 200);
    }

    TRD.toast = function (message, type) {
        const box = ensureToastBox();
        while (box.children.length >= 4) {
            dismissToast(box.firstElementChild, true);
        }

        const t = document.createElement('div');
        t.className = 'flash glass trd-toast ' + (type || 'info');
        t.dataset.state = 'entering';
        t.setAttribute('role', 'status');

        const msg = document.createElement('span');
        msg.className = 'trd-toast-msg';
        msg.textContent = message;

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'trd-toast-x';
        closeBtn.setAttribute('aria-label', 'Dismiss notification');
        closeBtn.innerHTML = '&times;';
        closeBtn.addEventListener('click', () => dismissToast(t, false));

        t.append(msg, closeBtn);
        box.appendChild(t);

        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                if (t.isConnected && t.dataset.state === 'entering') {
                    t.dataset.state = 'open';
                }
            });
        });

        let remaining = 4500;
        let startedAt = Date.now();
        const pause = () => {
            if (t._paused) return;
            t._paused = true;
            remaining = Math.max(400, remaining - (Date.now() - startedAt));
            clearTimeout(t._timer);
        };
        const resume = () => {
            if (!t._paused || t.dataset.state === 'closing') return;
            t._paused = false;
            startedAt = Date.now();
            t._timer = setTimeout(() => dismissToast(t, false), remaining);
        };

        t._timer = setTimeout(() => dismissToast(t, false), remaining);
        t.addEventListener('pointerenter', pause);
        t.addEventListener('pointerleave', resume);
        document.addEventListener('visibilitychange', () => {
            if (!t.isConnected) return;
            if (document.hidden) pause(); else resume();
        });

        // Swipe-down or swipe-right dismissal with velocity threshold (> 0.11 px/ms).
        let swipe = null;
        t.addEventListener('pointerdown', (e) => {
            if (swipe || e.target.closest('button') || e.button > 0) return;
            pause();
            swipe = { id: e.pointerId, sx: e.clientX, sy: e.clientY, at: Date.now(), dx: 0, dy: 0 };
            t.style.transition = 'none';
            try { t.setPointerCapture(e.pointerId); } catch (_) { /* optional */ }
        });
        t.addEventListener('pointermove', (e) => {
            if (!swipe || e.pointerId !== swipe.id) return;
            const dx = e.clientX - swipe.sx;
            const dy = Math.max(-12, e.clientY - swipe.sy);
            swipe.dx = dx;
            swipe.dy = dy;
            t.style.transform = 'translate3d(' + dx.toFixed(1) + 'px, ' + dy.toFixed(1) + 'px, 0)';
        });
        const finishSwipe = (e) => {
            if (!swipe || e.pointerId !== swipe.id) return;
            const { dx, dy, at } = swipe;
            swipe = null;
            try { t.releasePointerCapture(e.pointerId); } catch (_) { /* optional */ }
            const dt = Math.max(1, Date.now() - at);
            const vX = Math.abs(dx) / dt;
            const vY = dy / dt;
            if (Math.abs(dx) >= 72 || dy >= 44 || (Math.abs(dx) > 16 && vX > 0.11) || (dy > 14 && vY > 0.11)) {
                dismissToast(t, false);
            } else {
                t.style.transition = 'transform 220ms var(--ease-out)';
                t.style.transform = '';
                setTimeout(() => { if (t.isConnected) t.style.transition = ''; }, 230);
                resume();
            }
        };
        t.addEventListener('pointerup', finishSwipe);
        t.addEventListener('pointercancel', finishSwipe);
    };

    let audio = null;
    TRD.beep = function () {
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            const o = audio.createOscillator();
            const g = audio.createGain();
            o.type = 'sine'; o.frequency.value = 880;
            g.gain.setValueAtTime(0.0001, audio.currentTime);
            g.gain.exponentialRampToValueAtTime(0.25, audio.currentTime + 0.02);
            g.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + 0.6);
            o.connect(g); g.connect(audio.destination);
            o.start(); o.stop(audio.currentTime + 0.65);
        } catch (e) { /* sound is optional */ }
        try { if (navigator.vibrate) navigator.vibrate([200, 100, 200]); } catch (e) { /* optional */ }
    };

    TRD.haversineKm = function (lat1, lng1, lat2, lng2) {
        const rad = (d) => d * Math.PI / 180;
        const a = Math.sin(rad(lat2 - lat1) / 2) ** 2 + Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(rad(lng2 - lng1) / 2) ** 2;
        return 2 * 6371.0088 * Math.asin(Math.min(1, Math.sqrt(a)));
    };

    window.TRD = TRD;

    // Dark / light theme toggle persisted in localStorage across every dashboard.
    (function initThemeToggle() {
        const metaThemes = document.querySelectorAll('meta[name="theme-color"]');
        function applyTheme(mode) {
            const isDark = mode === 'dark';
            document.documentElement.dataset.theme = isDark ? 'dark' : 'light';
            metaThemes.forEach((m) => m.setAttribute('content', isDark ? '#161d24' : '#ffffff'));
            document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
                btn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
                btn.setAttribute('title', isDark ? 'Switch to light mode' : 'Switch to dark mode');
            });
        }
        applyTheme(document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light');
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-theme-toggle]');
            if (!btn) return;
            const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem('trd_theme', next); } catch (err) { /* storage optional */ }
            applyTheme(next);
        });
    })();

    // Profile picture uploader shared across every dashboard.
    (function initAvatarUploader() {
        const modal = document.getElementById('avatar-modal');
        if (!modal) return;
        const form      = document.getElementById('avatar-form');
        const fileInput = document.getElementById('avatar-file');
        const fileLabel = document.getElementById('avatar-file-label');
        const preview   = document.getElementById('avatar-preview');
        const errBox    = document.getElementById('avatar-error');
        const saveBtn   = document.getElementById('avatar-save-btn');
        const removeBtn = document.getElementById('avatar-remove-btn');

        const user = boot.user || {};
        let currentUrl = user.avatarUrl || null;
        const initial  = user.initial || '?';
        let previewObjUrl = null;
        let busy = false;

        function setError(msg) {
            errBox.textContent = msg || '';
            errBox.hidden = !msg;
        }

        function renderAvatarEl(el, url) {
            el.classList.toggle('has-photo', Boolean(url));
            el.innerHTML = '';
            if (url) {
                const img = document.createElement('img');
                img.src = url;
                img.alt = '';
                img.className = 'avatar-img';
                el.appendChild(img);
            } else {
                el.textContent = initial;
            }
        }

        function syncAllAvatars(url) {
            currentUrl = url;
            document.querySelectorAll('[data-user-avatar]').forEach((el) => renderAvatarEl(el, url));
            renderAvatarEl(preview, url);
            removeBtn.hidden = !url;
        }

        function resetPicker() {
            if (previewObjUrl) { URL.revokeObjectURL(previewObjUrl); previewObjUrl = null; }
            fileInput.value = '';
            fileLabel.textContent = 'Choose a photo from your device';
            saveBtn.disabled = true;
            setError('');
            renderAvatarEl(preview, currentUrl);
        }

        function openModal() {
            resetPicker();
            modal.hidden = false;
            document.body.classList.add('modal-open');
        }

        function closeModal() {
            if (busy) return;
            modal.hidden = true;
            resetPicker();
            if (!document.querySelector('dialog[open]')) document.body.classList.remove('modal-open');
        }

        document.addEventListener('click', (e) => {
            if (e.target.closest('[data-avatar-open]')) { openModal(); return; }
            if (e.target.closest('[data-avatar-close]') || e.target === modal) { closeModal(); }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !modal.hidden) closeModal();
        });

        fileInput.addEventListener('change', () => {
            setError('');
            if (previewObjUrl) { URL.revokeObjectURL(previewObjUrl); previewObjUrl = null; }
            const f = fileInput.files && fileInput.files[0];
            if (!f) {
                fileLabel.textContent = 'Choose a photo from your device';
                saveBtn.disabled = true;
                renderAvatarEl(preview, currentUrl);
                return;
            }
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(f.type)) {
                setError('Only JPG, PNG, and WebP images are allowed.');
                fileInput.value = '';
                saveBtn.disabled = true;
                return;
            }
            if (f.size > 2 * 1024 * 1024) {
                setError('Image must be 2 MB or smaller.');
                fileInput.value = '';
                saveBtn.disabled = true;
                return;
            }
            previewObjUrl = URL.createObjectURL(f);
            renderAvatarEl(preview, previewObjUrl);
            fileLabel.textContent = f.name;
            saveBtn.disabled = false;
        });

        async function sendFormData(fd, btn, busyLabel, idleLabel) {
            busy = true;
            setError('');
            btn.disabled = true;
            btn.textContent = busyLabel;
            try {
                const res = await fetch('api/profile_picture.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-CSRF-Token': boot.csrf || '' },
                    body: fd,
                });
                if (res.status === 401) { window.location.href = 'login.php'; return; }
                const data = await res.json().catch(() => ({ ok: false, error: 'Unexpected server response.' }));
                if (!res.ok || !data.ok) {
                    setError(data.error || 'Could not update profile picture.');
                    return;
                }
                const bust = data.url ? data.url + '?v=' + Date.now() : null;
                syncAllAvatars(bust);
                busy = false;
                closeModal();
                TRD.toast(data.message || 'Profile picture updated.', 'success');
            } catch (err) {
                setError('No connection. Check your internet and try again.');
            } finally {
                busy = false;
                btn.textContent = idleLabel;
                if (!modal.hidden) btn.disabled = (btn === saveBtn && !(fileInput.files && fileInput.files[0]));
            }
        }

        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const f = fileInput.files && fileInput.files[0];
            if (!f || busy) return;
            const fd = new FormData();
            fd.append('action', 'upload');
            fd.append('avatar', f);
            sendFormData(fd, saveBtn, 'Uploading...', 'Upload photo');
        });

        removeBtn.addEventListener('click', () => {
            if (busy || !currentUrl) return;
            const fd = new FormData();
            fd.append('action', 'remove');
            sendFormData(fd, removeBtn, 'Removing...', 'Remove photo');
        });
    })();

    // Mobile/tablet off-canvas hamburger drawer with swipe-left-to-close.
    (function initMobileNav() {
        const sidebar  = document.getElementById('app-sidebar');
        const toggle   = document.getElementById('nav-toggle');
        const backdrop = document.getElementById('nav-backdrop');
        if (!sidebar || !toggle || !backdrop) return;

        function setOpen(open, restoreFocus) {
            sidebar.style.transition = '';
            sidebar.style.transform = '';
            document.body.classList.toggle('nav-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (!open && restoreFocus) toggle.focus();
        }

        document.addEventListener('click', (e) => {
            if (e.target.closest('[data-nav-open]')) {
                setOpen(!document.body.classList.contains('nav-open'), false);
                return;
            }
            if (e.target.closest('[data-nav-close]')) {
                setOpen(false, true);
                return;
            }
            if (document.body.classList.contains('nav-open') && e.target.closest('.side-nav a')) {
                setOpen(false, false);
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && document.body.classList.contains('nav-open')) {
                setOpen(false, true);
            }
        });

        const mq = window.matchMedia && window.matchMedia('(min-width: 1024px)');
        if (mq && mq.addEventListener) {
            mq.addEventListener('change', (ev) => {
                if (ev.matches && document.body.classList.contains('nav-open')) {
                    setOpen(false, false);
                }
            });
        }

        // Swipe left on open drawer to dismiss with momentum + rightward damping.
        let drag = null;
        sidebar.addEventListener('pointerdown', (e) => {
            if (drag || window.innerWidth >= 1024 || e.button > 0) return;
            if (!document.body.classList.contains('nav-open')) return;
            if (e.target.closest('button, a, input, form')) return;
            drag = { id: e.pointerId, sx: e.clientX, at: Date.now(), dx: 0 };
            sidebar.style.transition = 'none';
            try { sidebar.setPointerCapture(e.pointerId); } catch (_) { /* optional */ }
        });
        sidebar.addEventListener('pointermove', (e) => {
            if (!drag || e.pointerId !== drag.id) return;
            const rawDx = e.clientX - drag.sx;
            const dx = rawDx > 0 ? (rawDx * 260 * 0.55) / (260 + 0.55 * rawDx) : rawDx;
            drag.dx = rawDx;
            sidebar.style.transform = 'translateX(' + dx.toFixed(1) + 'px)';
        });
        const finishDrag = (e) => {
            if (!drag || e.pointerId !== drag.id) return;
            const { dx, at } = drag;
            drag = null;
            try { sidebar.releasePointerCapture(e.pointerId); } catch (_) { /* optional */ }
            const elapsed = Math.max(1, Date.now() - at);
            const velocity = -dx / elapsed;
            if (-dx >= 80 || (-dx > 18 && velocity > 0.11)) {
                setOpen(false, false);
            } else {
                sidebar.style.transition = 'transform 260ms var(--ease-drawer)';
                sidebar.style.transform = 'translateX(0)';
                setTimeout(() => {
                    if (document.body.classList.contains('nav-open')) {
                        sidebar.style.transition = '';
                        sidebar.style.transform = '';
                    }
                }, 270);
            }
        };
        sidebar.addEventListener('pointerup', finishDrag);
        sidebar.addEventListener('pointercancel', finishDrag);
    })();
})();
