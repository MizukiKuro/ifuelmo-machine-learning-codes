<?php
// ============================================================
// File: ml_run_prediction.php
// Calls the Render Python FastAPI /predict/consumption endpoint
// (Random Forest Regressor) and saves the result to ml_predictions.
// ============================================================
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/includes/ml_client.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST required']);
    exit;
}

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit;
}

$userId = (int)$_SESSION['user_id'];

if (!ml_api_is_configured()) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'ML_API_URL is not configured yet in config.php.']);
    exit;
}

try {
    $devStmt = $pdo->prepare("
        SELECT id, device_id, data_channel_id, data_read_key
        FROM devices
        WHERE owner_id = ? AND status = 'registered'
        LIMIT 1
    ");
    $devStmt->execute([$userId]);
    $device = $devStmt->fetch(PDO::FETCH_ASSOC);

    if (!$device) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'No registered device paired.']);
        exit;
    }

    $deviceId = (int)$device['id'];
    $tankLiters = user_tank_liters($pdo, $userId);

    // Determine latest fuel percentage (ThingSpeak first, then latest trip_segment)
    $fuelPct = null;
    if (!empty($device['data_channel_id']) && !empty($device['data_read_key'])) {
        $tsUrl = 'https://api.thingspeak.com/channels/'
            . rawurlencode($device['data_channel_id'])
            . '/fields/1/last.json?api_key='
            . rawurlencode($device['data_read_key']);
        $ctx = stream_context_create(['http' => ['timeout' => 4]]);
        $raw = @file_get_contents($tsUrl, false, $ctx);
        if ($raw) {
            $ts = json_decode($raw, true);
            if (is_array($ts) && isset($ts['field1']) && is_numeric($ts['field1'])) {
                $fuelPct = max(0.0, min(100.0, (float)$ts['field1']));
            }
        }
    }

    if ($fuelPct === null) {
        $segFuel = $pdo->prepare("SELECT fuel_percentage FROM trip_segments WHERE device_id = ? ORDER BY id DESC LIMIT 1");
        $segFuel->execute([$deviceId]);
        $val = $segFuel->fetchColumn();
        $fuelPct = $val !== false ? max(0.0, min(100.0, (float)$val)) : 50.0;
    }

    $currentLiters = ($fuelPct / 100.0) * $tankLiters;
    $trainingRows = ml_build_training_rows($pdo, $userId, $deviceId, $tankLiters);

    $realCountStmt = $pdo->prepare("
        SELECT COUNT(*) FROM trip_segments
        WHERE user_id = ? AND device_id = ?
          AND distance_km >= 0.25 AND consumption_pct_per_km IS NOT NULL
    ");
    $realCountStmt->execute([$userId, $deviceId]);
    $realTripSamples = (int)$realCountStmt->fetchColumn();
    $hasSensorRows = $realTripSamples > 0;

    $latestRow = !empty($trainingRows) ? end($trainingRows) : null;
    $payload = [
        'current_fuel_liters' => round($currentLiters, 3),
        'tank_liters'         => $tankLiters,
        'current_fuel_pct'    => round($fuelPct, 2),
        'recent_distance_km'  => $latestRow ? $latestRow['distance_km'] : 5.0,
        'recent_speed_kmh'    => $latestRow ? $latestRow['average_speed_kmh'] : 30.0,
        'recent_stop_count'   => $latestRow ? $latestRow['stop_count'] : 1,
        'training_rows'       => $trainingRows,
    ];

    $err = null;
    $mlRes = ml_api_post('/predict/consumption', $payload, 45, $err);
    if (!$mlRes || empty($mlRes['success'])) {
        http_response_code(502);
        echo json_encode(['success' => false, 'message' => $err ?: 'Failed to reach Render ML API.']);
        exit;
    }

    $rate = (float)$mlRes['predicted_consumption_rate'];
    $estRange = (float)$mlRes['estimated_range_km'];
    $modelName = (string)($mlRes['model_name'] ?? 'Random Forest Regression');
    $source = $hasSensorRows ? 'SENSOR' : 'SIMULATED';

    $ins = $pdo->prepare("
        INSERT INTO ml_predictions (
            user_id, device_id,
            predicted_consumption_rate,
            current_fuel_liters,
            estimated_range_km,
            model_name, data_source
        ) VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([
        $userId, $deviceId, $rate, round($currentLiters, 3), $estRange, $modelName, $source
    ]);

    $lowConfidence = ($realTripSamples < 10) || ($source !== 'SENSOR');
    $confidenceNote = $lowConfidence
        ? "Insufficient real travel data ({$realTripSamples}/10 segments ≥ 250m). Prediction may be off until more rides with IoT ON are recorded."
        : null;

    echo json_encode([
        'success'                    => true,
        'id'                         => (int)$pdo->lastInsertId(),
        'mode'                       => $mlRes['mode'] ?? 'random_forest',
        'model_name'                 => $modelName,
        'training_samples'           => (int)($mlRes['training_samples'] ?? count($trainingRows)),
        'real_trip_samples'          => $realTripSamples,
        'low_confidence'             => $lowConfidence,
        'confidence_note'            => $confidenceNote,
        'predicted_consumption_rate' => $rate,
        'current_fuel_liters'        => round($currentLiters, 3),
        'estimated_range_km'         => $estRange,
        'data_source'                => $source,
    ]);
} catch (Throwable $e) {
    error_log('ml_run_prediction.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error running ML prediction.']);
}
