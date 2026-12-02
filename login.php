<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';
header("Content-Type: application/json; charset=UTF-8");

// Separate table for mobile app rate limiting (leaves web portal's login_attempts alone)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_login_rate_limits (
        id SERIAL PRIMARY KEY,
        ip_address VARCHAR(45) NOT NULL,
        username VARCHAR(100) NOT NULL,
        attempt_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ip_time ON app_login_rate_limits (ip_address, attempt_time)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_time ON app_login_rate_limits (username, attempt_time)");
} catch (PDOException $e) {
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error: " . $e->getMessage()
    ]);
    exit();
}

$inputData = $_POST;
if (empty($inputData)) {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (is_array($json)) {
        $inputData = $json;
    }
}

$username = trim($inputData['username'] ?? '');
$password = $inputData['password'] ?? '';

if (empty($username) || empty($password)) {
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Username and password required"
    ]);
    exit();
}

// Client IP detection
$ip_address = $_SERVER['HTTP_CF_CONNECTING_IP'] 
    ?? $_SERVER['HTTP_X_FORWARDED_FOR'] 
    ?? $_SERVER['REMOTE_ADDR'] 
    ?? '0.0.0.0';
$ip_address = trim(explode(',', $ip_address)[0]);

function record_app_failed_attempt(PDO $pdo, $ip, $user) {
    try {
        $stmt = $pdo->prepare("INSERT INTO app_login_rate_limits (ip_address, username) VALUES (?, ?)");
        $stmt->execute([$ip, $user]);
    } catch (PDOException $e) {
        // Ignore rate-limit logging errors
    }
}

try {
    // 1. Check Rate Limit (5 failed attempts per 15 minutes)
    $rate_stmt = $pdo->prepare("
        SELECT COUNT(*) as failed_attempts 
        FROM app_login_rate_limits 
        WHERE (ip_address = ? OR LOWER(username) = LOWER(?)) 
          AND attempt_time >= (NOW() - INTERVAL '15 MINUTE')
    ");
    $rate_stmt->execute([$ip_address, $username]);
    $rate_res = $rate_stmt->fetch();

    if (($rate_res['failed_attempts'] ?? 0) >= 5) {
        http_response_code(429);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "message" => "Too many failed login attempts. Please wait 15 minutes before trying again."
        ]);
        exit();
    }

    $stmt = $pdo->prepare("SELECT id, username, password, first_name, last_name, role FROM users WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?) LIMIT 1");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch();

    if ($user) {
        if (password_verify($password, $user['password'])) {
            // Clear failed attempts on success
            $clear_stmt = $pdo->prepare("DELETE FROM app_login_rate_limits WHERE ip_address = ? OR LOWER(username) = LOWER(?)");
            $clear_stmt->execute([$ip_address, $username]);

            $rawRole = strtolower(trim($user['role'] ?? ''));
            $cleanRole = 'citizen';
            if (strpos($rawRole, 'responder') !== false) {
                $cleanRole = 'responder';
            } elseif (strpos($rawRole, 'superadmin') !== false) {
                $cleanRole = 'superadmin';
            } elseif (strpos($rawRole, 'admin') !== false) {
                $cleanRole = 'admin';
            }

            echo json_encode([
                "status" => "success",
                "success" => true,
                "message" => "Login successful!",
                "role" => $cleanRole,
                "id" => (string)$user['id'],
                "username" => $user['username'],
                "fname" => $user['first_name'] ?? '',
                "lname" => $user['last_name'] ?? '',
                "user" => [
                    "id" => (string)$user['id'],
                    "username" => $user['username'],
                    "fname" => $user['first_name'] ?? '',
                    "lname" => $user['last_name'] ?? '',
                    "role" => $cleanRole,
                    "is_verified" => 1
                ]
            ]);
        } else {
            record_app_failed_attempt($pdo, $ip_address, $username);
            echo json_encode([
                "status" => "error",
                "success" => false,
                "message" => "Invalid password"
            ]);
        }
    } else {
        record_app_failed_attempt($pdo, $ip_address, $username);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "message" => "User not found"
        ]);
    }
} catch (PDOException $e) {
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error: " . $e->getMessage()
    ]);
}