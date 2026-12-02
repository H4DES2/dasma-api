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

// Grab the user ID from the app
$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

if ($user_id > 0) {
    try {
        $sql = "SELECT id, incident_type, barangay, severity, status, image_path, created_at, admin_remarks 
                FROM incidents 
                WHERE reported_by = ? 
                ORDER BY created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$user_id]);

        $history = [];
        while ($row = $stmt->fetch()) {
            $row['created_at'] = date('M d, Y - h:i A', strtotime($row['created_at']));
            $row['image_path'] = $row['image_path'] ?? '';
            $history[] = $row;
        }

        echo json_encode(['success' => true, 'history' => $history]);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
}

exit();
?>