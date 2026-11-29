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
              AND distance_km IS NOT NULL AND distance_km > 0.01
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
            if ($rateLPerKm > 0 && $rateLPerKm <= 1.0) {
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
