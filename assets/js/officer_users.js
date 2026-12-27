// Officer users screen: confirm sheet, role-based fields, copy password. (Dialog handling is in modals.js.)
(function () {
    const $ = (id) => document.getElementById(id);

    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-confirm]');
        if (!btn) return;
        $('cf-action').value = btn.dataset.action;
        $('cf-user').value = btn.dataset.user;
        $('m-confirm-title').textContent = btn.dataset.title || 'Are you sure?';
        $('cf-text').textContent = btn.dataset.text || '';
        const ok = $('cf-ok');
        ok.textContent = btn.dataset.ok || 'Confirm';
        ok.className = 'btn' + (/Disable/.test(ok.textContent) ? ' danger' : '');
        window.TRD.modal.open($('m-confirm'));
    });

    // Show the driver-only fields only for the Driver role.
    const role = $('c_role');
    const driverFields = $('driverFields');
    const license = $('c_license');
    const unit = $('c_unit');
    const operatorSel = $('c_operator');
    function syncRole() {
        const isDriver = role.value === 'driver';
        driverFields.hidden = !isDriver;
        license.required = isDriver;
        unit.required = isDriver;
        if (operatorSel) operatorSel.required = isDriver && operatorSel.options.length > 1;
    }
    if (role) { role.addEventListener('change', syncRole); syncRole(); }

    const copy = $('copy-pw');
    if (copy) {
        copy.addEventListener('click', async () => {
            const text = $('secret-pw').textContent;
            try { await navigator.clipboard.writeText(text); copy.textContent = 'Copied'; }
            catch (e) {
                const r = document.createRange(); r.selectNodeContents($('secret-pw'));
                const s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
                copy.textContent = 'Press Ctrl+C';
            }
        });
    }

    // Edit user & driver details sheet (div[role="dialog"] keeps <dialog> count exact).
    const editModal = $('m-edit-user');
    const editDriverFields = $('editDriverFields');
    const editLicense = $('e_license');

    function syncEditDriverFields(isDriver) {
        if (editDriverFields) editDriverFields.hidden = !isDriver;
        if (editLicense) editLicense.required = isDriver;
    }

    function closeEditModal() {
        if (!editModal) return;
        editModal.hidden = true;
        const avatarModal = $('avatar-modal');
        if (!document.querySelector('dialog[open]') && (!avatarModal || avatarModal.hidden)) {
            document.body.classList.remove('modal-open');
        }
    }

    if (editModal) {
        if (!editModal.hidden) {
            document.body.classList.add('modal-open');
            syncEditDriverFields($('e_role')?.value === 'driver');
        }

        document.addEventListener('click', (e) => {
            const editBtn = e.target.closest('[data-user-edit]');
            if (editBtn) {
                let u = {};
                try { u = JSON.parse(editBtn.dataset.userEdit || '{}'); } catch (err) { return; }
                $('e_user_id').value = u.id || '';
                $('e_role').value = u.role || '';
                $('e_username_hidden').value = u.username || '';
                $('e_who').textContent = '@' + (u.username || '');
                const pill = $('e_role_pill');
                if (pill) {
                    pill.className = 'pill ' + (u.role || 'passenger');
                    pill.textContent = u.role_label || u.role || '';
                }
                $('e_first').value = u.first_name || '';
                $('e_mi').value = u.middle_initial || '';
                $('e_last').value = u.last_name || '';
                $('e_email').value = u.email || '';
                $('e_phone').value = u.phone || '';
                if (editLicense) editLicense.value = u.license_number || '';
                if ($('e_expiry')) $('e_expiry').value = u.license_expiry || '';
                if ($('e_unit')) $('e_unit').value = u.unit_no || '';
                if ($('e_operator')) $('e_operator').value = u.operator_id || '';

                editModal.querySelectorAll('.field-error, .alert').forEach((el) => el.remove());
                editModal.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
                syncEditDriverFields(u.role === 'driver');
                editModal.hidden = false;
                document.body.classList.add('modal-open');
                $('e_first')?.focus();
                return;
            }
            if (e.target.closest('[data-edit-close]') || e.target === editModal) {
                closeEditModal();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !editModal.hidden) closeEditModal();
        });
    }
})();
