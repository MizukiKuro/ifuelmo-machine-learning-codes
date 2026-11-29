<?php
// ============================================================
// File: includes/ml_client.php
// HTTP client & data helpers for the Render Python FastAPI ML service
// ============================================================
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../config/database.php';

function ml_api_base_url(): string
{
    $url = defined('ML_API_URL') ? trim((string)ML_API_URL) : '';
    if ($url === '') {
        $env = getenv('IFUELMO_ML_API_URL');
        if ($env !== false) $url = trim($env);
    }
    return rtrim($url, '/');
}

function ml_api_key(): string
{
    $key = defined('ML_API_KEY') ? trim((string)ML_API_KEY) : '';
    if ($key === '') {
        $env = getenv('IFUELMO_ML_API_KEY');
        if ($env !== false) $key = trim($env);
    }
    return $key;
}

function ml_api_is_configured(): bool
{
    return ml_api_base_url() !== '' && function_exists('curl_init');
}

/**
 * Sends a POST JSON request to the Render FastAPI ML service.
 * Returns decoded associative array on HTTP 200, or null on failure.
 */
function ml_api_post(string $path, array $payload, int $timeoutSec = 45, ?string &$errorOut = null): ?array
{
    $base = ml_api_base_url();
    if ($base === '') {
        $errorOut = 'ML_API_URL is not configured in config.php.';
        return null;
    }
    if (!function_exists('curl_init')) {
        $errorOut = 'PHP cURL extension is unavailable.';
        return null;
    }

    $url = $base . '/' . ltrim($path, '/');
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    $key = ml_api_key();
    if ($key !== '') {
        $headers[] = 'X-API-Key: ' . $key;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSec),
        CURLOPT_TIMEOUT        => $timeoutSec,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $raw = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        $errorOut = 'ML API request failed: ' . ($curlErr ?: 'network error');
        return null;
    }

    $decoded = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
        $detail = is_array($decoded) ? ($decoded['detail'] ?? $decoded['message'] ?? '') : '';
        $errorOut = 'ML API HTTP ' . $httpCode . ($detail ? ': ' . $detail : '');
        return null;
    }

    return $decoded;
}

/**
 * Builds combined training samples from fuel_reading_history (simulated/logged)
 * and trip_segments (real GPS segments with derived speed).
 */
function ml_build_training_rows(PDO $pdo, int $userId, int $deviceId, float $tankLiters): array
{
    $rows = [];

    try {
        $stmtA = $pdo->prepare("
            SELECT fuel_percentage, segment_distance_km AS distance_km,
                   average_speed_kmh, stop_count, consumption_rate
            FROM fuel_reading_history
            WHERE user_id = ? AND device_id = ?
              AND segment_distance_km > 0 AND consumption_rate > 0
            ORDER BY id DESC LIMIT 300
        ");
        $stmtA->execute([$userId, $deviceId]);
        foreach ($stmtA->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'fuel_percentage'   => (float)$r['fuel_percentage'],
                'distance_km'       => (float)$r['distance_km'],
                'average_speed_kmh' => (float)$r['average_speed_kmh'],
                'stop_count'        => (int)$r['stop_count'],
                'consumption_rate'  => (float)$r['consumption_rate'],
            ];
        }
    } catch (Throwable $e) { /* table optional */ }

    try {
        $stmtB = $pdo->prepare("
            SELECT fuel_percentage, distance_km, consumption_pct_per_km, created_at
            FROM trip_segments
            WHERE user_id = ? AND device_id = ?
              AND distance_km IS NOT NULL AND distance_km >= 0.05
              AND consumption_pct_per_km IS NOT NULL AND consumption_pct_per_km > 0
            ORDER BY id DESC LIMIT 300
        ");
        $stmtB->execute([$userId, $deviceId]);
        $segRows = array_reverse($stmtB->fetchAll(PDO::FETCH_ASSOC));

        $prevTs = null;
        foreach ($segRows as $s) {
            $ts = strtotime($s['created_at']);
            $dist = (float)$s['distance_km'];
            $speed = 30.0;
            if ($prevTs !== null && $ts > $prevTs) {
                $dtHours = ($ts - $prevTs) / 3600.0;
                $speed = min(120.0, max(1.0, $dist / $dtHours));
            }
            $prevTs = $ts;

            $rateLPerKm = ((float)$s['consumption_pct_per_km'] / 100.0) * $tankLiters;
            if ($rateLPerKm >= 0.010 && $rateLPerKm <= 0.080) {
                $rows[] = [
                    'fuel_percentage'   => max(0.0, min(100.0, (float)$s['fuel_percentage'])),
                    'distance_km'       => round($dist, 4),
                    'average_speed_kmh' => round($speed, 2),
                    'stop_count'        => ($speed < 10.0) ? 1 : 0,
                    'consumption_rate'  => round($rateLPerKm, 5),
                ];
            }
        }
    } catch (Throwable $e) { /* ignore */ }

    return $rows;
}

/**
 * Fetches baseline station prices & history, runs ARIMA on Render,
 * and saves the resulting forecasts into fuel_forecasts + fuel_price_trends.
 */
function ml_run_and_save_price_forecast(PDO $pdo, ?int $updatedByUserId = null): array
{
    if (!ml_api_is_configured()) {
        return ['success' => false, 'status' => 503, 'message' => 'ML_API_URL is not configured yet in config.php.'];
    }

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
        return ['success' => false, 'status' => 502, 'message' => $err ?: 'Failed to run ARIMA forecast on Render.'];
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
            $updatedByUserId,
        ]);
    }
    $pdo->commit();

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
        // Optional table — ignore if not present
    }

    return [
        'success'     => true,
        'status'      => 200,
        'message'     => 'ARIMA forecast updated from ' . ($mlRes['data_source'] ?? 'online market data') . '.',
        'algorithm'   => $mlRes['algorithm'] ?? 'ARIMA',
        'data_source' => $mlRes['data_source'] ?? 'internet',
        'forecasts'   => $mlRes['forecasts'],
    ];
}
