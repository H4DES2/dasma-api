<?php
require_once 'config.php';

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$user_id      = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
$broadcast_id = isset($_POST['broadcast_id']) ? (int)$_POST['broadcast_id'] : 0;

if ($user_id > 0 && $broadcast_id > 0) {
    try {
        // Ensure column exists
        $pdo->exec("ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS dismissed_broadcast_id INT DEFAULT 0");

        // Update profile
        $stmt = $pdo->prepare("UPDATE user_profiles SET dismissed_broadcast_id = ? WHERE user_id = ?");
        $stmt->execute([$broadcast_id, $user_id]);

        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        error_log('dismiss_broadcast: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Failed to dismiss broadcast']);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
}
?>