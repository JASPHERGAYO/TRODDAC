// Modal dialogs with interruptible open/close transitions and mobile swipe-to-dismiss.
(function () {
    const TRD = window.TRD || (window.TRD = {});
    const $ = (id) => document.getElementById(id);
    const closeTimers = new WeakMap();

    const prefersReduced = () =>
        window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function syncBodyLock() {
        const avatarModal = $('avatar-modal');
        const editModal = $('m-edit-user');
        const sheetOpen = (avatarModal && !avatarModal.hidden) || (editModal && !editModal.hidden);
        if (!document.querySelector('dialog[open]') && !sheetOpen) {
            document.body.classList.remove('modal-open');
        }
    }

    function finishClose(dialog) {
        closeTimers.delete(dialog);
        dialog.classList.remove('is-closing');
        dialog.style.transform = '';
        dialog.style.transition = '';
        if (typeof dialog.close === 'function') {
            try { dialog.close(); } catch (e) { dialog.removeAttribute('open'); }
        } else {
            dialog.removeAttribute('open');
        }
        syncBodyLock();
    }

    function open(dialog) {
        if (!dialog) return;
        if (closeTimers.has(dialog)) {
            clearTimeout(closeTimers.get(dialog));
            closeTimers.delete(dialog);
        }
        dialog.classList.remove('is-closing');
        dialog.style.transform = '';
        dialog.style.transition = '';
        if (!dialog.open && !dialog.hasAttribute('open')) {
            if (typeof dialog.showModal === 'function') {
                try { dialog.showModal(); } catch (e) { dialog.setAttribute('open', ''); }
            } else {
                dialog.setAttribute('open', '');
            }
        }
        document.body.classList.add('modal-open');
    }

    function close(dialog, immediate) {
        if (!dialog) return;
        if (!dialog.open && !dialog.hasAttribute('open')) return;
        if (closeTimers.has(dialog)) {
            clearTimeout(closeTimers.get(dialog));
            closeTimers.delete(dialog);
        }
        if (immediate || prefersReduced()) {
            finishClose(dialog);
            return;
        }
        dialog.style.transform = '';
        dialog.style.transition = '';
        dialog.classList.add('is-closing');
        const timer = setTimeout(() => finishClose(dialog), 190);
        closeTimers.set(dialog, timer);
    }

    TRD.modal = { open, close };

    document.addEventListener('click', (e) => {
        const opener = e.target.closest('[data-open]');
        if (opener) { open($(opener.dataset.open)); return; }
        const closer = e.target.closest('[data-close]');
        if (closer) { close(closer.closest('dialog')); return; }
        if (e.target.tagName === 'DIALOG') close(e.target); // dimmed area outside sheet
    });

    // Smooth exit on Escape key instead of snapping shut.
    document.addEventListener('cancel', (e) => {
        const dialog = e.target;
        if (dialog && dialog.tagName === 'DIALOG') {
            e.preventDefault();
            close(dialog);
        }
    }, true);

    document.addEventListener('close', syncBodyLock, true);

    // Vaul-style mobile bottom-sheet swipe-down-to-dismiss with momentum + upward damping.
    let drag = null;
    document.addEventListener('pointerdown', (e) => {
        if (drag || window.innerWidth >= 640 || e.button > 0) return;
        const dialog = e.target.closest('dialog.modal[open]');
        if (!dialog || dialog.classList.contains('is-closing')) return;
        if (e.target.closest('button, a, input, select, textarea, label')) return;

        const rect = dialog.getBoundingClientRect();
        const inHandle = e.target.closest('.modal-head') || (e.clientY - rect.top <= 48);
        if (!inHandle) return;

        drag = {
            dialog,
            id: e.pointerId,
            startY: e.clientY,
            startAt: Date.now(),
            dy: 0,
        };
        dialog.style.transition = 'none';
        try { dialog.setPointerCapture(e.pointerId); } catch (_) { /* optional */ }
    });

    function rubberband(overshoot, dim) {
        return (overshoot * dim * 0.55) / (dim + 0.55 * Math.abs(overshoot));
    }

    document.addEventListener('pointermove', (e) => {
        if (!drag || e.pointerId !== drag.id) return;
        const rawDy = e.clientY - drag.startY;
        const dy = rawDy < 0 ? rubberband(rawDy, 260) : rawDy; // progressive Apple rubber-band on upward over-drag
        drag.dy = rawDy;
        drag.dialog.style.transform = 'translateY(' + dy.toFixed(1) + 'px)';
    });

    function endDrag(e) {
        if (!drag || e.pointerId !== drag.id) return;
        const { dialog, dy, startAt } = drag;
        drag = null;
        try { dialog.releasePointerCapture(e.pointerId); } catch (_) { /* optional */ }
        const elapsed = Math.max(1, Date.now() - startAt);
        const velocity = dy / elapsed;
        if (dy >= 90 || (dy > 18 && velocity > 0.11)) {
            close(dialog);
        } else {
            dialog.style.transition = 'transform 280ms var(--ease-drawer)';
            dialog.style.transform = 'translateY(0)';
            setTimeout(() => {
                if (!dialog.classList.contains('is-closing')) {
                    dialog.style.transition = '';
                    dialog.style.transform = '';
                }
            }, 290);
        }
    }
    document.addEventListener('pointerup', endDrag);
    document.addEventListener('pointercancel', endDrag);

    document.querySelectorAll('dialog[data-autoopen]').forEach(open);
})();
