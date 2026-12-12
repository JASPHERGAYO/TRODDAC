<?php
declare(strict_types=1);

require __DIR__ . '/config/auth.php';
require __DIR__ . '/config/api.php';
require __DIR__ . '/config/layout.php';
require __DIR__ . '/lib/Accounts.php';

$user      = requireRole(['operator', 'officer']);
$isOfficer = $user['role'] === 'officer';
$pdo       = db();

const DAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

function validClock(string $t): ?string
{
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $t, $m)) {
        return null;
    }
    return $m[1] . ':' . $m[2] . ':00';
}

function decField(mixed $v): ?float
{
    $t = str_replace([',', ' '], '', trim((string)$v));
    return $t !== '' && is_numeric($t) ? round((float)$t, 2) : null;
}

if (isPost()) {
    if (!$isOfficer) {
        http_response_code(403);
        flash('error', 'Only an Association Officer can add or edit official routes.');
        redirect('operator_assignments.php');
    }
    if (!verifyCsrf()) {
        flash('error', 'Your session expired. Please try again.');
        redirect('operator_assignments.php');
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'save_terminal') {
            $tName = Accounts::clean($_POST['terminal_name'] ?? '');
            $tAddr = Accounts::clean($_POST['terminal_address'] ?? '');
            $tLat  = trim((string)($_POST['terminal_lat'] ?? ''));
            $tLng  = trim((string)($_POST['terminal_lng'] ?? ''));
            $tErr  = [];

            if (charLength($tName) < 3 || charLength($tName) > 100) {
                $tErr['terminal_name'] = 'Enter a terminal name (3 to 100 characters).';
            } else {
                $st = $pdo->prepare('SELECT id FROM terminals WHERE name = ? LIMIT 1');
                $st->execute([$tName]);
                if ($st->fetchColumn() !== false) {
                    $tErr['terminal_name'] = 'A terminal with this name already exists.';
                }
            }
            $latNum = is_numeric($tLat) ? (float)$tLat : null;
            $lngNum = is_numeric($tLng) ? (float)$tLng : null;
            if ($latNum === null || $latNum < -90 || $latNum > 90) {
                $tErr['terminal_lat'] = 'Enter a valid latitude (-90 to 90).';
            }
            if ($lngNum === null || $lngNum < -180 || $lngNum > 180) {
                $tErr['terminal_lng'] = 'Enter a valid longitude (-180 to 180).';
            }
            if (!$tErr && !insideServiceArea($latNum, $lngNum)) {
                $tErr['terminal_lat'] = 'Pick a terminal location inside Dasmariñas City, Cavite.';
            }

            if ($tErr) {
                $_SESSION['terminal_form'] = ['old' => $_POST, 'errors' => $tErr];
            } else {
                $pdo->prepare('INSERT INTO terminals (name, address, latitude, longitude, is_active) VALUES (?,?,?,?,1)')
                    ->execute([$tName, $tAddr !== '' ? $tAddr : null, round($latNum, 7), round($lngNum, 7)]);
                flash('success', 'Terminal "' . $tName . '" added. You can now use it in routes.');
            }
            redirect('operator_assignments.php');
        }

        if ($action === 'delete_route') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare('SELECT code, name FROM routes WHERE id = ?');
            $st->execute([$id]);
            $r = $st->fetch();
            if (!$r) {
                flash('error', 'That route was not found.');
            } else {
                $liveSt = $pdo->prepare("SELECT COUNT(*) FROM route_assignments WHERE route_id = ? AND status = 'active' AND end_datetime > NOW()");
                $liveSt->execute([$id]);
                if ((int)$liveSt->fetchColumn() > 0) {
                    flash('error', 'Route ' . $r['code'] . ' is currently active with a driver on route. Wait until it finishes before deleting.');
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare('DELETE FROM route_assignment_history WHERE assignment_id IN (SELECT id FROM route_assignments WHERE route_id = ?)')->execute([$id]);
                    $pdo->prepare('DELETE FROM route_assignments WHERE route_id = ?')->execute([$id]);
                    $pdo->prepare('DELETE FROM routes WHERE id = ?')->execute([$id]);
                    $pdo->commit();
                    flash('success', 'Deleted route ' . $r['code'] . ' (' . $r['name'] . ').');
                }
            }
            redirect('operator_assignments.php');
        }

        if ($action === 'save_driver_schedule') {
            $drvId      = (int)($_POST['driver_id'] ?? 0);
            $restricted = !empty($_POST['restrict_schedule']);
            $dStart     = validClock(trim((string)($_POST['sched_start'] ?? '')));
            $dEnd       = validClock(trim((string)($_POST['sched_end'] ?? '')));
            $dDays      = array_values(array_unique(array_filter(
                array_map('intval', (array)($_POST['sched_days'] ?? [])),
                static fn(int $d): bool => $d >= 1 && $d <= 7
            )));
            sort($dDays);

            $dSt = $pdo->prepare('SELECT d.id, u.full_name FROM drivers d JOIN users u ON u.id = d.user_id WHERE d.id = ? AND d.is_active = 1');
            $dSt->execute([$drvId]);
            $drvRow = $dSt->fetch();

            $sErr = [];
            if (!$drvRow) {
                $sErr['general'] = 'That driver was not found or is inactive.';
            } elseif ($restricted) {
                if (!$dDays) {
                    $sErr['sched_days'] = 'Select at least one working day, or uncheck to allow any time.';
                }
                if ($dStart === null || $dEnd === null || $dStart >= $dEnd) {
                    $sErr['sched_start'] = 'End time must be later than start time.';
                }
            }

            if ($sErr) {
                $_SESSION['sched_form'] = ['old' => $_POST, 'errors' => $sErr];
            } else {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM driver_schedules WHERE driver_id = ?')->execute([$drvId]);
                if ($restricted) {
                    $insDs = $pdo->prepare('INSERT INTO driver_schedules (driver_id, day_of_week, start_time, end_time, is_active) VALUES (?,?,?,?,1)');
                    foreach ($dDays as $dayNum) {
                        $insDs->execute([$drvId, $dayNum, $dStart, $dEnd]);
                    }
                }
                $pdo->commit();
                flash('success', 'Updated availability schedule for ' . $drvRow['full_name'] . ($restricted ? '.' : ' (any time).'));
            }
            redirect('operator_assignments.php');
        }

        if ($action === 'save_route') {
            $id           = (int)($_POST['id'] ?? 0);
            $code         = strtoupper(preg_replace('/\s+/', '', Accounts::clean($_POST['code'] ?? '')));
            $name         = Accounts::clean($_POST['name'] ?? '');
            $origId       = (int)($_POST['origin_terminal_id'] ?? 0);
            $destId       = (int)($_POST['destination_terminal_id'] ?? 0);
            $origLat      = numberOrNull($_POST['origin_lat'] ?? null);
            $origLng      = numberOrNull($_POST['origin_lng'] ?? null);
            $origLabel    = Accounts::clean($_POST['origin_label'] ?? '');
            $destLat      = numberOrNull($_POST['dest_lat'] ?? null);
            $destLng      = numberOrNull($_POST['dest_lng'] ?? null);
            $destLabel    = Accounts::clean($_POST['dest_label'] ?? '');
            $km           = decField($_POST['distance_km'] ?? '');
            $dur          = filter_var(trim((string)($_POST['est_duration_min'] ?? '')), FILTER_VALIDATE_INT);
            $reqDrv       = filter_var(trim((string)($_POST['drivers_required'] ?? '1')), FILTER_VALIDATE_INT);
            $autoOn       = !empty($_POST['auto_assign_enabled']) ? 1 : 0;
            $maxDay       = filter_var(trim((string)($_POST['max_assignments_per_driver_day'] ?? '2')), FILTER_VALIDATE_INT);
            $minRest      = filter_var(trim((string)($_POST['min_rest_minutes'] ?? '30')), FILTER_VALIDATE_INT);
            $leadMin      = filter_var(trim((string)($_POST['assignment_lead_minutes'] ?? '60')), FILTER_VALIDATE_INT);
            $dispatchMode = in_array((string)($_POST['dispatch_mode'] ?? 'smart_proximity'), ['smart_proximity', 'fair_rotation'], true)
                            ? (string)$_POST['dispatch_mode'] : 'smart_proximity';
            $start1       = validClock(trim((string)($_POST['start_time'] ?? '')));
            $end1         = validClock(trim((string)($_POST['end_time'] ?? '')));
            $s2Raw        = trim((string)($_POST['start_time_2'] ?? ''));
            $e2Raw        = trim((string)($_POST['end_time_2'] ?? ''));
            $start2       = $s2Raw !== '' ? validClock($s2Raw) : null;
            $end2         = $e2Raw !== '' ? validClock($e2Raw) : null;

            $daysIn = array_values(array_unique(array_filter(
                array_map('intval', (array)($_POST['days'] ?? [])),
                static fn(int $d): bool => $d >= 1 && $d <= 7
            )));
            sort($daysIn);

            $driverIds = array_values(array_unique(array_filter(
                array_map('intval', (array)($_POST['driver_ids'] ?? [])),
                static fn(int $d): bool => $d > 0
            )));

            // Validate optional via-waypoints (JSON array of [lat, lng], up to 8 inside service area).
            $cleanWaypoints = [];
            $rawWpJson      = trim((string)($_POST['waypoints_json'] ?? ''));
            if ($rawWpJson !== '' && $rawWpJson !== '[]') {
                $decodedWps = json_decode($rawWpJson, true);
                if (is_array($decodedWps)) {
                    foreach (array_slice($decodedWps, 0, 8) as $wp) {
                        if (!is_array($wp) || count($wp) < 2) {
                            continue;
                        }
                        $wLat = numberOrNull($wp[0]);
                        $wLng = numberOrNull($wp[1]);
                        if (validLatLng($wLat, $wLng) && insideServiceArea($wLat, $wLng)) {
                            $cleanWaypoints[] = [round($wLat, 6), round($wLng, 6)];
                        }
                    }
                }
            }

            $errors = [];
            if ($id > 0) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM routes WHERE id = ?');
                $st->execute([$id]);
                if ((int)$st->fetchColumn() === 0) {
                    $errors['general'] = 'That route no longer exists.';
                }
            }
            if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{0,19}$/', $code)) {
                $errors['code'] = 'Enter a short route code (1 to 20 letters/numbers, e.g. R3).';
            } else {
                $st = $pdo->prepare('SELECT id FROM routes WHERE code = ? AND id <> ? LIMIT 1');
                $st->execute([$code, $id]);
                if ($st->fetchColumn() !== false) {
                    $errors['code'] = 'Route code "' . $code . '" is already in use.';
                }
            }
            if (charLength($name) < 3 || charLength($name) > 120) {
                $errors['name'] = 'Enter a route name (3 to 120 characters, e.g. Salawag - Burol).';
            }

            $fetchTerm = static function (int $tid) use ($pdo): ?array {
                if ($tid <= 0) return null;
                $s = $pdo->prepare('SELECT id, name, latitude, longitude FROM terminals WHERE id = ? AND is_active = 1');
                $s->execute([$tid]);
                return $s->fetch() ?: null;
            };
            $origTerm = $fetchTerm($origId);
            $destTerm = $fetchTerm($destId);
            $origCustom = !$origTerm && validLatLng($origLat, $origLng) && insideServiceArea($origLat, $origLng);
            $destCustom = !$destTerm && validLatLng($destLat, $destLng) && insideServiceArea($destLat, $destLng);

            if (!$origTerm && !$origCustom) {
                $errors['origin_terminal_id'] = 'Tap the map to set the starting location (A) or choose a terminal.';
            }
            if (!$destTerm && !$destCustom) {
                $errors['destination_terminal_id'] = 'Tap the map to set the destination (B) or choose a terminal.';
            } elseif ($origTerm && $destTerm && $origId === $destId) {
                $errors['destination_terminal_id'] = 'Destination terminal must be different from the origin terminal.';
            } else {
                $oLatChk = $origTerm ? (float)$origTerm['latitude'] : (float)$origLat;
                $oLngChk = $origTerm ? (float)$origTerm['longitude'] : (float)$origLng;
                $dLatChk = $destTerm ? (float)$destTerm['latitude'] : (float)$destLat;
                $dLngChk = $destTerm ? (float)$destTerm['longitude'] : (float)$destLng;
                if (($origTerm || $origCustom) && ($destTerm || $destCustom) && haversineKm($oLatChk, $oLngChk, $dLatChk, $dLngChk) < 0.05) {
                    $errors['destination_terminal_id'] = 'Destination must be farther from the starting location.';
                }
            }

            if ($km === null || $km <= 0 || $km > 999.99) {
                $errors['distance_km'] = 'Enter a distance between 0.10 and 999.99 km.';
            }
            if ($dur === false || $dur < 1 || $dur > 600) {
                $errors['est_duration_min'] = 'Enter estimated duration in minutes (1 to 600).';
            }
            if ($reqDrv === false || $reqDrv < 1 || $reqDrv > 20) {
                $errors['drivers_required'] = 'Enter how many drivers each slot needs (1 to 20).';
            }
            if ($maxDay === false || $maxDay < 1 || $maxDay > 20) {
                $errors['max_assignments_per_driver_day'] = 'Enter daily limit per driver (1 to 20).';
            }
            if ($minRest === false || $minRest < 0 || $minRest > 480) {
                $errors['min_rest_minutes'] = 'Enter minimum rest in minutes (0 to 480).';
            }
            if ($leadMin === false || $leadMin < 5 || $leadMin > 720) {
                $errors['assignment_lead_minutes'] = 'Enter assignment lead time in minutes (5 to 720).';
            }
            if (!$daysIn) {
                $errors['days'] = 'Select at least one operating day.';
            }
            if ($start1 === null || $end1 === null || $start1 >= $end1) {
                $errors['start_time'] = 'Shift 1 end time must be later than start time.';
            }
            if ($s2Raw !== '' || $e2Raw !== '') {
                if ($start2 === null || $end2 === null || $start2 >= $end2) {
                    $errors['start_time_2'] = 'Shift 2 needs both start and end times (end after start), or leave both blank.';
                } elseif ($start1 !== null && $start2 === $start1) {
                    $errors['start_time_2'] = 'Shift 2 must start at a different time than Shift 1.';
                }
            }
            if (!$driverIds) {
                $errors['driver_ids'] = 'Select at least one eligible driver for this route.';
            } else {
                $inPh = implode(',', array_fill(0, count($driverIds), '?'));
                $st = $pdo->prepare("SELECT id FROM drivers WHERE id IN ($inPh) AND is_active = 1");
                $st->execute($driverIds);
                $validFound = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                $driverIds  = array_values(array_intersect($driverIds, $validFound));
                if (!$driverIds) {
                    $errors['driver_ids'] = 'Select at least one active driver.';
                }
            }

            if ($errors) {
                $_SESSION['route_form'] = ['old' => $_POST, 'errors' => $errors];
                redirect('operator_assignments.php');
            }

            // Compute road geometry across origin -> optional waypoints -> destination.
            $oLatFinal = $origTerm ? (float)$origTerm['latitude'] : round((float)$origLat, 7);
            $oLngFinal = $origTerm ? (float)$origTerm['longitude'] : round((float)$origLng, 7);
            $dLatFinal = $destTerm ? (float)$destTerm['latitude'] : round((float)$destLat, 7);
            $dLngFinal = $destTerm ? (float)$destTerm['longitude'] : round((float)$destLng, 7);

            $routePts = array_merge(
                [[$oLatFinal, $oLngFinal]],
                $cleanWaypoints,
                [[$dLatFinal, $dLngFinal]]
            );
            $computed  = fetchMultiPointRoute($routePts);
            $pathJson  = json_encode($computed['geometry']);
            $wpJson    = $cleanWaypoints ? json_encode($cleanWaypoints) : null;
            $hasWps    = schemaHas('routes', 'waypoints_json');
            $hasMode   = schemaHas('rotation_settings', 'dispatch_mode');

            $createPointTerminal = static function (string $label, string $fallback, float $lat, float $lng) use ($pdo): int {
                $baseName = trim($label) !== '' ? textCut(trim($label), 85) : $fallback;
                $cand     = $baseName;
                $checkSt  = $pdo->prepare('SELECT id FROM terminals WHERE name = ? LIMIT 1');
                for ($n = 2; $n <= 50; $n++) {
                    $checkSt->execute([$cand]);
                    if ($checkSt->fetchColumn() === false) {
                        break;
                    }
                    $cand = textCut($baseName, 80) . ' (' . $n . ')';
                }
                $pdo->prepare('INSERT INTO terminals (name, address, latitude, longitude, is_active) VALUES (?,?,?,?,1)')
                    ->execute([$cand, $label !== '' ? textCut($label, 255) : null, round($lat, 7), round($lng, 7)]);
                return (int)$pdo->lastInsertId();
            };

            $pdo->beginTransaction();
            if (!$origTerm) {
                $origId = $createPointTerminal($origLabel, $code . ' Start', $oLatFinal, $oLngFinal);
            }
            if (!$destTerm) {
                $destId = $createPointTerminal($destLabel, $code . ' Destination', $dLatFinal, $dLngFinal);
            }
            if ($id > 0) {
                if ($hasWps) {
                    $pdo->prepare('UPDATE routes SET code = ?, name = ?, origin_terminal_id = ?, destination_terminal_id = ?, distance_km = ?, est_duration_min = ?, path_json = ?, waypoints_json = ? WHERE id = ?')
                        ->execute([$code, $name, $origId, $destId, $km, $dur, $pathJson, $wpJson, $id]);
                } else {
                    $pdo->prepare('UPDATE routes SET code = ?, name = ?, origin_terminal_id = ?, destination_terminal_id = ?, distance_km = ?, est_duration_min = ?, path_json = ? WHERE id = ?')
                        ->execute([$code, $name, $origId, $destId, $km, $dur, $pathJson, $id]);
                }
                $routeId = $id;
            } else {
                if ($hasWps) {
                    $pdo->prepare('INSERT INTO routes (code, name, origin_terminal_id, destination_terminal_id, distance_km, est_duration_min, path_json, waypoints_json, is_active, created_by)
                                   VALUES (?,?,?,?,?,?,?,?,1,?)')
                        ->execute([$code, $name, $origId, $destId, $km, $dur, $pathJson, $wpJson, $user['id']]);
                } else {
                    $pdo->prepare('INSERT INTO routes (code, name, origin_terminal_id, destination_terminal_id, distance_km, est_duration_min, path_json, is_active, created_by)
                                   VALUES (?,?,?,?,?,?,?,1,?)')
                        ->execute([$code, $name, $origId, $destId, $km, $dur, $pathJson, $user['id']]);
                }
                $routeId = (int)$pdo->lastInsertId();
                $pdo->prepare('INSERT INTO rotation_pointers (route_id) VALUES (?)')->execute([$routeId]);
            }

            if ($hasMode) {
                $pdo->prepare('INSERT INTO rotation_settings (route_id, auto_assign_enabled, dispatch_mode, max_assignments_per_driver_day, min_rest_minutes, assignment_lead_minutes, updated_by)
                               VALUES (?,?,?,?,?,?,?)
                               ON DUPLICATE KEY UPDATE
                                   auto_assign_enabled = VALUES(auto_assign_enabled),
                                   dispatch_mode = VALUES(dispatch_mode),
                                   max_assignments_per_driver_day = VALUES(max_assignments_per_driver_day),
                                   min_rest_minutes = VALUES(min_rest_minutes),
                                   assignment_lead_minutes = VALUES(assignment_lead_minutes),
                                   updated_by = VALUES(updated_by)')
                    ->execute([$routeId, $autoOn, $dispatchMode, $maxDay, $minRest, $leadMin, $user['id']]);
            } else {
                $pdo->prepare('INSERT INTO rotation_settings (route_id, auto_assign_enabled, max_assignments_per_driver_day, min_rest_minutes, assignment_lead_minutes, updated_by)
                               VALUES (?,?,?,?,?,?)
                               ON DUPLICATE KEY UPDATE
                                   auto_assign_enabled = VALUES(auto_assign_enabled),
                                   max_assignments_per_driver_day = VALUES(max_assignments_per_driver_day),
                                   min_rest_minutes = VALUES(min_rest_minutes),
                                   assignment_lead_minutes = VALUES(assignment_lead_minutes),
                                   updated_by = VALUES(updated_by)')
                    ->execute([$routeId, $autoOn, $maxDay, $minRest, $leadMin, $user['id']]);
            }

            // Refresh schedules for this route (existing assignments keep their history via ON DELETE SET NULL).
            $pdo->prepare('DELETE FROM route_schedules WHERE route_id = ?')->execute([$routeId]);
            $insSch = $pdo->prepare('INSERT INTO route_schedules (route_id, day_of_week, start_time, end_time, drivers_required, is_active) VALUES (?,?,?,?,?,1)');
            foreach ($daysIn as $d) {
                $insSch->execute([$routeId, $d, $start1, $end1, $reqDrv]);
                if ($start2 !== null && $end2 !== null) {
                    $insSch->execute([$routeId, $d, $start2, $end2, $reqDrv]);
                }
            }

            // Sync driver eligibility & exact queue order collision-free while preserving rotation stats.
            $existingSt = $pdo->prepare('SELECT driver_id FROM driver_route_eligibility WHERE route_id = ?');
            $existingSt->execute([$routeId]);
            $existingMap = array_fill_keys(array_map('intval', $existingSt->fetchAll(PDO::FETCH_COLUMN)), true);

            $pdo->prepare('UPDATE driver_route_eligibility SET queue_position = queue_position + 10000 WHERE route_id = ?')->execute([$routeId]);
            $pdo->prepare('UPDATE driver_route_eligibility SET is_eligible = 0 WHERE route_id = ?')->execute([$routeId]);
            $enEl  = $pdo->prepare('UPDATE driver_route_eligibility SET is_eligible = 1, queue_position = ? WHERE route_id = ? AND driver_id = ?');
            $insEl = $pdo->prepare('INSERT INTO driver_route_eligibility (driver_id, route_id, is_eligible, queue_position) VALUES (?,?,1,?)');
            $pos   = 0;
            foreach ($driverIds as $did) {
                $pos++;
                if (isset($existingMap[$did])) {
                    $enEl->execute([$pos, $routeId, $did]);
                } else {
                    $insEl->execute([$did, $routeId, $pos]);
                }
            }
            $offEl = $pdo->prepare('UPDATE driver_route_eligibility SET queue_position = ? WHERE route_id = ? AND driver_id = ?');
            foreach (array_keys($existingMap) as $oldDid) {
                if (!in_array($oldDid, $driverIds, true)) {
                    $pos++;
                    $offEl->execute([$pos, $routeId, $oldDid]);
                }
            }

            $pdo->commit();
            flash('success', ($id > 0 ? 'Updated route ' : 'Added route ') . $code . ' (' . $name . ') with ' . count($driverIds) . ' eligible driver(s).');
            redirect('operator_assignments.php');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('TRODDAC routes: ' . $e->getMessage());
        flash('error', isSchemaError($e) ? SCHEMA_HELP : 'Could not save the route. Please check your inputs and try again.');
        redirect('operator_assignments.php');
    }
}

// ---- Fetch routes, terminals, schedules, and drivers for display & modal
$terminals = $pdo->query('SELECT id, name, address, latitude, longitude FROM terminals WHERE is_active = 1 ORDER BY name')->fetchAll();

$allDrivers = $pdo->query("SELECT d.id, u.full_name, COALESCE(tu.plate_number, tu.body_number) AS unit_label
                             FROM drivers d
                             JOIN users u ON u.id = d.user_id
                             LEFT JOIN tricycle_units tu ON tu.id = d.default_unit_id
                            WHERE d.is_active = 1 AND u.is_active = 1
                            ORDER BY d.id")->fetchAll();

$driverSchedRows = [];
foreach ($pdo->query('SELECT driver_id, day_of_week, start_time, end_time FROM driver_schedules WHERE is_active = 1 ORDER BY driver_id, day_of_week, start_time') as $ds) {
    $driverSchedRows[(int)$ds['driver_id']][] = $ds;
}

$hasWps  = schemaHas('routes', 'waypoints_json');
$hasMode = schemaHas('rotation_settings', 'dispatch_mode');
$wpSel   = $hasWps ? 'r.waypoints_json,' : 'NULL AS waypoints_json,';
$modeSel = $hasMode ? "COALESCE(rs.dispatch_mode, 'fair_rotation')" : "'fair_rotation'";

$routes = $pdo->query("SELECT r.id, r.code, r.name, r.origin_terminal_id, r.destination_terminal_id,
                              r.distance_km, r.est_duration_min, r.is_active, $wpSel
                              $modeSel AS dispatch_mode,
                              COALESCE(rs.auto_assign_enabled, 1) AS auto_assign_enabled,
                              COALESCE(rs.max_assignments_per_driver_day, 2) AS max_assignments_per_driver_day,
                              COALESCE(rs.min_rest_minutes, 30) AS min_rest_minutes,
                              COALESCE(rs.assignment_lead_minutes, 60) AS assignment_lead_minutes,
                              ot.name AS origin_name, dt.name AS dest_name
                         FROM routes r
                         JOIN terminals ot ON ot.id = r.origin_terminal_id
                         JOIN terminals dt ON dt.id = r.destination_terminal_id
                         LEFT JOIN rotation_settings rs ON rs.route_id = r.id
                        ORDER BY r.is_active DESC, r.code ASC")->fetchAll();

$schedByRoute = [];
foreach ($pdo->query('SELECT route_id, day_of_week, start_time, end_time, drivers_required FROM route_schedules WHERE is_active = 1 ORDER BY day_of_week, start_time') as $s) {
    $schedByRoute[(int)$s['route_id']][] = $s;
}

$eligByRoute = [];
foreach ($pdo->query("SELECT e.route_id, e.driver_id, e.queue_position, u.full_name
                        FROM driver_route_eligibility e
                        JOIN drivers d ON d.id = e.driver_id
                        JOIN users u ON u.id = d.user_id
                       WHERE e.is_eligible = 1 AND d.is_active = 1 AND u.is_active = 1
                       ORDER BY e.route_id, e.queue_position") as $el) {
    $eligByRoute[(int)$el['route_id']][] = $el;
}

/** Formats an array of day numbers (1..7) into a compact label. */
function formatDaysLabel(array $dayKeys): string
{
    sort($dayKeys);
    return $dayKeys === [1,2,3,4,5,6] ? 'Mon-Sat'
         : ($dayKeys === [1,2,3,4,5,6,7] ? 'Daily'
         : ($dayKeys === [1,2,3,4,5] ? 'Mon-Fri'
         : implode(', ', array_map(static fn(int $d) => DAY_NAMES[$d], $dayKeys))));
}

/** Summarizes a route's active schedule rows for display and for the edit modal. */
function summarizeSchedule(array $rows): array
{
    if (!$rows) {
        return ['label' => 'No active schedule', 'days' => [1,2,3,4,5,6], 's1' => '06:00', 'e1' => '10:00', 's2' => '', 'e2' => '', 'req' => 1];
    }
    $days = [];
    $windows = [];
    $req = 1;
    foreach ($rows as $r) {
        $days[(int)$r['day_of_week']] = true;
        $w = substr((string)$r['start_time'], 0, 5) . '-' . substr((string)$r['end_time'], 0, 5);
        $windows[$w] = [substr((string)$r['start_time'], 0, 5), substr((string)$r['end_time'], 0, 5)];
        $req = (int)$r['drivers_required'];
    }
    $dayKeys = array_keys($days);
    sort($dayKeys);
    $winKeys = array_values($windows);
    return [
        'label' => formatDaysLabel($dayKeys) . ' · ' . implode(', ', array_keys($windows)) . ' (' . $req . ' driver' . ($req === 1 ? '' : 's') . '/slot)',
        'days'  => $dayKeys,
        's1'    => $winKeys[0][0] ?? '06:00',
        'e1'    => $winKeys[0][1] ?? '10:00',
        's2'    => $winKeys[1][0] ?? '',
        'e2'    => $winKeys[1][1] ?? '',
        'req'   => $req,
    ];
}

/** Summarizes a driver's weekly availability windows. */
function summarizeDriverSchedule(array $rows): array
{
    if (!$rows) {
        return ['restricted' => false, 'label' => 'Any time (unrestricted)', 'days' => [1,2,3,4,5,6], 'start' => '05:00', 'end' => '21:00'];
    }
    $days = [];
    $start = substr((string)$rows[0]['start_time'], 0, 5);
    $end   = substr((string)$rows[0]['end_time'], 0, 5);
    foreach ($rows as $r) {
        $days[(int)$r['day_of_week']] = true;
    }
    $dayKeys = array_keys($days);
    sort($dayKeys);
    return [
        'restricted' => true,
        'label'      => formatDaysLabel($dayKeys) . ' · ' . $start . '–' . $end,
        'days'       => $dayKeys,
        'start'      => $start,
        'end'        => $end,
    ];
}

$rForm   = $_SESSION['route_form'] ?? null; unset($_SESSION['route_form']);
$rOld    = $rForm['old'] ?? [];
$rErrors = $rForm['errors'] ?? [];
$rVal    = static fn(string $k, string $d = '') => e((string)($rOld[$k] ?? $d));
$rErr    = static fn(string $k) => isset($rErrors[$k]) ? '<small class="field-error" role="alert">' . e($rErrors[$k]) . '</small>' : '';

$tForm   = $_SESSION['terminal_form'] ?? null; unset($_SESSION['terminal_form']);
$tOld    = $tForm['old'] ?? [];
$tErrors = $tForm['errors'] ?? [];
$tVal    = static fn(string $k, string $d = '') => e((string)($tOld[$k] ?? $d));
$tErr    = static fn(string $k) => isset($tErrors[$k]) ? '<small class="field-error" role="alert">' . e($tErrors[$k]) . '</small>' : '';

$sForm   = $_SESSION['sched_form'] ?? null; unset($_SESSION['sched_form']);
$sOld    = $sForm['old'] ?? [];
$sErrors = $sForm['errors'] ?? [];
$sVal    = static fn(string $k, string $d = '') => e((string)($sOld[$k] ?? $d));
$sErr    = static fn(string $k) => isset($sErrors[$k]) ? '<small class="field-error" role="alert">' . e($sErrors[$k]) . '</small>' : '';
$sDays   = isset($sOld['sched_days']) ? array_map('intval', (array)$sOld['sched_days']) : [1, 2, 3, 4, 5, 6];

$defaultDays    = isset($rOld['days']) ? array_map('intval', (array)$rOld['days']) : [1, 2, 3, 4, 5, 6];
$defaultDrivers = isset($rOld['driver_ids'])
    ? array_map('intval', (array)$rOld['driver_ids'])
    : array_map(static fn(array $d) => (int)$d['id'], $allDrivers);
$defaultMode    = (string)($rOld['dispatch_mode'] ?? 'smart_proximity');
$defaultAutoOn  = $rForm ? !empty($rOld['auto_assign_enabled']) : true;

$cfgCenter = appConfig()['service_area'];
$termCoordsBoot = array_map(static fn(array $t): array => [
    'id'   => (int)$t['id'],
    'name' => $t['name'],
    'lat'  => (float)$t['latitude'],
    'lng'  => (float)$t['longitude'],
], $terminals);

dashHeader('Official routes', 'operator_assignments.php', ['maps' => true]);
?>
        <div class="greet">
            <div>
                <h2>Official route assignments</h2>
                <p><?= $isOfficer ? 'Design routes on the map, tune rotation rules, reorder driver queues and manage driver schedules.' : 'Live map of official routes, online drivers and fair rotation assignments. This view is read-only.' ?></p>
            </div>
        </div>

        <?php if ($isOfficer): ?>
            <div class="panel glass cta-panel">
                <div class="cta-lead">
                    <span class="cta-ico"><?= icon('map') ?></span>
                    <div>
                        <b>Add an official route for drivers</b>
                        <p class="hint">Auto-calculate road paths between terminals, steer via barangay roads, and configure smart dispatch rules.</p>
                    </div>
                </div>
                <div class="cta-actions">
                    <button type="button" class="btn" id="new-route">+ Add route</button>
                    <button type="button" class="btn ghost-light" data-open="m-terminal">+ New terminal</button>
                </div>
            </div>
        <?php endif; ?>

        <div class="row stats">
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('map') ?></span>On route now</div><div class="stat-body"><b id="s-active">0</b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('clock') ?></span>Upcoming</div><div class="stat-body"><b id="s-upcoming">0</b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('car') ?></span>Completed today</div><div class="stat-body"><b id="s-done">0</b></div></div>
            <div class="stat-card glass"><div class="stat-top"><span class="chip"><?= icon('users') ?></span>Missed today</div><div class="stat-body"><b id="s-missed">0</b></div></div>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Live route network</h3>
                <div class="map-legend">
                    <span class="legend-chip"><i style="background:#0b6b23"></i>Active route</span>
                    <span class="legend-chip"><i style="background:#d97706"></i>On route now</span>
                    <span class="legend-chip"><i style="background:#9aa6b2"></i>Disabled</span>
                    <span class="legend-chip"><i style="background:#1d4ed8"></i>Online driver</span>
                </div>
            </div>
            <div id="coverage-alerts" class="coverage-alerts" hidden></div>
            <div id="network-map" class="map"></div>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Configured routes (<?= count($routes) ?>)</h3>
                <?php if ($isOfficer): ?>
                    <button type="button" class="small-btn ghost" id="new-route-inline">+ Add route</button>
                <?php endif; ?>
            </div>
            <?php if ($routes): ?>
                <div class="user-grid">
                    <?php foreach ($routes as $rt):
                        $rid    = (int)$rt['id'];
                        $active = (int)$rt['is_active'] === 1;
                        $autoOn = (int)$rt['auto_assign_enabled'] === 1;
                        $sched  = summarizeSchedule($schedByRoute[$rid] ?? []);
                        $elig   = $eligByRoute[$rid] ?? [];
                        $dIds   = array_map(static fn(array $x) => (int)$x['driver_id'], $elig);
                        $dNames = array_map(static fn(array $x) => $x['full_name'], $elig);
                        $wps    = json_decode((string)($rt['waypoints_json'] ?? ''), true);
                        $wps    = is_array($wps) ? $wps : [];
                        $isSmartMode = ($rt['dispatch_mode'] ?? 'fair_rotation') === 'smart_proximity';
                        $editJson = e((string)json_encode([
                            'id'                             => $rid,
                            'code'                           => $rt['code'],
                            'name'                           => $rt['name'],
                            'origin_terminal_id'             => (int)$rt['origin_terminal_id'],
                            'destination_terminal_id'        => (int)$rt['destination_terminal_id'],
                            'distance_km'                    => $rt['distance_km'],
                            'est_duration_min'               => (int)$rt['est_duration_min'],
                            'dispatch_mode'                  => $rt['dispatch_mode'] ?? 'fair_rotation',
                            'auto_assign_enabled'            => $autoOn ? 1 : 0,
                            'max_assignments_per_driver_day' => (int)$rt['max_assignments_per_driver_day'],
                            'min_rest_minutes'               => (int)$rt['min_rest_minutes'],
                            'assignment_lead_minutes'        => (int)$rt['assignment_lead_minutes'],
                            'waypoints'                      => $wps,
                            'days'                           => $sched['days'],
                            'start_time'                     => $sched['s1'],
                            'end_time'                       => $sched['e1'],
                            'start_time_2'                   => $sched['s2'],
                            'end_time_2'                     => $sched['e2'],
                            'drivers_required'               => $sched['req'],
                            'driver_ids'                     => $dIds,
                        ], JSON_HEX_TAG | JSON_HEX_AMP));
                    ?>
                        <article class="item user-card<?= $active ? '' : ' route-disabled' ?>">
                            <div class="head">
                                <b><span class="mono"><?= e($rt['code']) ?></span> &middot; <?= e($rt['name']) ?></b>
                                <div style="display:flex;gap:6px;flex-wrap:wrap">
                                    <span class="pill <?= $isSmartMode ? 'assigned' : 'off' ?>"><?= $isSmartMode ? 'Smart' : 'Fair rotation' ?></span>
                                    <?php if (!$autoOn): ?><span class="pill pending">Auto-assign off</span><?php endif; ?>
                                    <span class="pill <?= $active ? 'completed' : 'off' ?>"><?= $active ? 'Active' : 'Disabled' ?></span>
                                </div>
                            </div>
                            <div class="route"><?= routeStops((string)$rt['origin_name'], (string)$rt['dest_name']) ?></div>
                            <dl class="kv compact">
                                <dt>Trip</dt><dd><?= e($rt['distance_km']) ?> km &middot; ~<?= (int)$rt['est_duration_min'] ?> min<?= $wps ? ' &middot; ' . count($wps) . ' via point' . (count($wps) === 1 ? '' : 's') : '' ?></dd>
                                <dt>Schedule</dt><dd><?= e($sched['label']) ?></dd>
                                <dt>Rules</dt><dd>Max <?= (int)$rt['max_assignments_per_driver_day'] ?>/day &middot; <?= (int)$rt['min_rest_minutes'] ?>m rest &middot; <?= (int)$rt['assignment_lead_minutes'] ?>m lead</dd>
                                <dt>Queue (<?= count($elig) ?>)</dt>
                                <dd><?= $dNames ? e(implode(' → ', $dNames)) : '<span class="muted">None assigned</span>' ?></dd>
                            </dl>
                            <div class="actions">
                                <button type="button" class="small-btn ghost" data-route-focus="<?= $rid ?>">Show on map</button>
                                <?php if ($isOfficer): ?>
                                    <button type="button" class="small-btn ghost" data-route-edit="<?= $editJson ?>">Edit route &amp; queue</button>
                                    <form method="post" action="operator_assignments.php" class="inline-form" data-confirm-delete="Delete route <?= e($rt['code']) ?> (<?= e($rt['name']) ?>)? This removes its schedule and rotation queue.">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_route">
                                        <input type="hidden" name="id" value="<?= $rid ?>">
                                        <button type="submit" class="small-btn danger">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty">No official routes yet.<?= $isOfficer ? ' Press "+ Add route" above to create the first one.' : '' ?></div>
            <?php endif; ?>
        </div>

        <div class="panel glass">
            <div class="panel-head">
                <h3>Driver availability schedules (<?= count($allDrivers) ?>)</h3>
                <span class="hint" style="margin:0">Unrestricted drivers can be assigned to any slot.</span>
            </div>
            <?php if ($allDrivers): ?>
                <div class="user-grid">
                    <?php foreach ($allDrivers as $drv):
                        $did = (int)$drv['id'];
                        $ds  = summarizeDriverSchedule($driverSchedRows[$did] ?? []);
                        $dsJson = e((string)json_encode([
                            'id'         => $did,
                            'name'       => $drv['full_name'],
                            'restricted' => $ds['restricted'],
                            'days'       => $ds['days'],
                            'start'      => $ds['start'],
                            'end'        => $ds['end'],
                        ], JSON_HEX_TAG | JSON_HEX_AMP));
                    ?>
                        <article class="item user-card">
                            <div class="head">
                                <b><?= e($drv['full_name']) ?></b>
                                <span class="pill <?= $ds['restricted'] ? 'assigned' : 'completed' ?>"><?= $ds['restricted'] ? 'Scheduled' : 'Any time' ?></span>
                            </div>
                            <dl class="kv compact">
                                <dt>Unit</dt><dd class="mono"><?= e($drv['unit_label'] ?: 'No unit') ?></dd>
                                <dt>Window</dt><dd><?= e($ds['label']) ?></dd>
                            </dl>
                            <?php if ($isOfficer): ?>
                                <div class="actions">
                                    <button type="button" class="small-btn ghost" data-driver-sched="<?= $dsJson ?>">Edit schedule</button>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty">No active drivers yet.</div>
            <?php endif; ?>
        </div>

        <div class="split">
            <div class="panel glass">
                <h3>Assignments</h3>
                <div class="list" id="assignments"></div>
                <div class="empty" id="assignments-empty" hidden>No assignments yet.</div>
            </div>
            <div class="col-main" style="display:flex;flex-direction:column;gap:12px">
                <div class="panel glass">
                    <h3>Assignment engine</h3>
                    <p class="hint" id="last-run" style="margin:0 0 8px">Loading...</p>
                    <?php if ($isOfficer): ?>
                        <button type="button" class="btn" id="run-now">Run assignment now</button>
                    <?php endif; ?>
                </div>
                <div class="panel glass">
                    <h3>Why the engine did what it did</h3>
                    <div class="list" id="decisions"></div>
                    <div class="empty" id="decisions-empty" hidden>No decisions recorded yet.</div>
                </div>
            </div>
        </div>

        <?php if ($isOfficer): ?>
            <dialog class="modal" id="m-route" <?= $rForm ? 'data-autoopen="1"' : '' ?> aria-labelledby="m-route-title">
                <form method="post" action="operator_assignments.php" class="modal-body" id="route-form" novalidate>
                    <div class="modal-head">
                        <h3 id="m-route-title"><?= (int)($rOld['id'] ?? 0) > 0 ? 'Edit official route' : 'Add official route' ?></h3>
                        <button type="button" class="x" data-close aria-label="Close">&times;</button>
                    </div>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_route">
                    <input type="hidden" name="id" id="r-id" value="<?= $rVal('id', '0') ?>">
                    <input type="hidden" name="origin_lat" id="r-olat" value="<?= $rVal('origin_lat') ?>">
                    <input type="hidden" name="origin_lng" id="r-olng" value="<?= $rVal('origin_lng') ?>">
                    <input type="hidden" name="origin_label" id="r-olbl" value="<?= $rVal('origin_label') ?>">
                    <input type="hidden" name="dest_lat" id="r-dlat" value="<?= $rVal('dest_lat') ?>">
                    <input type="hidden" name="dest_lng" id="r-dlng" value="<?= $rVal('dest_lng') ?>">
                    <input type="hidden" name="dest_label" id="r-dlbl" value="<?= $rVal('dest_label') ?>">
                    <input type="hidden" name="waypoints_json" id="r-waypoints" value="<?= $rVal('waypoints_json', '[]') ?>">

                    <?php if (!empty($rErrors['general'])): ?><div class="alert" role="alert"><?= e($rErrors['general']) ?></div><?php endif; ?>

                    <div class="route-map-tools">
                        <div class="pick-btns">
                            <button type="button" class="small-btn" id="r-pick-start">Set start (A)</button>
                            <button type="button" class="small-btn ghost" id="r-pick-dest">Set destination (B)</button>
                            <button type="button" class="small-btn ghost" id="r-pick-wp">Add via-point</button>
                        </div>
                        <button type="button" class="small-btn ghost" id="r-clear-wp">Clear</button>
                    </div>
                    <div id="r-map" class="map short">
                        <div class="map-tip" id="r-map-tip">Tap the map to set the starting location (A)</div>
                    </div>
                    <p class="hint" id="r-route-status">Tap the map to drop Starting Location (A), then Destination (B) — or choose existing terminals below.</p>

                    <div class="pick-row">
                        <span class="dot dot-pickup">A</span>
                        <div class="txt"><b>Starting location</b><span id="r-origin-disp">Tap map or choose a terminal</span></div>
                    </div>
                    <div class="pick-row">
                        <span class="dot dot-dest">B</span>
                        <div class="txt"><b>Destination</b><span id="r-dest-disp">Tap map or choose a terminal</span></div>
                    </div>

                    <div class="form-grid">
                        <div>
                            <label for="r-origin">Or pick saved origin terminal</label>
                            <select id="r-origin" name="origin_terminal_id">
                                <option value="">Custom map pin (or select terminal...)</option>
                                <?php foreach ($terminals as $t): ?>
                                    <option value="<?= (int)$t['id'] ?>" <?= (int)($rOld['origin_terminal_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= $rErr('origin_terminal_id') ?>
                        </div>
                        <div>
                            <label for="r-dest">Or pick saved destination terminal</label>
                            <select id="r-dest" name="destination_terminal_id">
                                <option value="">Custom map pin (or select terminal...)</option>
                                <?php foreach ($terminals as $t): ?>
                                    <option value="<?= (int)$t['id'] ?>" <?= (int)($rOld['destination_terminal_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= $rErr('destination_terminal_id') ?>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div>
                            <label for="r-code">Route code</label>
                            <input type="text" id="r-code" name="code" value="<?= $rVal('code') ?>" placeholder="e.g. R3" maxlength="20" required>
                            <?= $rErr('code') ?>
                        </div>
                        <div>
                            <label for="r-name">Route name</label>
                            <input type="text" id="r-name" name="name" value="<?= $rVal('name') ?>" placeholder="e.g. Salawag - Burol" maxlength="120" required>
                            <?= $rErr('name') ?>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div>
                            <label for="r-km">Distance (km)</label>
                            <input type="text" inputmode="decimal" id="r-km" name="distance_km" value="<?= $rVal('distance_km', '4.50') ?>" placeholder="e.g. 4.50" required>
                            <?= $rErr('distance_km') ?>
                        </div>
                        <div>
                            <label for="r-dur">Est. duration (min)</label>
                            <input type="number" id="r-dur" name="est_duration_min" value="<?= $rVal('est_duration_min', '15') ?>" min="1" max="600" required>
                            <?= $rErr('est_duration_min') ?>
                        </div>
                        <div>
                            <label for="r-req">Drivers per slot</label>
                            <input type="number" id="r-req" name="drivers_required" value="<?= $rVal('drivers_required', '1') ?>" min="1" max="20" required>
                            <?= $rErr('drivers_required') ?>
                        </div>
                    </div>

                    <label for="r-mode">Dispatch strategy</label>
                    <select id="r-mode" name="dispatch_mode">
                        <option value="smart_proximity" <?= $defaultMode === 'smart_proximity' ? 'selected' : '' ?>>Smart proximity (fair cycle + nearest online driver)</option>
                        <option value="fair_rotation" <?= $defaultMode === 'fair_rotation' ? 'selected' : '' ?>>Strict fair rotation (fixed queue order)</option>
                    </select>

                    <label class="check-inline">
                        <input type="checkbox" id="r-auto" name="auto_assign_enabled" value="1" <?= $defaultAutoOn ? 'checked' : '' ?>>
                        <span>Enable automatic route assignment for this route</span>
                    </label>

                    <div class="form-grid">
                        <div>
                            <label for="r-maxday">Max routes / driver / day</label>
                            <input type="number" id="r-maxday" name="max_assignments_per_driver_day" value="<?= $rVal('max_assignments_per_driver_day', '2') ?>" min="1" max="20" required>
                            <?= $rErr('max_assignments_per_driver_day') ?>
                        </div>
                        <div>
                            <label for="r-rest">Min rest (min)</label>
                            <input type="number" id="r-rest" name="min_rest_minutes" value="<?= $rVal('min_rest_minutes', '30') ?>" min="0" max="480" required>
                            <?= $rErr('min_rest_minutes') ?>
                        </div>
                        <div>
                            <label for="r-lead">Assign ahead (min)</label>
                            <input type="number" id="r-lead" name="assignment_lead_minutes" value="<?= $rVal('assignment_lead_minutes', '60') ?>" min="5" max="720" required>
                            <?= $rErr('assignment_lead_minutes') ?>
                        </div>
                    </div>

                    <label>Operating days</label>
                    <div class="day-pills" id="r-days">
                        <?php foreach (DAY_NAMES as $dNum => $dLbl): ?>
                            <label class="day-pill">
                                <input type="checkbox" name="days[]" value="<?= $dNum ?>" <?= in_array($dNum, $defaultDays, true) ? 'checked' : '' ?>>
                                <span><?= $dLbl ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?= $rErr('days') ?>

                    <div class="form-grid">
                        <div>
                            <label for="r-s1">Shift 1 start</label>
                            <input type="time" id="r-s1" name="start_time" value="<?= $rVal('start_time', '06:00') ?>" required>
                            <?= $rErr('start_time') ?>
                        </div>
                        <div>
                            <label for="r-e1">Shift 1 end</label>
                            <input type="time" id="r-e1" name="end_time" value="<?= $rVal('end_time', '10:00') ?>" required>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div>
                            <label for="r-s2">Shift 2 start (optional)</label>
                            <input type="time" id="r-s2" name="start_time_2" value="<?= $rVal('start_time_2') ?>">
                            <?= $rErr('start_time_2') ?>
                        </div>
                        <div>
                            <label for="r-e2">Shift 2 end (optional)</label>
                            <input type="time" id="r-e2" name="end_time_2" value="<?= $rVal('end_time_2') ?>">
                        </div>
                    </div>

                    <div class="driver-pick-head">
                        <label>Eligible drivers &amp; queue order</label>
                        <?php if ($allDrivers): ?>
                            <button type="button" class="link-btn" id="r-toggle-drivers">Select all</button>
                        <?php endif; ?>
                    </div>
                    <?php if ($allDrivers): ?>
                        <div class="driver-q-list" id="r-drivers">
                            <?php foreach ($allDrivers as $drv): $did = (int)$drv['id']; ?>
                                <div class="driver-q-row" data-driver-id="<?= $did ?>">
                                    <span class="q-pos">#</span>
                                    <label class="driver-q-main">
                                        <input type="checkbox" name="driver_ids[]" value="<?= $did ?>" <?= in_array($did, $defaultDrivers, true) ? 'checked' : '' ?>>
                                        <span><b><?= e($drv['full_name']) ?></b><small><?= e($drv['unit_label'] ?: 'No unit') ?></small></span>
                                    </label>
                                    <div class="q-btns">
                                        <button type="button" class="q-btn" data-q-move="up" aria-label="Move up" title="Move up">&uarr;</button>
                                        <button type="button" class="q-btn" data-q-move="down" aria-label="Move down" title="Move down">&darr;</button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="hint">No active drivers yet. Add drivers in <a href="officer_users.php">Users</a> first.</p>
                    <?php endif; ?>
                    <?= $rErr('driver_ids') ?>

                    <div class="modal-foot">
                        <button type="button" class="btn ghost" data-close>Cancel</button>
                        <button type="submit" class="btn" id="r-submit"><?= (int)($rOld['id'] ?? 0) > 0 ? 'Save changes' : 'Create route' ?></button>
                    </div>
                </form>
            </dialog>

            <dialog class="modal small" id="m-driver-sched" <?= $sForm ? 'data-autoopen="1"' : '' ?> aria-labelledby="m-dsched-title">
                <form method="post" action="operator_assignments.php" class="modal-body" novalidate>
                    <div class="modal-head">
                        <h3 id="m-dsched-title">Driver availability schedule</h3>
                        <button type="button" class="x" data-close aria-label="Close">&times;</button>
                    </div>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_driver_schedule">
                    <input type="hidden" name="driver_id" id="ds-driver-id" value="<?= $sVal('driver_id', '0') ?>">

                    <?php if (!empty($sErrors['general'])): ?><div class="alert" role="alert"><?= e($sErrors['general']) ?></div><?php endif; ?>

                    <label class="check-inline">
                        <input type="checkbox" id="ds-restrict" name="restrict_schedule" value="1" <?= ($sForm ? !empty($sOld['restrict_schedule']) : true) ? 'checked' : '' ?>>
                        <span>Restrict driver to specific days &amp; hours</span>
                    </label>
                    <p class="hint" style="margin-top:0">When unchecked, the driver is available for official routes at any time.</p>

                    <div id="ds-fields">
                        <label>Working days</label>
                        <div class="day-pills" id="ds-days">
                            <?php foreach (DAY_NAMES as $dNum => $dLbl): ?>
                                <label class="day-pill">
                                    <input type="checkbox" name="sched_days[]" value="<?= $dNum ?>" <?= in_array($dNum, $sDays, true) ? 'checked' : '' ?>>
                                    <span><?= $dLbl ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <?= $sErr('sched_days') ?>

                        <div class="form-grid">
                            <div>
                                <label for="ds-start">Available from</label>
                                <input type="time" id="ds-start" name="sched_start" value="<?= $sVal('sched_start', '05:00') ?>">
                                <?= $sErr('sched_start') ?>
                            </div>
                            <div>
                                <label for="ds-end">Available until</label>
                                <input type="time" id="ds-end" name="sched_end" value="<?= $sVal('sched_end', '21:00') ?>">
                            </div>
                        </div>
                    </div>

                    <div class="modal-foot">
                        <button type="button" class="btn ghost" data-close>Cancel</button>
                        <button type="submit" class="btn">Save schedule</button>
                    </div>
                </form>
            </dialog>

            <dialog class="modal small" id="m-terminal" <?= $tForm ? 'data-autoopen="1"' : '' ?> aria-labelledby="m-terminal-title">
                <form method="post" action="operator_assignments.php" class="modal-body" novalidate>
                    <div class="modal-head">
                        <h3 id="m-terminal-title">Add terminal</h3>
                        <button type="button" class="x" data-close aria-label="Close">&times;</button>
                    </div>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_terminal">

                    <label for="t-name">Terminal name</label>
                    <input type="text" id="t-name" name="terminal_name" value="<?= $tVal('terminal_name') ?>" placeholder="e.g. Sampaloc Terminal" maxlength="100" required>
                    <?= $tErr('terminal_name') ?>

                    <label for="t-addr">Address / barangay (optional)</label>
                    <input type="text" id="t-addr" name="terminal_address" value="<?= $tVal('terminal_address') ?>" placeholder="e.g. Sampaloc I, Dasmariñas City" maxlength="255">

                    <label style="margin-bottom:6px">Tap the map to place the terminal pin</label>
                    <div id="t-map" class="map short"></div>

                    <div class="form-grid">
                        <div>
                            <label for="t-lat">Latitude</label>
                            <input type="text" inputmode="decimal" id="t-lat" name="terminal_lat" value="<?= $tVal('terminal_lat', (string)$cfgCenter['center_lat']) ?>" required>
                            <?= $tErr('terminal_lat') ?>
                        </div>
                        <div>
                            <label for="t-lng">Longitude</label>
                            <input type="text" inputmode="decimal" id="t-lng" name="terminal_lng" value="<?= $tVal('terminal_lng', (string)$cfgCenter['center_lng']) ?>" required>
                            <?= $tErr('terminal_lng') ?>
                        </div>
                    </div>

                    <div class="modal-foot">
                        <button type="button" class="btn ghost" data-close>Cancel</button>
                        <button type="submit" class="btn">Save terminal</button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>
<?php dashFooter(['modals.js', 'operator_assignments.js'], ['terminals' => $termCoordsBoot], true);
