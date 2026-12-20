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

$inputData = $_POST;
if (empty($inputData)) {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (is_array($json)) {
        $inputData = $json;
    }
}

$biometricToken = trim($inputData['biometric_token'] ?? '');

if (empty($biometricToken)) {
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Biometric token is required."
    ]);
    exit();
}

try {
    $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS biometric_token VARCHAR(128) NULL");

    $stmt = $pdo->prepare("SELECT id, username, first_name, last_name, role, status FROM users WHERE biometric_token = ? LIMIT 1");
    $stmt->execute([$biometricToken]);
    $user = $stmt->fetch();

    if (!$user) {
        echo json_encode([
            "status" => "error",
            "success" => false,
            "message" => "Fingerprint not recognized. Please sign in with your password."
        ]);
        exit();
    }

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
        "message" => "Biometric login successful!",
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
} catch (PDOException $e) {
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error: " . $e->getMessage()
    ]);
}
