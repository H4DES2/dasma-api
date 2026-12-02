<?php
error_reporting(E_ALL); 
ini_set('display_errors', 0);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

register_shutdown_function(function() {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        http_response_code(500);
        echo json_encode(["success" => false, "jobs" => [], "message" => "Fatal PHP Error: " . $error['message']]);
        exit;
    }
});

require_once 'config.php';

$responder_id = $_POST['id'] ?? $_GET['id'] ?? null;

if (!$responder_id) {
    echo json_encode(["success" => false, "jobs" => [], "message" => "No Responder ID provided"]);
    exit();
}

try {
    $user_sql = "SELECT department FROM users WHERE id = ?";
    $stmt1 = $pdo->prepare($user_sql);
    $stmt1->execute([(int)$responder_id]);
    $user_data = $stmt1->fetch();
    
    if (!$user_data) {
        throw new Exception("Responder account not found.");
    }

    $my_team = trim($user_data['department'] ?? '');

    if (empty($my_team)) {
        echo json_encode(["success" => true, "team_name" => "Unassigned", "jobs" => [], "message" => "Account is not assigned to a team."]);
        exit();
    }

    $sql = "SELECT 
                i.*, i.backup_requested, 
                u.first_name AS reporter_fname, 
                u.last_name AS reporter_lname,
                (SELECT phone_number FROM user_profiles WHERE user_id = u.id LIMIT 1) AS reporter_phone,
                (SELECT log_message FROM incident_logs WHERE incident_id = i.id ORDER BY created_at ASC LIMIT 1) AS latest_log
            FROM incidents i 
            LEFT JOIN users u ON i.reported_by = u.id 
            WHERE i.assigned_to ILIKE ? 
            AND i.status IN ('active', 'dispatched', 'on-scene')
            ORDER BY i.created_at DESC";

    $stmt2 = $pdo->prepare($sql);
    $stmt2->execute(['%' . $my_team . '%']);

    $jobs = [];
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https" : "http";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    while ($row = $stmt2->fetch()) {
        $row['image_url'] = !empty($row['image_path']) ? $scheme . '://' . $host . '/' . ltrim($row['image_path'], '/') : null;
        $jobs[] = $row;
    }

    $json_output = json_encode([
        "success" => true,
        "team_name" => $my_team,
        "jobs" => $jobs
    ], JSON_INVALID_UTF8_SUBSTITUTE);

    if ($json_output === false) {
        throw new Exception("JSON Encoding Failed: " . json_last_error_msg());
    }
    
    echo $json_output;

} catch (Throwable $e) {
    echo json_encode(["success" => false, "jobs" => [], "message" => "Server Error: " . $e->getMessage()]);
}
?>