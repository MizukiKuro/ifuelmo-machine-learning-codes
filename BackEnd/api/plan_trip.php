<?php
// ============================================================
// File: BackEnd/api/plan_trip.php
// Smart, Fuel-Aware Route Recommendation
// ============================================================
session_start();
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Login required']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$input = json_decode(file_get_contents('php://input'), true);
$routeCoords = $input['route'] ?? []; // Array of [lat, lng]
$detourRadiusKm = 0.50; // 500m corridor along the route so roadside stations aren't missed

if (empty($routeCoords) || count($routeCoords) < 2) {
    echo json_encode(['success' => false, 'message' => 'Invalid route data.']);
    exit;
}

try {
    // ============================================================
    // 1. GET SMART FUEL DATA (Live Fuel + ML Rate)
    // ============================================================
    $devStmt = $pdo->prepare("SELECT id, data_channel_id, data_read_key FROM devices WHERE owner_id = ? AND status = 'registered' LIMIT 1");
    $devStmt->execute([$userId]);
    $device = $devStmt->fetch(PDO::FETCH_ASSOC);

    $currentFuelPct = null;
    $fuelIsLive = false;

    if ($device && !empty($device['data_channel_id']) && !empty($device['data_read_key'])) {
        $tsData = thingspeak_fetch_last((string)$device['data_channel_id'], (string)$device['data_read_key'], 5, true);
        if (is_array($tsData) && isset($tsData['field1']) && is_numeric($tsData['field1'])) {
            $currentFuelPct = max(0.0, min(100.0, (float)$tsData['field1']));
            $tsTime = !empty($tsData['created_at']) ? strtotime($tsData['created_at']) : false;
            $fuelIsLive = ($tsTime !== false && (time() - $tsTime) <= 90);
        }
    }

    if ($currentFuelPct === null && $device) {
        $segStmt = $pdo->prepare("SELECT fuel_percentage FROM trip_segments WHERE device_id = ? ORDER BY id DESC LIMIT 1");
        $segStmt->execute([(int)$device['id']]);
        $lastSegFuel = $segStmt->fetchColumn();
        if ($lastSegFuel !== false && is_numeric($lastSegFuel)) {
            $currentFuelPct = max(0.0, min(100.0, (float)$lastSegFuel));
        }
    }
    if ($currentFuelPct === null) {
        $currentFuelPct = 50.0; // Neutral fallback if no sensor or segment exists yet
    }

    // B. Get ML predicted rate (or fallback to 0.025 L/km)
    $mlStmt = $pdo->prepare("SELECT predicted_consumption_rate FROM ml_predictions WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $mlStmt->execute([$userId]);
    $mlRateRaw = $mlStmt->fetchColumn();
    $mlAvailable = ($mlRateRaw !== false && (float)$mlRateRaw > 0);
    $mlRate = $mlAvailable ? (float)$mlRateRaw : 0.025;

    // C. Get Tank Capacity (from motorcycle or fallback to setting)
    $tankCapacity = user_tank_liters($pdo, $userId);

    // D. Calculate Safe Range (Keep 15% reserve fuel to avoid running dry)
    $currentLiters = ($currentFuelPct / 100.0) * $tankCapacity;
    $safeLiters = $currentLiters * 0.85;
    $maxSafeRangeKm = $safeLiters / max(0.005, $mlRate);

    // ============================================================
    // 2. FETCH AND FILTER STATIONS ALONG ROUTE
    // ============================================================
    $stmt = $pdo->query("
        SELECT s.id, s.name, s.brand, s.lat, s.lng,
               (SELECT MIN(price) FROM fuel_prices WHERE station_id = s.id AND price > 0) AS cheapest_price,
               (SELECT ft.display_name FROM fuel_prices fp JOIN fuel_types ft ON ft.id = fp.fuel_type_id WHERE fp.station_id = s.id AND fp.price > 0 ORDER BY fp.price ASC LIMIT 1) AS fuel_name
        FROM stations s
        WHERE s.status = 'active'
    ");
    $stations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $cumulativeDistances = [0.0];
    $totalDist = 0.0;
    for ($i = 0; $i < count($routeCoords) - 1; $i++) {
        $totalDist += haversine($routeCoords[$i][0], $routeCoords[$i][1], $routeCoords[$i + 1][0], $routeCoords[$i + 1][1]);
        $cumulativeDistances[] = $totalDist;
    }

    $stationsAlongRoute = [];
    foreach ($stations as $station) {
        $routeData = getRouteDistanceAndProgress((float)$station['lat'], (float)$station['lng'], $routeCoords, $cumulativeDistances);
        if ($routeData['detour_km'] <= $detourRadiusKm) {
            $distFromStart = $routeData['distance_from_start'];
            $station['lat'] = (float)$station['lat'];
            $station['lng'] = (float)$station['lng'];
            $station['distance_from_start'] = round($distFromStart, 2);
            $station['distance_from_route'] = round($routeData['detour_km'], 2);
            $station['reachable'] = ($distFromStart <= $maxSafeRangeKm);
            $stationsAlongRoute[] = $station;
        }
    }

    // ============================================================
    // 3. RECOMMENDATIONS (Prefer reachable stations first)
    // ============================================================
    $nearestStation = null;
    $cheapestStation = null;

    if (!empty($stationsAlongRoute)) {
        $reachable = array_values(array_filter($stationsAlongRoute, fn($s) => !empty($s['reachable'])));
        $pool = !empty($reachable) ? $reachable : $stationsAlongRoute;

        $nearestList = $pool;
        usort($nearestList, fn($a, $b) => $a['distance_from_start'] <=> $b['distance_from_start']);
        $nearestStation = $nearestList[0];

        $pricedStations = array_values(array_filter($pool, fn($s) => $s['cheapest_price'] !== null && (float)$s['cheapest_price'] > 0));
        if (!empty($pricedStations)) {
            usort($pricedStations, function ($a, $b) {
                $priceCmp = (float)$a['cheapest_price'] <=> (float)$b['cheapest_price'];
                if ($priceCmp !== 0) return $priceCmp;
                return $a['distance_from_start'] <=> $b['distance_from_start'];
            });
            $cheapestStation = $pricedStations[0];
        }

        usort($stationsAlongRoute, function ($a, $b) {
            if ($a['reachable'] !== $b['reachable']) return $a['reachable'] ? -1 : 1;
            $aHas = $a['cheapest_price'] !== null && (float)$a['cheapest_price'] > 0;
            $bHas = $b['cheapest_price'] !== null && (float)$b['cheapest_price'] > 0;
            if ($aHas !== $bHas) return $aHas ? -1 : 1;
            if ($aHas && $bHas) {
                $priceCmp = (float)$a['cheapest_price'] <=> (float)$b['cheapest_price'];
                if ($priceCmp !== 0) return $priceCmp;
            }
            return $a['distance_from_start'] <=> $b['distance_from_start'];
        });
    }

    echo json_encode([
        'success' => true,
        'smart_data' => [
            'current_fuel_pct'  => round($currentFuelPct, 1),
            'fuel_is_live'      => $fuelIsLive,
            'max_safe_range_km' => round($maxSafeRangeKm, 1),
            'total_route_km'    => round($totalDist, 1),
            'needs_refuel'      => ($totalDist > $maxSafeRangeKm),
            'ml_rate_l_per_km'  => round($mlRate, 5),
            'ml_available'      => $mlAvailable,
            'tank_liters'       => $tankCapacity,
        ],
        'nearest'    => $nearestStation,
        'cheapest'   => $cheapestStation,
        'best_value' => $cheapestStation,
        'stations'   => array_slice($stationsAlongRoute, 0, 15),
    ]);
} catch (Throwable $e) {
    error_log('plan_trip.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error']);
}

function haversine($lat1, $lon1, $lat2, $lon2)
{
    $R = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function getRouteDistanceAndProgress($lat, $lng, $route, $cumulativeDistances)
{
    $minDistance = PHP_FLOAT_MAX;
    $distFromStart = 0.0;

    for ($i = 0; $i < count($route) - 1; $i++) {
        $p1 = $route[$i];
        $p2 = $route[$i + 1];

        $seg = distanceToSegment($lat, $lng, $p1[0], $p1[1], $p2[0], $p2[1]);
        if ($seg['dist_km'] < $minDistance) {
            $minDistance = $seg['dist_km'];
            $segLen = max(0.0, $cumulativeDistances[$i + 1] - $cumulativeDistances[$i]);
            $distFromStart = $cumulativeDistances[$i] + ($seg['t'] * $segLen);
        }
    }
    return ['detour_km' => $minDistance, 'distance_from_start' => $distFromStart];
}

function distanceToSegment($pLat, $pLng, $lat1, $lng1, $lat2, $lng2)
{
    $R = 6371.0;
    $toRad = fn($d) => $d * M_PI / 180.0;

    $x = $toRad($pLng) * cos($toRad($pLat));
    $y = $toRad($pLat);
    $x1 = $toRad($lng1) * cos($toRad($lat1));
    $y1 = $toRad($lat1);
    $x2 = $toRad($lng2) * cos($toRad($lat2));
    $y2 = $toRad($lat2);

    $dx = $x2 - $x1;
    $dy = $y2 - $y1;

    if ($dx == 0.0 && $dy == 0.0) {
        return [
            'dist_km' => sqrt(($x - $x1) ** 2 + ($y - $y1) ** 2) * $R,
            't'       => 0.0,
        ];
    }

    $t = (($x - $x1) * $dx + ($y - $y1) * $dy) / ($dx * $dx + $dy * $dy);
    $t = max(0.0, min(1.0, $t));

    $projX = $x1 + $t * $dx;
    $projY = $y1 + $t * $dy;

    return [
        'dist_km' => sqrt(($x - $projX) ** 2 + ($y - $projY) ** 2) * $R,
        't'       => $t,
    ];
}
