<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once 'config.php';

// 1. Get and sanitize data from the Admin Dashboard request
$incident_id = isset($_POST['incident_id']) ? (int)$_POST['incident_id'] : null; //[cite: 25]
$team_name   = isset($_POST['team_name']) ? trim($_POST['team_name']) : null;     //[cite: 25]
$remarks     = isset($_POST['admin_remarks']) ? trim($_POST['admin_remarks']) : ''; //[cite: 25]
$admin_id    = isset($_POST['admin_id']) ? (int)$_POST['admin_id'] : 1; // Fallback to Superadmin ID

if (!$incident_id || empty($team_name)) {
    echo json_encode(["success" => false, "message" => "Missing incident ID or Team Name"]); //[cite: 25]
    exit();
}

$pdo->beginTransaction();

try {
    // 2. Update the incident record: Set team, change status to 'dispatched', verify flag
    $sql = "UPDATE incidents 
            SET assigned_to = ?, 
                status = 'dispatched', 
                admin_remarks = ?,
                is_verified = 1
            WHERE id = ?";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$team_name, $remarks, $incident_id]);

    // 3. Update the response team's operational readiness in response_teams
    $sql_team = "UPDATE response_teams 
                 SET status = 'deployed', 
                     current_incident_id = ? 
                 WHERE team_name = ?";
    $stmt_team = $pdo->prepare($sql_team);
    $stmt_team->execute([$incident_id, $team_name]);

    // 4. Log the dispatch event to incident_logs for audit compliance
    $log_message = "DISPATCH ORDER: Dispatched [{$team_name}] to the incident.";
    if (!empty($remarks)) {
        $log_message .= " Remarks: " . $remarks;
    }

    $sql_log = "INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)";
    $stmt_log = $pdo->prepare($sql_log);
    $stmt_log->execute([$incident_id, $admin_id, $log_message]);

    $pdo->commit();

    echo json_encode([
        "success" => true, 
        "message" => "Incident #$incident_id successfully assigned to $team_name and unit status marked as deployed."
    ]);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(["success" => false, "message" => "Dispatch failed: " . $e->getMessage()]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(["success" => false, "message" => "Dispatch failed: " . $e->getMessage()]);
}
?>