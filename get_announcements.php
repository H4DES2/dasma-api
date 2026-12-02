<?php
require_once __DIR__ . '/config.php';
header("Content-Type: application/json; charset=UTF-8");

date_default_timezone_set('Asia/Manila');

// Fetch the latest 15 announcements
$announcements = [];

try {
    $query = "SELECT id, title, message, image_path, created_at FROM announcements ORDER BY created_at DESC LIMIT 15";
    $stmt = $pdo->query($query);

    while ($row = $stmt->fetch()) {
        $row['created_at'] = date('M d, Y - h:i A', strtotime($row['created_at']));
        $row['image_path'] = $row['image_path'] ?? '';
        $announcements[] = $row;
    }

    echo json_encode([
        'success' => true,
        'data' => $announcements
    ]);
} catch (PDOException $e) {
    error_log('get_announcements: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Failed to fetch announcements.',
        'data' => []
    ]);
}

exit();