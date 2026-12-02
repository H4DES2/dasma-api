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

// Get the first name from the app to find their specific alerts
$fname = $_POST['fname'] ?? $_GET['fname'] ?? '';

if (empty($fname)) {
    echo json_encode(["status" => "error", "message" => "First name is required."]);
    exit();
}

try {
    $sql = "SELECT incidents.incident_type AS type, incidents.status, incidents.created_at 
            FROM incidents 
            JOIN users ON incidents.reported_by = users.id 
            WHERE users.first_name = ? 
            ORDER BY incidents.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$fname]);
    $alerts = $stmt->fetchAll();

    echo json_encode(["status" => "success", "data" => $alerts]);
} catch (PDOException $e) {
    echo json_encode(["status" => "error", "message" => "Database error: " . $e->getMessage()]);
}
?>