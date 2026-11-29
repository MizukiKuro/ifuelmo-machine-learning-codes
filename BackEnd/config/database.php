<?php
// ============================================================
// File: config/database.php
// V4 — points at fuel_finderv4, no auto-bootstrap (import schema.sql)
// Timezone: Asia/Manila (UTC+8) enforced at PHP and MySQL session level
// ============================================================

// Philippines timezone — affects all date()/strtotime()/DateTime calls
date_default_timezone_set('Asia/Manila');

$host     = 'sql301.infinityfree.com';
$dbname   = 'if0_43515587_ifuelmov1';
$username = 'if0_43515587';
$password = 'oMhYrBgAas';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );

    // Force MySQL session timezone to Philippine Time (UTC+8, no DST)
    $pdo->exec("SET time_zone = '+08:00'");

} catch (PDOException $e) {
    error_log('DB connect failed: ' . $e->getMessage());
    http_response_code(500);
    die("Database connection failed. Please verify config/database.php and that schema.sql has been imported.");
}

/**
 * Returns a cached settings row (key→value).
 * If a required table is missing, returns the fallback — never throws.
 */
function db_setting(PDO $pdo, string $key, $default = null)
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach ($pdo->query("SELECT key_name, value FROM settings") as $r) {
                $cache[$r['key_name']] = $r['value'];
            }
        } catch (Throwable $e) {
            // settings table missing — fall through to defaults
        }
    }
    return array_key_exists($key, $cache) ? $cache[$key] : $default;
}

require_once __DIR__ . '/../includes/thingspeak.php';
require_once __DIR__ . '/../includes/session_guard.php';
if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
    enforce_active_session($pdo);
}

/**
 * Returns the registered motorcycle tank capacity for a user,
 * falling back to the global default_tank_liters setting.
 */
function user_tank_liters(PDO $pdo, int $userId): float
{
    try {
        $stmt = $pdo->prepare("SELECT tankCapacity FROM motorcycles WHERE userID = ? LIMIT 1");
        $stmt->execute([$userId]);
        $tank = $stmt->fetchColumn();
        if ($tank !== false && (float)$tank > 0) {
            return (float)$tank;
        }
    } catch (Throwable $e) {
        // Fall through to default setting if motorcycles lookup fails
    }
    return (float) db_setting($pdo, 'default_tank_liters', 4.2);
}