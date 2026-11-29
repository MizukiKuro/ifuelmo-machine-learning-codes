<?php
// ============================================================
// File: api/admin/run_price_forecast.php
// Calls the Render Python FastAPI /predict/price-trend endpoint
// (ARIMA + online market data) and saves results into fuel_forecasts.
// ============================================================
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../includes/ml_client.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST required']);
    exit;
}

if (empty($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Admin access required.']);
    exit;
}

$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['admin_csrf']) || $csrf === '' || !hash_equals($_SESSION['admin_csrf'], $csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid security token.']);
    exit;
}

if (!ml_api_is_configured()) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'ML_API_URL is not configured yet in config.php.']);
    exit;
}

try {
    // Gather average active prices by fuel group as baseline
    $avgStmt = $pdo->query("
        SELECT LOWER(ft.key_name) AS fuel_key, AVG(fp.price) AS avg_price
        FROM fuel_prices fp
        JOIN fuel_types ft ON ft.id = fp.fuel_type_id
        JOIN stations s ON s.id = fp.station_id
        WHERE s.status = 'active' AND fp.price > 0
        GROUP BY LOWER(ft.key_name)
    ");
    $avgs = [];
    foreach ($avgStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $avgs[$r['fuel_key']] = (float)$r['avg_price'];
    }

    $gasBase = $avgs['regular'] ?? $avgs['premium'] ?? $avgs['gasoline'] ?? 65.0;
    $dieselBase = $avgs['diesel'] ?? 58.0;
    $keroBase = $avgs['kerosene'] ?? 75.0;

    // Collect recent local gasoline price changes if available
    $histStmt = $pdo->query("
        SELECT fph.new_price
        FROM fuel_price_history fph
        JOIN fuel_types ft ON ft.id = fph.fuel_type_id
        WHERE LOWER(ft.key_name) IN ('regular', 'premium', 'gasoline')
          AND fph.new_price > 0
        ORDER BY fph.changed_at ASC
        LIMIT 60
    ");
    $localPrices = array_map('floatval', $histStmt->fetchAll(PDO::FETCH_COLUMN));

    $err = null;
    $mlRes = ml_api_post('/predict/price-trend', [
        'gasoline_base_price'  => round($gasBase, 2),
        'diesel_base_price'    => round($dieselBase, 2),
        'kerosene_base_price'  => round($keroBase, 2),
        'local_history_prices' => $localPrices,
    ], 45, $err);

    if (!$mlRes || empty($mlRes['success']) || empty($mlRes['forecasts'])) {
        http_response_code(502);
        echo json_encode(['success' => false, 'message' => $err ?: 'Failed to run ARIMA forecast on Render.']);
        exit;
    }

    $pdo->beginTransaction();
    $sql = "
        INSERT INTO fuel_forecasts (fuel_group, trend, amount, effective_date, is_active, updated_by)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            trend = VALUES(trend),
            amount = VALUES(amount),
            effective_date = VALUES(effective_date),
            is_active = VALUES(is_active),
            updated_by = VALUES(updated_by)
    ";
    $stmt = $pdo->prepare($sql);
    foreach ($mlRes['forecasts'] as $f) {
        $stmt->execute([
            $f['fuel_group'],
            $f['trend'],
            number_format((float)$f['amount'], 2, '.', ''),
            $f['effective_date'],
            (int)($f['is_active'] ?? 1),
            (int)$_SESSION['user_id'],
        ]);
    }
    $pdo->commit();

    // Optionally sync station-level fuel_price_trends if table exists
    try {
        $gasForecast = null;
        foreach ($mlRes['forecasts'] as $f) {
            if ($f['fuel_group'] === 'gasoline') { $gasForecast = $f; break; }
        }
        if ($gasForecast) {
            $fpRows = $pdo->query("
                SELECT fp.station_id, fp.fuel_type_id, fp.price, LOWER(ft.key_name) AS fuel_key
                FROM fuel_prices fp
                JOIN fuel_types ft ON ft.id = fp.fuel_type_id
                WHERE fp.price > 0
            ")->fetchAll(PDO::FETCH_ASSOC);

            $byGroup = [];
            foreach ($mlRes['forecasts'] as $f) { $byGroup[$f['fuel_group']] = $f; }

            $upTrend = $pdo->prepare("
                INSERT INTO fuel_price_trends (station_id, fuel_type_id, trend, predicted_price)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE trend = VALUES(trend), predicted_price = VALUES(predicted_price)
            ");
            foreach ($fpRows as $row) {
                $gk = in_array($row['fuel_key'], ['diesel', 'kerosene'], true) ? $row['fuel_key'] : 'gasoline';
                $gf = $byGroup[$gk] ?? $gasForecast;
                $delta = ($gf['trend'] === 'INCREASE') ? (float)$gf['amount'] : (($gf['trend'] === 'DECREASE') ? -(float)$gf['amount'] : 0.0);
                $predPrice = max(0.01, round((float)$row['price'] + $delta, 2));
                $upTrend->execute([(int)$row['station_id'], (int)$row['fuel_type_id'], $gf['trend'], $predPrice]);
            }
        }
    } catch (Throwable $trendErr) {
        // Optional table — ignore if not present or differently indexed
    }

    echo json_encode([
        'success'     => true,
        'message'     => 'ARIMA forecast updated from ' . ($mlRes['data_source'] ?? 'online market data') . '.',
        'algorithm'   => $mlRes['algorithm'] ?? 'ARIMA',
        'data_source' => $mlRes['data_source'] ?? 'internet',
        'forecasts'   => $mlRes['forecasts'],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('run_price_forecast.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to save ARIMA forecast.']);
}
