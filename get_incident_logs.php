<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once 'config.php';

$raw_id = $_REQUEST['incident_id'] ?? $_REQUEST['id'] ?? null;

if ($raw_id === null || !is_numeric($raw_id)) {
    echo json_encode(["success" => false, "logs" => [], "message" => "Valid incident_id required."]);
    exit();
}

$incident_id = (int)$raw_id;

try {
    $stmt = $pdo->prepare("SELECT id, incident_id, user_id, log_message, created_at FROM incident_logs WHERE incident_id = ? ORDER BY created_at ASC");
    $stmt->execute([$incident_id]);

    $logs = [];
    while ($row = $stmt->fetch()) {
        if (!empty($row['created_at'])) {
            $row['created_at'] = date("M d, Y - h:i A", strtotime($row['created_at']));
        }
        $logs[] = $row;
    }

    echo json_encode(["success" => true, "logs" => $logs]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "logs" => [], "message" => "Failed to fetch incident logs."]);
}
?>
