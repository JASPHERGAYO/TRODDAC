<?php
declare(strict_types=1);

require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/api.php';
require __DIR__ . '/config/layout.php';
require __DIR__ . '/lib/Accounts.php';

$user = requireRole(['officer']);
$pdo  = db();

const UNIT_STATUS_LABEL = [
    'active'      => 'Active',
    'maintenance' => 'Maintenance',
    'retired'     => 'Retired',
];

function unitIsBusy(PDO $pdo, int $unitId): bool
{
    $b = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE unit_id = ? AND status IN ('assigned','en_route','in_progress')");
    $b->execute([$unitId]);
    if ((int)$b->fetchColumn() > 0) {
        return true;
    }
    $r = $pdo->prepare("SELECT COUNT(*) FROM route_assignments WHERE unit_id = ? AND status = 'active' AND end_datetime > NOW()");
    $r->execute([$unitId]);
    return (int)$r->fetchColumn() > 0;
}

if (isPost()) {
    if (!verifyCsrf()) {
        flash('error', 'Your session expired. Please try again.');
        redirect('officer_fleet.php');
    }
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'save_unit') {
            $id       = (int)($_POST['id'] ?? 0);
            $bodyNo   = strtoupper(Accounts::clean($_POST['body_number'] ?? ''));
            $plateNo  = strtoupper(Accounts::clean($_POST['plate_number'] ?? ''));
            $model    = Accounts::clean($_POST['make_model'] ?? '');
            $color    = Accounts::clean($_POST['color'] ?? '');
            $cap      = filter_var(trim((string)($_POST['capacity'] ?? '3')), FILTER_VALIDATE_INT);
            $status   = (string)($_POST['status'] ?? 'active');
            $driverId = (int)($_POST['driver_id'] ?? 0);

            $errors = [];
            if ($id > 0) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM tricycle_units WHERE id = ?');
                $st->execute([$id]);
                if ((int)$st->fetchColumn() === 0) {
                    $errors['general'] = 'That tricycle unit no longer exists.';
                }
            }
            if (!preg_match('/^[A-Z0-9][A-Z0-9\-\/ ]{0,19}$/', $bodyNo)) {
                $errors['body_number'] = 'Enter a valid body / unit number (e.g. B-005).';
            } else {
                $st = $pdo->prepare('SELECT id FROM tricycle_units WHERE body_number = ? AND id <> ? LIMIT 1');
                $st->execute([$bodyNo, $id]);
                if ($st->fetchColumn() !== false) {
                    $errors['body_number'] = 'Unit number "' . $bodyNo . '" already exists.';
                }
            }
            if ($plateNo !== '') {
                if (!preg_match('/^[A-Z0-9][A-Z0-9\-\/ ]{0,19}$/', $plateNo)) {
                    $errors['plate_number'] = 'Enter a valid plate number (e.g. TRC-0005), or leave blank.';
                } else {
                    $st = $pdo->prepare('SELECT id FROM tricycle_units WHERE plate_number = ? AND id <> ? LIMIT 1');
                    $st->execute([$plateNo, $id]);
                    if ($st->fetchColumn() !== false) {
                        $errors['plate_number'] = 'Plate number "' . $plateNo . '" is already registered to another unit.';
                    }
                }
            }
            if (charLength($model) > 80) {
                $errors['make_model'] = 'Make / model can be up to 80 characters.';
            }
            if (charLength($color) > 30) {
                $errors['color'] = 'Color can be up to 30 characters.';
            }
            if ($cap === false || $cap < 1 || $cap > 6) {
                $errors['capacity'] = 'Capacity must be between 1 and 6 passengers.';
            }
            if (!isset(UNIT_STATUS_LABEL[$status])) {
                $errors['status'] = 'Choose a valid unit status.';
            }
            if ($id > 0 && $status !== 'active' && unitIsBusy($pdo, $id)) {
                $errors['status'] = 'This tricycle unit is currently on a live trip or active route. Finish it before changing status.';
            }
            if ($driverId > 0) {
                if ($status !== 'active') {
                    $errors['driver_id'] = 'Only an active tricycle unit can be assigned to a driver.';
                } else {
                    $ds = $pdo->prepare('SELECT d.id, d.status, d.default_unit_id, u.is_active AS user_active
                                           FROM drivers d JOIN users u ON u.id = d.user_id
                                          WHERE d.id = ? AND d.is_active = 1');
                    $ds->execute([$driverId]);
                    $drv = $ds->fetch();
                    if (!$drv || (int)$drv['user_active'] !== 1) {
                        $errors['driver_id'] = 'Selected driver is not active.';
                    } elseif ($drv['status'] === 'on_trip' && (int)$drv['default_unit_id'] !== $id) {
                        $errors['driver_id'] = 'That driver is currently on a live passenger trip.';
                    }
                }
            }

            if ($id > 0 && !$errors) {
                $curOwnerSt = $pdo->prepare('SELECT id, status FROM drivers WHERE default_unit_id = ? LIMIT 1');
                $curOwnerSt->execute([$id]);
                $curOwner = $curOwnerSt->fetch();
                if ($curOwner && (int)$curOwner['id'] !== $driverId && $curOwner['status'] === 'on_trip') {
                    $errors['driver_id'] = 'The current driver of this unit is on a live passenger trip.';
                }
            }

            if ($errors) {
                $_SESSION['unit_form'] = ['old' => $_POST, 'errors' => $errors];
                redirect('officer_fleet.php');
            }

            $pdo->beginTransaction();
            $plateVal = $plateNo !== '' ? $plateNo : null;
            $modelVal = $model !== '' ? $model : null;
            $colorVal = $color !== '' ? $color : null;
            if ($id > 0) {
                $pdo->prepare('UPDATE tricycle_units SET body_number = ?, plate_number = ?, make_model = ?, color = ?, capacity = ?, status = ? WHERE id = ?')
                    ->execute([$bodyNo, $plateVal, $modelVal, $colorVal, $cap, $status, $id]);
                $unitId = $id;
            } else {
                $pdo->prepare('INSERT INTO tricycle_units (body_number, plate_number, make_model, color, capacity, status) VALUES (?,?,?,?,?,?)')
                    ->execute([$bodyNo, $plateVal, $modelVal, $colorVal, $cap, $status]);
                $unitId = (int)$pdo->lastInsertId();
            }

            // Detach any driver currently pointing to this unit if reassigned or cleared.
            $pdo->prepare('UPDATE drivers SET default_unit_id = NULL WHERE default_unit_id = ? AND id <> ?')->execute([$unitId, $driverId]);
            if ($driverId > 0) {
                $pdo->prepare('UPDATE drivers SET default_unit_id = ? WHERE id = ?')->execute([$unitId, $driverId]);
            }
            $pdo->commit();
            flash('success', ($id > 0 ? 'Updated unit ' : 'Added unit ') . $bodyNo . ($plateVal ? ' (' . $plateVal . ')' : '') . '.');
            redirect('officer_fleet.php');
        }

        if ($action === 'set_unit_status') {
            $id     = (int)($_POST['id'] ?? 0);
            $status = (string)($_POST['status'] ?? '');
            if (!isset(UNIT_STATUS_LABEL[$status])) {
                flash('error', 'Choose a valid unit status.');
            } else {
                $st = $pdo->prepare('SELECT body_number FROM tricycle_units WHERE id = ?');
                $st->execute([$id]);
                $bodyNo = $st->fetchColumn();
                if ($bodyNo === false) {
                    flash('error', 'That tricycle unit was not found.');
                } elseif ($status !== 'active' && unitIsBusy($pdo, $id)) {
                    flash('error', 'Unit ' . $bodyNo . ' is currently on a live trip or active route.');
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE tricycle_units SET status = ? WHERE id = ?')->execute([$status, $id]);
                    if ($status === 'retired') {
                        $pdo->prepare('UPDATE drivers SET default_unit_id = NULL WHERE default_unit_id = ?')->execute([$id]);
                    }
                    $pdo->commit();
                    flash('success', 'Unit ' . $bodyNo . ' marked as ' . strtolower(UNIT_STATUS_LABEL[$status]) . '.');
                }
            }
            redirect('officer_fleet.php');
        }

        if ($action === 'save_terminal') {
            $id     = (int)($_POST['id'] ?? 0);
            $name   = Accounts::clean($_POST['name'] ?? '');
            $addr   = Accounts::clean($_POST['address'] ?? '');
            $lat    = numberOrNull($_POST['latitude'] ?? null);
            $lng    = numberOrNull($_POST['longitude'] ?? null);
            $active = !empty($_POST['is_active']) ? 1 : 0;

            $errors = [];
            $oldTerm = null;
            if ($id > 0) {
                $st = $pdo->prepare('SELECT id, latitude, longitude FROM terminals WHERE id = ?');
                $st->execute([$id]);
                $oldTerm = $st->fetch() ?: null;
                if (!$oldTerm) {
                    $errors['general'] = 'That terminal no longer exists.';
                }
            }
            if (charLength($name) < 3 || charLength($name) > 100) {
                $errors['name'] = 'Enter a terminal name (3 to 100 characters).';
            } else {
                $st = $pdo->prepare('SELECT id FROM terminals WHERE name = ? AND id <> ? LIMIT 1');
                $st->execute([$name, $id]);
                if ($st->fetchColumn() !== false) {
                    $errors['name'] = 'A terminal named "' . $name . '" already exists.';
                }
            }
            if (charLength($addr) > 255) {
                $errors['address'] = 'Address can be up to 255 characters.';
            }
            if (!validLatLng($lat, $lng) || !insideServiceArea($lat, $lng)) {
                $errors['latitude'] = 'Pick a valid terminal location inside the TRODDAC service area.';
            }

            if ($errors) {
                $_SESSION['fleet_term_form'] = ['old' => $_POST, 'errors' => $errors];
                redirect('officer_fleet.php');
            }

            $latR = round((float)$lat, 7);
            $lngR = round((float)$lng, 7);
            $addrVal = $addr !== '' ? $addr : null;

            $pdo->beginTransaction();
            if ($id > 0) {
                $pdo->prepare('UPDATE terminals SET name = ?, address = ?, latitude = ?, longitude = ?, is_active = ? WHERE id = ?')
                    ->execute([$name, $addrVal, $latR, $lngR, $active, $id]);
                if ((float)$oldTerm['latitude'] !== $latR || (float)$oldTerm['longitude'] !== $lngR) {
                    $pdo->prepare('UPDATE routes SET path_json = NULL WHERE origin_terminal_id = ? OR destination_terminal_id = ?')
                        ->execute([$id, $id]);
                }
            } else {
                $pdo->prepare('INSERT INTO terminals (name, address, latitude, longitude, is_active) VALUES (?,?,?,?,?)')
                    ->execute([$name, $addrVal, $latR, $lngR, $active]);
            }
            $pdo->commit();
            flash('success', ($id > 0 ? 'Updated terminal "' : 'Added terminal "') . $name . '".');
            redirect('officer_fleet.php');
        }

        if ($action === 'delete_terminal') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare('SELECT name FROM terminals WHERE id = ?');
            $st->execute([$id]);
            $tName = $st->fetchColumn();
            if ($tName === false) {
                flash('error', 'That terminal was not found.');
            } else {
                $used = $pdo->prepare('SELECT COUNT(*) FROM routes WHERE origin_terminal_id = ? OR destination_terminal_id = ?');
                $used->execute([$id, $id]);
                $cnt = (int)$used->fetchColumn();
                if ($cnt > 0) {
                    flash('error', 'Cannot delete "' . $tName . '" because it is used by ' . $cnt . ' route' . ($cnt === 1 ? '' : 's') . '. Delete or update those routes first.');
                } else {
                    $pdo->prepare('DELETE FROM terminals WHERE id = ?')->execute([$id]);
                    flash('success', 'Deleted terminal "' . $tName . '".');
                }
            }
            redirect('officer_fleet.php');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('TRODDAC officer_fleet: ' . $e->getMessage());
        flash('error', isSchemaError($e) ? SCHEMA_HELP : 'Could not save changes. Please check your inputs and try again.');
        redirect('officer_fleet.php');
    }
}

// ---- Filters & Queries ----
$q            = Accounts::clean($_GET['q'] ?? '');
$statusFilter = (string)($_GET['status'] ?? '');

$unitCounts = ['active' => 0, 'maintenance' => 0, 'retired' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) c FROM tricycle_units GROUP BY status') as $uc) {
    $unitCounts[$uc['status']] = (int)$uc['c'];
}

$where  = [];
$params = [];
if ($q !== '') {
    $where[] = "(tu.body_number LIKE ? ESCAPE '\\\\' OR COALESCE(tu.plate_number, '') LIKE ? ESCAPE '\\\\' OR COALESCE(tu.make_model, '') LIKE ? ESCAPE '\\\\' OR COALESCE(u.full_name, '') LIKE ? ESCAPE '\\\\')";
    $like    = '%' . escapeLike($q) . '%';
    array_push($params, $like, $like, $like, $like);
}
if (isset(UNIT_STATUS_LABEL[$statusFilter])) {
    $where[]  = 'tu.status = ?';
    $params[] = $statusFilter;
}

$uSt = $pdo->prepare('SELECT tu.id, tu.body_number, tu.plate_number, tu.make_model, tu.color, tu.capacity, tu.status,
                             d.id AS driver_id, u.full_name AS driver_name, d.status AS driver_status
                        FROM tricycle_units tu
                        LEFT JOIN drivers d ON d.default_unit_id = tu.id AND d.is_active = 1
                        LEFT JOIN users u ON u.id = d.user_id AND u.is_active = 1'
                     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
                     . ' ORDER BY FIELD(tu.status, "active", "maintenance", "retired"), tu.body_number ASC LIMIT 300');
$uSt->execute($params);
$units = $uSt->fetchAll();

$driversList = $pdo->query("SELECT d.id, u.full_name, d.default_unit_id, COALESCE(tu.plate_number, tu.body_number) AS cur_unit
                              FROM drivers d
                              JOIN users u ON u.id = d.user_id
                              LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
                             WHERE d.is_active = 1 AND u.is_active = 1
                             ORDER BY u.full_name")->fetchAll();

$terminals = $pdo->query("SELECT t.id, t.name, t.address, t.latitude, t.longitude, t.is_active,
                                 (SELECT COUNT(*) FROM routes r WHERE r.origin_terminal_id = t.id OR r.destination_terminal_id = t.id) AS route_count
                            FROM terminals t
                           ORDER BY t.is_active DESC, t.name ASC")->fetchAll();

$activeTermCount = 0;
foreach ($terminals as $t) {
    if ((int)$t['is_active'] === 1) {
        $activeTermCount++;
    }
}

$uForm   = $_SESSION['unit_form'] ?? null; unset($_SESSION['unit_form']);
$uOld    = $uForm['old'] ?? [];
$uErrors = $uForm['errors'] ?? [];
$uVal    = static fn(string $k, string $d = '') => e((string)($uOld[$k] ?? $d));
$uErr    = static fn(string $k) => isset($uErrors[$k]) ? '<small class="field-error" role="alert">' . e($uErrors[$k]) . '</small>' : '';

$tForm   = $_SESSION['fleet_term_form'] ?? null; unset($_SESSION['fleet_term_form']);
$tOld    = $tForm['old'] ?? [];
$tErrors = $tForm['errors'] ?? [];
$tVal    = static fn(string $k, string $d = '') => e((string)($tOld[$k] ?? $d));
$tErr    = static fn(string $k) => isset($tErrors[$k]) ? '<small class="field-error" role="alert">' . e($tErrors[$k]) . '</small>' : '';
$tActiveChecked = $tForm ? !empty($tOld['is_active']) : true;

$cfgCenter = appConfig()['service_area'];

dashHeader('Fleet & terminals', 'officer_fleet.php', ['maps' => true]);
?>
        <div class="greet">
            <div>
                <h2>Fleet &amp; terminals</h2>
                <p>Manage tricycle unit status, driver assignments, and official terminal pins.</p>
            </div>
        </div>

        <div class="row stats">
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('car') ?></span>Active units</div><div class="stat-body"><b><?= $unitCounts['active'] ?></b></div></div>
            <div class="stat-card glass<?= $unitCounts['maintenance'] > 0 ? ' attn' : '' ?>"><div class="stat-top"><span class="chip"><?= icon('clock') ?></span>In maintenance</div><div class="stat-body"><b><?= $unitCounts['maintenance'] ?></b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('shield') ?></span>Retired units</div><div class="stat-body"><b><?= $unitCounts['retired'] ?></b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('pin') ?></span>Active terminals</div><div class="stat-body"><b><?= $activeTermCount ?></b></div></div>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Tricycle units (<?= count($units) ?>)</h3>
                <button type="button" class="small-btn" id="new-unit">+ Add tricycle unit</button>
            </div>
            <form method="get" action="officer_fleet.php" class="filter-bar" style="margin-bottom:14px">
                <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search unit no., plate, model or driver" aria-label="Search tricycle units">
                <select name="status" aria-label="Filter by status">
                    <option value="">All statuses</option>
                    <?php foreach (UNIT_STATUS_LABEL as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn ghost" type="submit">Search</button>
            </form>

            <?php if ($units): ?>
                <div class="user-grid">
                    <?php foreach ($units as $u):
                        $uid    = (int)$u['id'];
                        $stName = (string)$u['status'];
                        $pillCls = $stName === 'active' ? 'completed' : ($stName === 'maintenance' ? 'pending' : 'off');
                        $editJson = e((string)json_encode([
                            'id'           => $uid,
                            'body_number'  => $u['body_number'],
                            'plate_number' => (string)($u['plate_number'] ?? ''),
                            'make_model'   => (string)($u['make_model'] ?? ''),
                            'color'        => (string)($u['color'] ?? ''),
                            'capacity'     => (int)$u['capacity'],
                            'status'       => $stName,
                            'driver_id'    => (int)($u['driver_id'] ?? 0),
                        ], JSON_HEX_TAG | JSON_HEX_AMP));
                    ?>
                        <article class="item user-card<?= $stName === 'retired' ? ' route-disabled' : '' ?>">
                            <div class="head">
                                <b><span class="mono"><?= e($u['body_number']) ?></span><?= $u['plate_number'] ? ' &middot; <span class="mono">' . e($u['plate_number']) . '</span>' : '' ?></b>
                                <span class="pill <?= $pillCls ?>"><?= e(UNIT_STATUS_LABEL[$stName]) ?></span>
                            </div>
                            <dl class="kv compact">
                                <dt>Driver</dt><dd><?= $u['driver_name'] ? e($u['driver_name']) : '<span class="muted">Unassigned</span>' ?></dd>
                                <dt>Model</dt><dd><?= $u['make_model'] ? e($u['make_model']) : '<span class="muted">Not set</span>' ?><?= $u['color'] ? ' &middot; ' . e($u['color']) : '' ?></dd>
                                <dt>Capacity</dt><dd><?= (int)$u['capacity'] ?> passenger<?= (int)$u['capacity'] === 1 ? '' : 's' ?></dd>
                            </dl>
                            <div class="actions">
                                <button type="button" class="small-btn ghost" data-unit-edit="<?= $editJson ?>">Edit unit</button>
                                <?php if ($stName === 'active'): ?>
                                    <form method="post" action="officer_fleet.php" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="set_unit_status">
                                        <input type="hidden" name="id" value="<?= $uid ?>">
                                        <input type="hidden" name="status" value="maintenance">
                                        <button type="submit" class="small-btn ghost">Maintenance</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="officer_fleet.php" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="set_unit_status">
                                        <input type="hidden" name="id" value="<?= $uid ?>">
                                        <input type="hidden" name="status" value="active">
                                        <button type="submit" class="small-btn ok">Activate</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty">No tricycle units match your search.</div>
            <?php endif; ?>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Terminals (<?= count($terminals) ?>)</h3>
                <button type="button" class="small-btn ghost" id="new-terminal">+ Add terminal</button>
            </div>
            <?php if ($terminals): ?>
                <div class="user-grid">
                    <?php foreach ($terminals as $tm):
                        $tid   = (int)$tm['id'];
                        $tAct  = (int)$tm['is_active'] === 1;
                        $rCnt  = (int)$tm['route_count'];
                        $tJson = e((string)json_encode([
                            'id'        => $tid,
                            'name'      => $tm['name'],
                            'address'   => (string)($tm['address'] ?? ''),
                            'latitude'  => (string)$tm['latitude'],
                            'longitude' => (string)$tm['longitude'],
                            'is_active' => $tAct ? 1 : 0,
                        ], JSON_HEX_TAG | JSON_HEX_AMP));
                    ?>
                        <article class="item user-card<?= $tAct ? '' : ' route-disabled' ?>">
                            <div class="head">
                                <b><?= e($tm['name']) ?></b>
                                <span class="pill <?= $tAct ? 'completed' : 'off' ?>"><?= $tAct ? 'Active' : 'Disabled' ?></span>
                            </div>
                            <dl class="kv compact">
                                <dt>Address</dt><dd><?= $tm['address'] ? e($tm['address']) : '<span class="muted">Not set</span>' ?></dd>
                                <dt>Coords</dt><dd class="mono"><?= e(number_format((float)$tm['latitude'], 5)) ?>, <?= e(number_format((float)$tm['longitude'], 5)) ?></dd>
                                <dt>Routes</dt><dd><?= $rCnt ?> route<?= $rCnt === 1 ? '' : 's' ?></dd>
                            </dl>
                            <div class="actions">
                                <button type="button" class="small-btn ghost" data-term-edit="<?= $tJson ?>">Edit</button>
                                <form method="post" action="officer_fleet.php" class="inline-form" data-confirm-delete="Delete terminal <?= e($tm['name']) ?>?">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_terminal">
                                    <input type="hidden" name="id" value="<?= $tid ?>">
                                    <button type="submit" class="small-btn danger">Delete</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty">No terminals registered yet.</div>
            <?php endif; ?>
        </div>

        <!-- Add / Edit Tricycle Unit -->
        <dialog class="modal" id="m-unit" <?= $uForm ? 'data-autoopen="1"' : '' ?> aria-labelledby="m-unit-title">
            <form method="post" action="officer_fleet.php" class="modal-body" novalidate>
                <div class="modal-head">
                    <h3 id="m-unit-title"><?= (int)($uOld['id'] ?? 0) > 0 ? 'Edit tricycle unit' : 'Add tricycle unit' ?></h3>
                    <button type="button" class="x" data-close aria-label="Close">&times;</button>
                </div>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_unit">
                <input type="hidden" name="id" id="u-id" value="<?= $uVal('id', '0') ?>">

                <?php if (!empty($uErrors['general'])): ?><div class="alert" role="alert"><?= e($uErrors['general']) ?></div><?php endif; ?>

                <div class="form-grid">
                    <div>
                        <label for="u-body">Body / unit no.</label>
                        <input type="text" id="u-body" name="body_number" value="<?= $uVal('body_number') ?>" placeholder="e.g. B-005" maxlength="20" required>
                        <?= $uErr('body_number') ?>
                    </div>
                    <div>
                        <label for="u-plate">Plate number (optional)</label>
                        <input type="text" id="u-plate" name="plate_number" value="<?= $uVal('plate_number') ?>" placeholder="e.g. TRC-0005" maxlength="20">
                        <?= $uErr('plate_number') ?>
                    </div>
                </div>

                <div class="form-grid">
                    <div>
                        <label for="u-model">Make / model (optional)</label>
                        <input type="text" id="u-model" name="make_model" value="<?= $uVal('make_model') ?>" placeholder="e.g. Honda TMX 155 sidecar" maxlength="80">
                        <?= $uErr('make_model') ?>
                    </div>
                    <div>
                        <label for="u-color">Color (optional)</label>
                        <input type="text" id="u-color" name="color" value="<?= $uVal('color') ?>" placeholder="e.g. Green" maxlength="30">
                        <?= $uErr('color') ?>
                    </div>
                </div>

                <div class="form-grid">
                    <div>
                        <label for="u-cap">Passenger capacity</label>
                        <input type="number" id="u-cap" name="capacity" value="<?= $uVal('capacity', '3') ?>" min="1" max="6" required>
                        <?= $uErr('capacity') ?>
                    </div>
                    <div>
                        <label for="u-status">Status</label>
                        <select id="u-status" name="status">
                            <?php foreach (UNIT_STATUS_LABEL as $k => $lbl): ?>
                                <option value="<?= e($k) ?>" <?= ($uOld['status'] ?? 'active') === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= $uErr('status') ?>
                    </div>
                </div>

                <label for="u-driver">Assigned driver (optional)</label>
                <select id="u-driver" name="driver_id">
                    <option value="0">Unassigned</option>
                    <?php foreach ($driversList as $d): ?>
                        <option value="<?= (int)$d['id'] ?>" <?= (int)($uOld['driver_id'] ?? 0) === (int)$d['id'] ? 'selected' : '' ?>>
                            <?= e($d['full_name']) ?><?= $d['cur_unit'] ? ' (current: ' . e($d['cur_unit']) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?= $uErr('driver_id') ?>

                <div class="modal-foot">
                    <button type="button" class="btn ghost" data-close>Cancel</button>
                    <button type="submit" class="btn">Save unit</button>
                </div>
            </form>
        </dialog>

        <!-- Add / Edit Terminal -->
        <dialog class="modal small" id="m-fleet-term" <?= $tForm ? 'data-autoopen="1"' : '' ?> aria-labelledby="m-ft-title">
            <form method="post" action="officer_fleet.php" class="modal-body" novalidate>
                <div class="modal-head">
                    <h3 id="m-ft-title"><?= (int)($tOld['id'] ?? 0) > 0 ? 'Edit terminal' : 'Add terminal' ?></h3>
                    <button type="button" class="x" data-close aria-label="Close">&times;</button>
                </div>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_terminal">
                <input type="hidden" name="id" id="ft-id" value="<?= $tVal('id', '0') ?>">

                <?php if (!empty($tErrors['general'])): ?><div class="alert" role="alert"><?= e($tErrors['general']) ?></div><?php endif; ?>

                <label for="ft-name">Terminal name</label>
                <input type="text" id="ft-name" name="name" value="<?= $tVal('name') ?>" placeholder="e.g. Sampaloc Terminal" maxlength="100" required>
                <?= $tErr('name') ?>

                <label for="ft-addr">Address / barangay (optional)</label>
                <input type="text" id="ft-addr" name="address" value="<?= $tVal('address') ?>" placeholder="e.g. Sampaloc I, Dasmariñas City" maxlength="255">
                <?= $tErr('address') ?>

                <label style="margin-bottom:6px">Tap the map to set terminal pin</label>
                <div id="ft-map" class="map short"></div>

                <div class="form-grid">
                    <div>
                        <label for="ft-lat">Latitude</label>
                        <input type="text" inputmode="decimal" id="ft-lat" name="latitude" value="<?= $tVal('latitude', (string)$cfgCenter['center_lat']) ?>" required>
                        <?= $tErr('latitude') ?>
                    </div>
                    <div>
                        <label for="ft-lng">Longitude</label>
                        <input type="text" inputmode="decimal" id="ft-lng" name="longitude" value="<?= $tVal('longitude', (string)$cfgCenter['center_lng']) ?>" required>
                    </div>
                </div>

                <label class="check-inline">
                    <input type="checkbox" id="ft-active" name="is_active" value="1" <?= $tActiveChecked ? 'checked' : '' ?>>
                    <span>Terminal is active and selectable for routes</span>
                </label>

                <div class="modal-foot">
                    <button type="button" class="btn ghost" data-close>Cancel</button>
                    <button type="submit" class="btn">Save terminal</button>
                </div>
            </form>
        </dialog>
<?php dashFooter(['modals.js', 'officer_fleet.js'], [], true);
