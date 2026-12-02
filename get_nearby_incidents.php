<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once 'config.php';

// Accept both POST and GET parameters
$user_lat      = isset($_REQUEST['latitude']) ? (float)$_REQUEST['latitude'] : 0.0;
$user_lng      = isset($_REQUEST['longitude']) ? (float)$_REQUEST['longitude'] : 0.0;
$radius_meters = isset($_REQUEST['radius']) ? (int)$_REQUEST['radius'] : 5000; // Default 5km

if ($user_lat === 0.0 || $user_lng === 0.0) {
    echo json_encode(['success' => false, 'message' => 'Invalid coordinates']);
    exit();
}

// Robust query calculating distance dynamically from numeric latitude & longitude using PostGIS
$sql = "SELECT id, incident_type, severity, barangay, block, lot, phase, subdivision,
               created_at, latitude, longitude, image_path, status,
               ST_DistanceSphere(
                   ST_SetSRID(ST_MakePoint(longitude::double precision, latitude::double precision), 4326),
                   ST_SetSRID(ST_MakePoint(CAST(? AS double precision), CAST(? AS double precision)), 4326)
               ) AS distance_meters
        FROM incidents
        WHERE status NOT IN ('archived', 'rejected')
          AND latitude IS NOT NULL AND longitude IS NOT NULL
          AND latitude != 0 AND longitude != 0
          AND ST_DistanceSphere(
                  ST_SetSRID(ST_MakePoint(longitude::double precision, latitude::double precision), 4326),
                  ST_SetSRID(ST_MakePoint(CAST(? AS double precision), CAST(? AS double precision)), 4326)
              ) <= ?
        ORDER BY distance_meters ASC
        LIMIT 50";

try {
    $stmt = $pdo->prepare($sql);
    // Bind coordinates: ST_MakePoint(lng, lat)
    $stmt->execute([$user_lng, $user_lat, $user_lng, $user_lat, $radius_meters]);

    $incidents = [];
    while ($row = $stmt->fetch()) {
        $row['distance_km'] = round($row['distance_meters'] / 1000, 2);

        // Format consolidated address
        $addr_parts = array_filter([
            !empty($row['subdivision']) ? 'Subd: ' . $row['subdivision'] : '',
            !empty($row['phase'])       ? 'Ph ' . $row['phase'] : '',
            !empty($row['block'])       ? 'Blk ' . $row['block'] : '',
            !empty($row['lot'])         ? 'Lot ' . $row['lot'] : ''
        ]);

        $prefix = !empty($addr_parts) ? implode(', ', $addr_parts) . ', ' : '';
        $row['formatted_address'] = $prefix . 'Brgy. ' . $row['barangay'];

        $incidents[] = $row;
    }

    echo json_encode(['success' => true, 'data' => $incidents]);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database query failed: ' . $e->getMessage()]);
}
?>