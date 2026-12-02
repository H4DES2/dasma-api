<?php
require_once __DIR__ . '/config.php';
header("Content-Type: application/json; charset=UTF-8");

$lat = isset($_GET['latitude']) ? (float)$_GET['latitude'] : 0.0;
$lng = isset($_GET['longitude']) ? (float)$_GET['longitude'] : 0.0;

if ($lat == 0.0 || $lng == 0.0) {
    echo json_encode(['success' => false, 'barangay' => 'Unknown Location']);
    exit();
}

$sql = "
    SELECT name 
    FROM barangays 
    WHERE boundary IS NOT NULL 
    ORDER BY ST_Distance(
        ST_SetSRID(boundary, 4326),
        ST_SetSRID(ST_MakePoint(CAST(? AS double precision), CAST(? AS double precision)), 4326)
    ) ASC 
    LIMIT 1
";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$lng, $lat]);
    $row = $stmt->fetch();

    echo json_encode([
        'success' => true,
        'barangay' => $row['name'] ?? 'Zone IV'
    ]);
} catch (PDOException $e) {
    echo json_encode([
        'success' => false,
        'barangay' => 'Unknown Location',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}