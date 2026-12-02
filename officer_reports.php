<?php
require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/layout.php';
require __DIR__ . '/lib/Accounts.php';
$user = requireRole(['officer']);
requireSchemaOrExplain(['passenger_reports' => []], 'Passenger reports', 'officer_reports.php');
$pdo = db();

const R_CATEGORIES = [
    'driver_conduct' => 'Driver behaviour', 'fare_dispute' => 'Fare or overcharging', 'safety' => 'Safety concern',
    'lost_item' => 'Lost item', 'vehicle' => 'Tricycle condition', 'app_problem' => 'Problem with the app', 'other' => 'Something else',
];
const R_STATUS = ['new' => 'New', 'in_review' => 'In review', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'];

function parseYmd(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    return ($d && $d->format('Y-m-d') === $raw) ? $raw : '';
}

function csvSafe(?string $val): string
{
    $s = (string)($val ?? '');
    return ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) ? "'" . $s : $s;
}

if (isPost()) {
    if (!verifyCsrf()) {
        flash('error', 'Your session expired. Please try again.');
        redirect('officer_reports.php');
    }
    $id     = (int)($_POST['report_id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    $note   = cleanText($_POST['officer_note'] ?? '', true);
    if (!isset(R_STATUS[$status])) {
        flash('error', 'Choose a status.');
    } elseif (charLength($note) > 1000) {
        flash('error', 'The note can be up to 1000 characters.');
    } else {
        try {
            $st = $pdo->prepare('UPDATE passenger_reports SET status = ?, officer_note = ?, handled_by = ?, resolved_at = IF(? IN (\'resolved\',\'dismissed\'), NOW(), NULL) WHERE id = ?');
            $st->execute([$status, $note !== '' ? $note : null, $user['id'], $status, $id]);
            $exists = $pdo->prepare('SELECT COUNT(*) FROM passenger_reports WHERE id = ?');
            $exists->execute([$id]);
            $found = (int)$exists->fetchColumn() > 0;
            flash($found ? 'success' : 'error', $found ? 'Report updated.' : 'Report not found.');
        } catch (PDOException $e) {
            error_log('TRODDAC reports: ' . $e->getMessage());
            flash('error', isSchemaError($e) ? SCHEMA_HELP : 'The report could not be updated. Please try again.');
        }
    }
    $backQs = [];
    if (!empty($_POST['back_query'])) {
        parse_str((string)$_POST['back_query'], $rawQs);
        foreach (['status', 'category', 'q', 'driver_id', 'from', 'to'] as $k) {
            if (isset($rawQs[$k]) && is_string($rawQs[$k]) && $rawQs[$k] !== '') {
                $backQs[$k] = $rawQs[$k];
            }
        }
    } elseif (!empty($_POST['back'])) {
        $backQs['status'] = (string)$_POST['back'];
    }
    redirect('officer_reports.php' . ($backQs ? '?' . http_build_query($backQs) : ''));
}

$filter   = (string)($_GET['status'] ?? 'open');
$cat      = (string)($_GET['category'] ?? '');
$q        = Accounts::clean($_GET['q'] ?? '');
$driverId = max(0, (int)($_GET['driver_id'] ?? 0));
$from     = parseYmd((string)($_GET['from'] ?? ''));
$to       = parseYmd((string)($_GET['to'] ?? ''));
$isCsv    = (string)($_GET['export'] ?? '') === 'csv';

if (!in_array($filter, ['open', 'all'], true) && !isset(R_STATUS[$filter])) {
    $filter = 'open';
}

$where = [];
$params = [];
if ($filter === 'open') {
    $where[] = "r.status IN ('new','in_review')";
} elseif (isset(R_STATUS[$filter])) {
    $where[] = 'r.status = ?';
    $params[] = $filter;
}
if (isset(R_CATEGORIES[$cat])) {
    $where[] = 'r.category = ?';
    $params[] = $cat;
}
if ($q !== '') {
    $where[] = "(r.report_code LIKE ? ESCAPE '\\\\' OR r.subject LIKE ? ESCAPE '\\\\' OR r.message LIKE ? ESCAPE '\\\\' OR p.full_name LIKE ? ESCAPE '\\\\' OR du.full_name LIKE ? ESCAPE '\\\\' OR b.booking_code LIKE ? ESCAPE '\\\\' OR tu.body_number LIKE ? ESCAPE '\\\\')";
    $like = '%' . escapeLike($q) . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
}
if ($driverId > 0) {
    $where[] = 'd.id = ?';
    $params[] = $driverId;
}
if ($from !== '') {
    $where[] = 'r.created_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[] = 'r.created_at <= ?';
    $params[] = $to . ' 23:59:59';
}

/* Per-driver non-dismissed report counts for repeat-offender flagging and driver filter options. */
$driverStats = $pdo->query(
    "SELECT d.id AS driver_id, du.full_name AS driver_name, du.username AS driver_username,
            COALESCE(tu.body_number, tu.plate_number) AS unit_no,
            COUNT(*) AS total_reports,
            SUM(r.status IN ('new','in_review')) AS open_reports,
            MAX(r.created_at) AS last_report_at
       FROM passenger_reports r
       JOIN bookings b ON b.id = r.booking_id
       JOIN drivers d ON d.id = b.driver_id
       JOIN users du ON du.id = d.user_id
       LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
      WHERE r.status <> 'dismissed'
      GROUP BY d.id, du.full_name, du.username, unit_no
      ORDER BY total_reports DESC, open_reports DESC, last_report_at DESC"
)->fetchAll();

$driverCounts = [];
$repeatDrivers = [];
foreach ($driverStats as $ds) {
    $did = (int)$ds['driver_id'];
    $cnt = (int)$ds['total_reports'];
    $driverCounts[$did] = $cnt;
    if ($cnt >= 2) {
        $repeatDrivers[] = $ds;
    }
}

$limit = $isCsv ? 2000 : 200;
$st = $pdo->prepare(
    'SELECT r.id, r.report_code, r.category, r.subject, r.message, r.status, r.officer_note, r.created_at, r.resolved_at,
            p.full_name AS passenger_name, p.phone AS passenger_phone, p.email AS passenger_email,
            b.booking_code, b.pickup_label, b.dest_label,
            d.id AS driver_id, du.full_name AS driver_name, du.username AS driver_username,
            COALESCE(tu.body_number, tu.plate_number) AS unit_no,
            hu.full_name AS handled_by_name
       FROM passenger_reports r
       JOIN users p ON p.id = r.passenger_id
       LEFT JOIN bookings b ON b.id = r.booking_id
       LEFT JOIN drivers d ON d.id = b.driver_id
       LEFT JOIN users du ON du.id = d.user_id
       LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
       LEFT JOIN users hu ON hu.id = r.handled_by'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY FIELD(r.status, "new","in_review","resolved","dismissed"), r.created_at DESC LIMIT ' . $limit
);
$st->execute($params);
$reports = $st->fetchAll();

if ($isCsv) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="troddac-reports-' . date('Y-m-d') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Report Code', 'Status', 'Category', 'Subject', 'Message',
        'Passenger', 'Passenger Phone', 'Booking Code', 'Pickup', 'Drop-off',
        'Driver', 'Unit No.', 'Driver Non-Dismissed Reports',
        'Officer Note', 'Handled By', 'Created At', 'Resolved At',
    ]);
    foreach ($reports as $r) {
        $did = (int)($r['driver_id'] ?? 0);
        fputcsv($out, [
            csvSafe((string)$r['report_code']),
            csvSafe((string)(R_STATUS[$r['status']] ?? $r['status'])),
            csvSafe((string)(R_CATEGORIES[$r['category']] ?? $r['category'])),
            csvSafe((string)$r['subject']),
            csvSafe((string)$r['message']),
            csvSafe((string)$r['passenger_name']),
            csvSafe((string)($r['passenger_phone'] ?? '')),
            csvSafe((string)($r['booking_code'] ?? '')),
            csvSafe((string)($r['pickup_label'] ?? '')),
            csvSafe((string)($r['dest_label'] ?? '')),
            csvSafe((string)($r['driver_name'] ?? '')),
            csvSafe((string)($r['unit_no'] ?? '')),
            $did > 0 ? (string)($driverCounts[$did] ?? 0) : '0',
            csvSafe((string)($r['officer_note'] ?? '')),
            csvSafe((string)($r['handled_by_name'] ?? '')),
            csvSafe((string)$r['created_at']),
            csvSafe((string)($r['resolved_at'] ?? '')),
        ]);
    }
    fclose($out);
    exit;
}

$counts = array_fill_keys(array_keys(R_STATUS), 0);
foreach ($pdo->query('SELECT status, COUNT(*) c FROM passenger_reports GROUP BY status') as $c) {
    $counts[$c['status']] = (int)$c['c'];
}

$activeQs = array_filter([
    'status'    => $filter,
    'category'  => $cat,
    'q'         => $q,
    'driver_id' => $driverId > 0 ? (string)$driverId : '',
    'from'      => $from,
    'to'        => $to,
], static fn(string $v): bool => $v !== '');
$csvHref = 'officer_reports.php?' . http_build_query($activeQs + ['export' => 'csv']);
$backQueryStr = http_build_query($activeQs);
$hasCustomFilter = ($filter !== 'open' || $cat !== '' || $q !== '' || $driverId > 0 || $from !== '' || $to !== '');

dashHeader('Passenger reports', 'officer_reports.php');
?>
        <div class="greet">
            <div><h2>Passenger reports</h2><p>Investigate complaints, track repeat-offender drivers, and export filtered reports</p></div>
            <a class="btn ghost" href="<?= e($csvHref) ?>">Export CSV</a>
        </div>

        <div class="row stats">
            <?php foreach (R_STATUS as $k => $label): ?>
                <a class="stat-card glass<?= ($k === 'new' && $counts[$k] > 0) ? ' attn' : '' ?>" style="text-decoration:none;color:inherit" href="officer_reports.php?status=<?= e($k) ?>">
                    <div class="stat-top"><span class="chip"><?= icon('flag') ?></span><?= e($label) ?></div>
                    <div class="stat-body"><b><?= $counts[$k] ?></b></div>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ($repeatDrivers): ?>
            <section class="panel glass" aria-labelledby="watchlist-title">
                <div class="panel-head">
                    <h3 id="watchlist-title">Drivers with repeated reports</h3>
                    <span class="pill expired-badge"><?= count($repeatDrivers) ?> flagged</span>
                </div>
                <div class="watchlist-list">
                    <?php foreach ($repeatDrivers as $rd):
                        $cnt = (int)$rd['total_reports'];
                        $openCnt = (int)$rd['open_reports'];
                    ?>
                        <div class="watchlist-item">
                            <div class="watchlist-who">
                                <b><?= e($rd['driver_name']) ?></b>
                                <?php if ($rd['unit_no']): ?><span class="mono muted">Unit <?= e($rd['unit_no']) ?></span><?php endif; ?>
                                <span class="pill <?= $cnt >= 3 ? 'expired-badge' : 'pending' ?>"><?= $cnt ?> <?= $cnt === 1 ? 'report' : 'reports' ?></span>
                                <?php if ($openCnt > 0): ?><span class="pill assigned"><?= $openCnt ?> open</span><?php endif; ?>
                            </div>
                            <div class="watchlist-links">
                                <a class="small-btn ghost" href="officer_reports.php?<?= e(http_build_query(['status' => 'all', 'driver_id' => (int)$rd['driver_id']])) ?>">View reports</a>
                                <a class="small-btn ghost" href="officer_users.php?<?= e(http_build_query(['q' => (string)$rd['driver_username']])) ?>">Manage driver</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <div class="panel glass">
            <form method="get" action="officer_reports.php" class="filter-bar reports-filter">
                <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search code, subject, passenger, driver or unit" aria-label="Search reports">
                <select name="status" aria-label="Status">
                    <option value="open" <?= $filter === 'open' ? 'selected' : '' ?>>Open (new and in review)</option>
                    <option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>All reports</option>
                    <?php foreach (R_STATUS as $k => $label): ?><option value="<?= e($k) ?>" <?= $filter === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
                <select name="category" aria-label="Category">
                    <option value="">All categories</option>
                    <?php foreach (R_CATEGORIES as $k => $label): ?><option value="<?= e($k) ?>" <?= $cat === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
                <select name="driver_id" aria-label="Filter by driver">
                    <option value="0">All drivers</option>
                    <?php foreach ($driverStats as $ds): $did = (int)$ds['driver_id']; ?>
                        <option value="<?= $did ?>" <?= $driverId === $did ? 'selected' : '' ?>><?= e($ds['driver_name']) ?> (<?= (int)$ds['total_reports'] ?>)</option>
                    <?php endforeach; ?>
                </select>
                <input type="date" name="from" value="<?= e($from) ?>" aria-label="From date" title="From date">
                <input type="date" name="to" value="<?= e($to) ?>" aria-label="To date" title="To date">
                <button class="btn" type="submit">Filter</button>
                <?php if ($hasCustomFilter): ?><a class="btn ghost" href="officer_reports.php">Reset</a><?php endif; ?>
            </form>
        </div>

        <div class="user-grid">
            <?php foreach ($reports as $r):
                $did = (int)($r['driver_id'] ?? 0);
                $drvCount = $did > 0 ? ($driverCounts[$did] ?? 0) : 0;
            ?>
                <article class="item user-card">
                    <div class="head"><span class="mono"><?= e($r['report_code']) ?></span>
                        <span class="pill <?= $r['status'] === 'resolved' ? 'completed' : ($r['status'] === 'in_review' ? 'assigned' : ($r['status'] === 'dismissed' ? 'cancelled' : 'pending')) ?>"><?= e(R_STATUS[$r['status']]) ?></span></div>
                    <div class="route"><b><?= e($r['subject']) ?></b><br><span class="muted"><?= e(R_CATEGORIES[$r['category']] ?? $r['category']) ?> &middot; <?= e(substr($r['created_at'], 0, 16)) ?></span></div>
                    <p class="report-text"><?= nl2br(e($r['message'])) ?></p>
                    <dl class="kv compact">
                        <dt>From</dt><dd><?= e($r['passenger_name']) ?><?= $r['passenger_phone'] ? ' &middot; <a href="tel:' . e($r['passenger_phone']) . '">' . e($r['passenger_phone']) . '</a>' : '' ?></dd>
                        <?php if ($r['booking_code']): ?><dt>Trip</dt><dd><span class="mono"><?= e($r['booking_code']) ?></span> &middot; <?= e($r['pickup_label']) ?> &rarr; <?= e($r['dest_label']) ?></dd><?php endif; ?>
                        <?php if ($r['driver_name']): ?>
                            <dt>Driver</dt>
                            <dd class="dd-flex">
                                <span><?= e($r['driver_name']) ?><?= $r['unit_no'] ? ' (<span class="mono">' . e($r['unit_no']) . '</span>)' : '' ?></span>
                                <?php if ($drvCount >= 2): ?>
                                    <a class="pill <?= $drvCount >= 3 ? 'expired-badge' : 'pending' ?>" href="officer_reports.php?<?= e(http_build_query(['status' => 'all', 'driver_id' => $did])) ?>" style="text-decoration:none"><?= $drvCount ?> reports</a>
                                <?php endif; ?>
                                <?php if ($r['driver_username']): ?>
                                    <a href="officer_users.php?<?= e(http_build_query(['q' => (string)$r['driver_username']])) ?>">Manage</a>
                                <?php endif; ?>
                            </dd>
                        <?php endif; ?>
                        <?php if ($r['officer_note']): ?><dt>Note</dt><dd><?= e($r['officer_note']) ?></dd><?php endif; ?>
                        <?php if ($r['handled_by_name']): ?>
                            <dt>Handled by</dt><dd><?= e($r['handled_by_name']) ?><?= $r['resolved_at'] ? ' &middot; ' . e(substr($r['resolved_at'], 0, 16)) : '' ?></dd>
                        <?php endif; ?>
                    </dl>
                    <div class="actions">
                        <button type="button" class="small-btn" data-report="<?= (int)$r['id'] ?>" data-status="<?= e($r['status']) ?>"
                                data-note="<?= e((string)$r['officer_note']) ?>" data-title="<?= e($r['report_code']) ?>">Update status</button>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if (!$reports): ?><div class="panel glass empty">No reports match this filter.</div><?php endif; ?>

        <dialog class="modal small" id="m-report" aria-labelledby="m-report-title">
            <form method="post" action="officer_reports.php" class="modal-body">
                <div class="modal-head"><h3 id="m-report-title">Update report</h3><button type="button" class="x" data-close aria-label="Close">&times;</button></div>
                <?= csrfField() ?><input type="hidden" name="report_id" id="rp-id" value=""><input type="hidden" name="back" value="<?= e($filter) ?>"><input type="hidden" name="back_query" value="<?= e($backQueryStr) ?>">
                <label for="rp-status">Status</label>
                <select id="rp-status" name="status">
                    <?php foreach (R_STATUS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                </select>
                <label for="rp-note">Reply to the passenger (optional)</label>
                <div class="quick-chips" aria-label="Quick reply templates">
                    <button type="button" class="chip-btn" data-tpl-status="in_review" data-tpl-note="We are reviewing your report and contacting the driver for clarification.">Checking with driver</button>
                    <button type="button" class="chip-btn" data-tpl-status="resolved" data-tpl-note="We spoke with the driver and reminded them to strictly follow the official TRODDAC fare matrix.">Fare reminder issued</button>
                    <button type="button" class="chip-btn" data-tpl-status="resolved" data-tpl-note="The driver has received an official association warning regarding this incident.">Driver warned</button>
                    <button type="button" class="chip-btn" data-tpl-status="dismissed" data-tpl-note="Closed after review: insufficient details to verify the incident.">Cannot verify — closed</button>
                </div>
                <textarea id="rp-note" name="officer_note" rows="4" maxlength="1000" placeholder="e.g. We spoke with the driver and reminded him of the fare matrix."></textarea>
                <div class="modal-foot">
                    <button type="button" class="btn ghost" data-close>Cancel</button>
                    <button type="submit" class="btn">Save</button>
                </div>
            </form>
        </dialog>
        <script>
            document.addEventListener('click', function (e) {
                var tpl = e.target.closest('[data-tpl-note]');
                if (tpl) {
                    var noteEl = document.getElementById('rp-note');
                    var stEl = document.getElementById('rp-status');
                    if (noteEl) noteEl.value = tpl.dataset.tplNote || '';
                    if (stEl && tpl.dataset.tplStatus) stEl.value = tpl.dataset.tplStatus;
                    if (noteEl) noteEl.focus();
                    return;
                }
                var b = e.target.closest('[data-report]');
                if (!b) return;
                document.getElementById('rp-id').value = b.dataset.report;
                document.getElementById('rp-status').value = b.dataset.status;
                document.getElementById('rp-note').value = b.dataset.note || '';
                document.getElementById('m-report-title').textContent = 'Update ' + (b.dataset.title || 'report');
                window.TRD.modal.open(document.getElementById('m-report'));
            });
        </script>
<?php dashFooter(['modals.js']);
