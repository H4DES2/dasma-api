<?php
// Clear any accidental output or BOM before sending JSON
while (ob_get_level() > 0) { 
    ob_end_clean(); 
}

// 1. CORS Headers & Preflight Handling for Web & Mobile
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 2. Safe Config Include (Matches update_profile.php)
if (file_exists(__DIR__ . '/php/config.php')) {
    require_once __DIR__ . '/php/config.php';
} elseif (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
} elseif (file_exists(__DIR__ . '/../php/config.php')) {
    require_once __DIR__ . '/../php/config.php';
} else {
    echo json_encode(["success" => false, "message" => "Database config file not found."]);
    exit();
}

// Auto-create API rate limiting table if missing using the unified schema
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS api_rate_limits (
        id SERIAL PRIMARY KEY,
        identifier VARCHAR(64) NOT NULL,
        identifier_type VARCHAR(10) NOT NULL CHECK (identifier_type IN ('ip', 'user')),
        endpoint VARCHAR(50) NOT NULL,
        request_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rate_lookup ON api_rate_limits (identifier, identifier_type, endpoint, request_time)");
} catch (PDOException $e) {
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
    exit();
}

// Extract Client IP
$ip_address = $_SERVER['HTTP_CF_CONNECTING_IP'] 
    ?? $_SERVER['HTTP_X_FORWARDED_FOR'] 
    ?? $_SERVER['REMOTE_ADDR'] 
    ?? '0.0.0.0';
$ip_address = trim(explode(',', $ip_address)[0]);

// 2. Rate Limit Guard: Max 60 requests per minute per IP for this endpoint
$endpoint_tag = 'get_profile';
try {
    $rate_stmt = $pdo->prepare("
        SELECT COUNT(*) as req_count 
        FROM api_rate_limits 
        WHERE identifier = ? 
          AND identifier_type = 'ip'
          AND endpoint = ? 
          AND request_time >= (NOW() - INTERVAL '1 MINUTE')
    ");
    $rate_stmt->execute([$ip_address, $endpoint_tag]);
    $rate_res = $rate_stmt->fetch();

    if (($rate_res['req_count'] ?? 0) >= 60) {
        http_response_code(429);
        echo json_encode([
            "success" => false,
            "message" => "Rate limit exceeded. Please wait a minute before requesting profile data again."
        ]);
        exit();
    }

    // Log this valid request
    $log_stmt = $pdo->prepare("INSERT INTO api_rate_limits (identifier, identifier_type, endpoint) VALUES (?, 'ip', ?)");
    $log_stmt->execute([$ip_address, $endpoint_tag]);
} catch (PDOException $e) {
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
    exit();
}

// 3. Fetch Profile Data (Supports POST, GET, and JSON body)
$input = json_decode(file_get_contents('php://input'), true);
$raw_id = $_POST['id'] ?? $_GET['id'] ?? $_POST['user_id'] ?? $_GET['user_id'] ?? $input['id'] ?? $input['user_id'] ?? null;

if ($raw_id !== null && $raw_id !== '') {
    try {
        $sql = "SELECT 
                    u.id, 
                    u.first_name, 
                    u.last_name, 
                    u.username, 
                    COALESCE(u.barangay, 'City of Dasmariñas') AS barangay, 
                    COALESCE(u.department, '') AS department, 
                    COALESCE(u.is_online, 0) AS is_online,
                    COALESCE(p.profile_photo, '') AS profile_photo,
                    COALESCE(p.phone_number, '') AS phone_number,
                    COALESCE(p.theme, 'light') AS theme,
                    COALESCE(p.font_size, '16px') AS font_size 
                FROM users u
                LEFT JOIN user_profiles p ON u.id = p.user_id
                WHERE " . (is_numeric($raw_id) ? "u.id = ?" : "LOWER(u.username) = LOWER(?)") . "
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $param = is_numeric($raw_id) ? (int)$raw_id : $raw_id;
        $stmt->execute([$param]);
        $user = $stmt->fetch();

        if ($user) {
            echo json_encode([
                "success" => true,
                "id" => (int)$user['id'],
                "username" => $user['username'],
                "first_name" => $user['first_name'],
                "last_name" => $user['last_name'],
                "barangay" => $user['barangay'],           
                "department" => $user['department'],
                "is_online" => (int)$user['is_online'],
                "profile_photo" => $user['profile_photo'], 
                "phone_number" => $user['phone_number'],
                "theme" => $user['theme'],                
                "font_size" => $user['font_size'],
                "profile" => $user
            ]);
        } else {
            echo json_encode(["success" => false, "message" => "User not found."]);
        }
    } catch (PDOException $e) {
        echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
    }
} else {
    echo json_encode(["success" => false, "message" => "Invalid request. Missing ID or username."]);
}