<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';

try {
    $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS responder_lat DOUBLE PRECISION NULL");
    $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS responder_lng DOUBLE PRECISION NULL");
    $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS responder_heading DOUBLE PRECISION DEFAULT 0");
    $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS location_updated_at TIMESTAMP NULL");

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = $_POST;
        if (empty($input)) {
            $json = json_decode(file_get_contents('php://input'), true);
            if (is_array($json)) $input = $json;
        }

        $userId  = (int)($input['user_id'] ?? $input['id'] ?? 0);
        $lat     = isset($input['latitude']) ? (float)$input['latitude'] : null;
        $lng     = isset($input['longitude']) ? (float)$input['longitude'] : null;
        $heading = isset($input['heading']) ? (float)$input['heading'] : 0.0;

        if ($userId <= 0 || $lat === null || $lng === null) {
            echo json_encode(["success" => false, "message" => "user_id, latitude, and longitude are required."]);
            exit();
        }

        $stmt = $pdo->prepare("
            UPDATE users
            SET responder_lat = ?, responder_lng = ?, responder_heading = ?, location_updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $stmt->execute([$lat, $lng, $heading, $userId]);

        echo json_encode(["success" => true, "message" => "Responder location updated."]);
        exit();
    }

    // GET: Fetch incident coordinates + assigned responder's live GPS
    $incidentId = isset($_GET['incident_id']) ? (int)$_GET['incident_id'] : 0;
    $deptParam  = trim($_GET['department'] ?? '');

    $incidentData = null;
    if ($incidentId > 0) {
        $iStmt = $pdo->prepare("SELECT id, latitude, longitude, assigned_to, status FROM incidents WHERE id = ? LIMIT 1");
        $iStmt->execute([$incidentId]);
        $inc = $iStmt->fetch();
        if ($inc) {
            $incidentData = [
                "id" => (int)$inc['id'],
                "latitude" => $inc['latitude'] !== null ? (float)$inc['latitude'] : null,
                "longitude" => $inc['longitude'] !== null ? (float)$inc['longitude'] : null,
                "assigned_to" => $inc['assigned_to'] ?? '',
                "status" => $inc['status'] ?? '',
            ];
            if ($deptParam === '' && !empty($inc['assigned_to'])) {
                $deptParam = trim($inc['assigned_to']);
            }
        }
    }

    $responderData = null;
    $rSql = "
        SELECT id, first_name, last_name, department, responder_lat, responder_lng, responder_heading, location_updated_at
        FROM users
        WHERE role ILIKE '%responder%'
          AND responder_lat IS NOT NULL
          AND responder_lng IS NOT NULL
          AND (? = '' OR department ILIKE ?)
        ORDER BY location_updated_at DESC NULLS LAST
        LIMIT 1
    ";
    $rStmt = $pdo->prepare($rSql);
    $rStmt->execute([$deptParam, $deptParam]);
    $resp = $rStmt->fetch();

    if ($resp) {
        $responderData = [
            "id" => (int)$resp['id'],
            "name" => trim(($resp['first_name'] ?? '') . ' ' . ($resp['last_name'] ?? '')),
            "department" => $resp['department'] ?? 'Rescue Unit',
            "latitude" => (float)$resp['responder_lat'],
            "longitude" => (float)$resp['responder_lng'],
            "heading" => (float)($resp['responder_heading'] ?? 0),
            "updated_at" => $resp['location_updated_at'] ?? null,
        ];
    }

    echo json_encode([
        "success" => true,
        "incident" => $incidentData,
        "responder" => $responderData,
    ]);
} catch (PDOException $e) {
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
}
