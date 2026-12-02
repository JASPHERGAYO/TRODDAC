<?php
declare(strict_types=1);

// POST JSON {origin_id, dest_id, waypoints?: [[lat,lng], ...]}
//        OR {origin: {lat, lng}, dest: {lat, lng}, waypoints?: [[lat,lng], ...]}
// Officer-only helper that computes road distance, duration, and road polyline.
require __DIR__ . '/../config/auth.php';
require __DIR__ . '/../config/api.php';

$me = requireApiRole(['officer']);
apiMustBePost();

if (!rateLimitAllow('route_preview', $me['id'] . '|' . clientIp(), 60, 60)) {
    jsonOut(['ok' => false, 'error' => 'Too many route preview requests. Please wait a moment.'], 429);
}

$in = apiInput();
$origPt = null;
$destPt = null;

if (is_array($in['origin'] ?? null) && is_array($in['dest'] ?? null)) {
    $olat = numberOrNull($in['origin']['lat'] ?? null);
    $olng = numberOrNull($in['origin']['lng'] ?? null);
    $dlat = numberOrNull($in['dest']['lat'] ?? null);
    $dlng = numberOrNull($in['dest']['lng'] ?? null);
    if (!validLatLng($olat, $olng) || !validLatLng($dlat, $dlng)) {
        apiFail('Pick valid starting and destination points on the map.');
    }
    if (!insideServiceArea($olat, $olng) || !insideServiceArea($dlat, $dlng)) {
        apiFail('Starting location and destination must be inside the TRODDAC service area.');
    }
    if (haversineKm($olat, $olng, $dlat, $dlng) < 0.05) {
        apiFail('Starting location and destination are too close together.');
    }
    $origPt = [round($olat, 6), round($olng, 6)];
    $destPt = [round($dlat, 6), round($dlng, 6)];
} else {
    $origId = (int)($in['origin_id'] ?? 0);
    $destId = (int)($in['dest_id'] ?? 0);
    if ($origId <= 0 || $destId <= 0 || $origId === $destId) {
        apiFail('Choose two different terminals.');
    }
    $pdo = db();
    $st  = $pdo->prepare('SELECT id, name, latitude, longitude FROM terminals WHERE id IN (?, ?) AND is_active = 1');
    $st->execute([$origId, $destId]);
    $terms = [];
    foreach ($st->fetchAll() as $row) {
        $terms[(int)$row['id']] = $row;
    }
    if (!isset($terms[$origId], $terms[$destId])) {
        apiFail('One or both selected terminals were not found.', 404);
    }
    $origPt = [(float)$terms[$origId]['latitude'], (float)$terms[$origId]['longitude']];
    $destPt = [(float)$terms[$destId]['latitude'], (float)$terms[$destId]['longitude']];
}

$points   = [$origPt];
$rawWps   = is_array($in['waypoints'] ?? null) ? array_slice($in['waypoints'], 0, 8) : [];
$cleanWps = [];
foreach ($rawWps as $wp) {
    if (!is_array($wp) || count($wp) < 2) {
        continue;
    }
    $lat = numberOrNull($wp[0]);
    $lng = numberOrNull($wp[1]);
    if (!validLatLng($lat, $lng) || !insideServiceArea($lat, $lng)) {
        apiFail('Every waypoint must be inside the TRODDAC service area.');
    }
    $pt = [round($lat, 6), round($lng, 6)];
    $points[]   = $pt;
    $cleanWps[] = $pt;
}
$points[] = $destPt;

$route = fetchMultiPointRoute($points);
jsonOut([
    'ok'           => true,
    'source'       => $route['source'],
    'distance_km'  => $route['distance_km'],
    'duration_min' => $route['duration_min'],
    'geometry'     => $route['geometry'],
    'waypoints'    => $cleanWps,
]);
