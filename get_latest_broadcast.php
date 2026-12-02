<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once 'config.php';

$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : (isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0);

// Check if user has already dismissed an alert
$user_dismissed_id = 0;
try {
    if ($user_id > 0) {
        // Ensure column exists to prevent fatal errors
        $chk = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'user_profiles' AND column_name = 'dismissed_broadcast_id' LIMIT 1");
        if ($chk && $chk->fetchColumn()) {
            $stmt_u = $pdo->prepare("SELECT dismissed_broadcast_id FROM user_profiles WHERE user_id = ?");
            $stmt_u->execute([$user_id]);
            $res_u = $stmt_u->fetch();
            $user_dismissed_id = (int)($res_u['dismissed_broadcast_id'] ?? 0);
        }
    }

    // Fetch the single most recent ACTIVE broadcast
    $sql = "SELECT id, title, message, severity, created_at FROM broadcasts WHERE is_active = 1 ORDER BY id DESC LIMIT 1";
    $stmt = $pdo->query($sql);
    $alert = $stmt ? $stmt->fetch() : false;

    if ($alert) {
        // If the active broadcast matches the dismissed ID recorded for this user, do not return it
        if ($user_dismissed_id > 0 && (int)$alert['id'] === $user_dismissed_id) {
            echo json_encode(["success" => false, "message" => "Broadcast already dismissed by user"]);
        } else {
            echo json_encode(["success" => true, "alert" => $alert]);
        }
    } else {
        echo json_encode(["success" => false, "message" => "No active broadcasts found"]);
    }
} catch (PDOException $e) {
    error_log('get_latest_broadcast: ' . $e->getMessage());
    echo json_encode(["success" => false, "message" => "Database error"]);
}
?>