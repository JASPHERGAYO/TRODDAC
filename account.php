<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
require __DIR__ . '/lib/Accounts.php';
$user = requireLogin();
$isSelfServiceRestricted = in_array($user['role'], ['passenger', 'driver'], true);
$canChangePassword = !$isSelfServiceRestricted;
$canEditName       = !$isSelfServiceRestricted;

if (isPost()) {
    if (!verifyCsrf()) {
        flash('error', 'Your session expired. Please try again.');
        redirect('account.php');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'profile') {
        $result = Accounts::updateProfile(db(), (int)$user['id'], $_POST, $canEditName);
        if ($result['ok']) {
            flash('success', 'Profile updated.');
        } else {
            flash('error', $result['message'] ?: implode(' ', $result['errors']));
        }
    } elseif ($action === 'password') {
        if (!$canChangePassword) {
            flash('error', 'Password changes are not available for this account.');
            redirect('account.php');
        }
        if (!rateLimitAllow('pw_change', $user['id'] . '|' . clientIp(), 8, 900)) {
            flash('error', 'Too many password change attempts. Please wait a few minutes and try again.');
            redirect('account.php');
        }
        $current = (string)($_POST['current_password'] ?? '');
        $new     = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $st = db()->prepare('SELECT password FROM users WHERE id = ?');
        $st->execute([$user['id']]);
        $hash = (string)$st->fetchColumn();

        if (!password_verify($current, $hash)) {
            flash('error', 'Your current password is wrong.');
        } elseif (($msg = validatePassword($new)) !== null) {
            flash('error', $msg);
        } elseif ($new !== $confirm) {
            flash('error', 'The new passwords do not match.');
        } else {
            db()->prepare('UPDATE users SET password = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            flash('success', 'Password changed.');
        }
    }
    redirect('account.php');
}

$names = ['first_name' => '', 'last_name' => '', 'middle_initial' => ''];
if ($canEditName && schemaHas('users', 'first_name')) {
    $st = db()->prepare('SELECT first_name, last_name, middle_initial FROM users WHERE id = ?');
    $st->execute([$user['id']]);
    $names = $st->fetch() ?: $names;
}

$accountCreatedAt = '';
$driverDetails = null;
if (!$canChangePassword) {
    $st = db()->prepare('SELECT created_at FROM users WHERE id = ?');
    $st->execute([$user['id']]);
    $accountCreatedAt = (string)($st->fetchColumn() ?: '');

    if ($user['role'] === 'driver') {
        $st = db()->prepare(
            'SELECT d.license_number, d.license_expiry, tu.body_number, tu.plate_number
               FROM drivers d
               LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
              WHERE d.user_id = ? LIMIT 1'
        );
        $st->execute([$user['id']]);
        $driverDetails = $st->fetch() ?: null;
    }
}
dashHeader('My account', 'account.php');
?>
        <div class="greet"><h2>My account</h2><p><?= e(ROLE_LABEL[$user['role']]) ?> &middot; <?= e($user['username']) ?> &middot; <?= e($user['email']) ?></p></div>

        <div class="row two">
            <div class="panel glass">
                <h3>Profile</h3>
                <div class="account-avatar-row">
                    <?= userAvatarHtml($user, 'lg') ?>
                    <div class="account-avatar-meta">
                        <b><?= e($user['full_name']) ?></b>
                        <p class="hint">Shown across your dashboard.</p>
                        <button type="button" class="small-btn ghost" data-avatar-open><?= icon('camera') ?><span>Change photo</span></button>
                    </div>
                </div>
                <form method="post" action="account.php">
                    <?= csrfField() ?><input type="hidden" name="action" value="profile">
                    <?php if ($canEditName): ?>
                    <div class="name-row">
                        <div class="grow"><label for="first_name">First name</label>
                            <input type="text" id="first_name" name="first_name" value="<?= e($names['first_name']) ?>" placeholder="e.g. Juan" maxlength="50" required></div>
                        <div class="mi"><label for="middle_initial">M.I.</label>
                            <input type="text" id="middle_initial" name="middle_initial" value="<?= e($names['middle_initial']) ?>" placeholder="e.g. D" maxlength="2"></div>
                    </div>
                    <label for="last_name">Last name</label>
                    <input type="text" id="last_name" name="last_name" value="<?= e($names['last_name']) ?>" placeholder="e.g. Dela Cruz" maxlength="50" required>
                    <?php endif; ?>
                    <label for="phone">Mobile number</label>
                    <input type="tel" id="phone" name="phone" value="<?= e($user['phone']) ?>" placeholder="e.g. 0917 123 4567">
                    <button class="btn" type="submit">Save profile</button>
                </form>
            </div>
            <?php if ($canChangePassword): ?>
            <div class="panel glass">
                <h3>Change password</h3>
                <form method="post" action="account.php">
                    <?= csrfField() ?><input type="hidden" name="action" value="password">
                    <label for="current_password">Current password</label>
                    <input type="password" id="current_password" name="current_password" placeholder="Your current password" autocomplete="current-password" required>
                    <label for="new_password">New password</label>
                    <input type="password" id="new_password" name="new_password" placeholder="At least 8 characters, with a letter and a number" autocomplete="new-password" required>
                    <label for="confirm_password">Confirm new password</label>
                    <input type="password" id="confirm_password" name="confirm_password" placeholder="Type the new password again" autocomplete="new-password" required>
                    <button class="btn" type="submit">Change password</button>
                </form>
            </div>
            <?php else: ?>
            <div class="panel glass">
                <h3>Account details</h3>
                <dl class="kv account-kv">
                    <dt>Full name</dt>
                    <dd><?= e($user['full_name']) ?></dd>
                    <dt>Username</dt>
                    <dd><span class="mono"><?= e($user['username']) ?></span></dd>
                    <dt>Email</dt>
                    <dd><?= e($user['email']) ?></dd>
                    <dt>Role</dt>
                    <dd><span class="pill <?= e($user['role']) ?>"><?= e(ROLE_LABEL[$user['role']]) ?></span></dd>
                    <dt>Mobile number</dt>
                    <dd><?= ($user['phone'] ?? '') !== '' ? e($user['phone']) : '<span class="muted">Not set</span>' ?></dd>
                    <dt>Account status</dt>
                    <dd><span class="pill completed">Active</span></dd>
                    <?php if ($driverDetails): ?>
                    <dt>Tricycle unit</dt>
                    <dd><?php
                        $unitParts = array_values(array_unique(array_filter([
                            (string)($driverDetails['body_number'] ?? ''),
                            (string)($driverDetails['plate_number'] ?? ''),
                        ])));
                        echo $unitParts ? '<span class="mono">' . e(implode(' / ', $unitParts)) . '</span>' : '<span class="muted">Not assigned</span>';
                    ?></dd>
                    <dt>License no.</dt>
                    <dd><span class="mono"><?= e($driverDetails['license_number']) ?></span></dd>
                    <?php if (!empty($driverDetails['license_expiry'])): ?>
                    <dt>License expiry</dt>
                    <dd><?= e(date('M j, Y', strtotime((string)$driverDetails['license_expiry']))) ?></dd>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($accountCreatedAt !== ''): ?>
                    <dt>Member since</dt>
                    <dd><?= e(date('M j, Y', strtotime($accountCreatedAt))) ?></dd>
                    <?php endif; ?>
                    <dt>Last sign-in</dt>
                    <dd><?= !empty($user['last_login_at']) ? e(date('M j, Y g:i A', strtotime((string)$user['last_login_at']))) : 'First session' ?></dd>
                </dl>
                <p class="hint" style="margin-top:14px">Account details are read-only. Contact an Association Officer if you need to update your name, email, or password.</p>
            </div>
            <?php endif; ?>
        </div>
<?php dashFooter();
