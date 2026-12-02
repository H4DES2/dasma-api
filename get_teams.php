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

$teams = [];
try {
    $checkStmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?");
    $checkStmt->execute(['response_teams']);

    if ($checkStmt->fetchColumn()) {
        // Left join users table to compute responder counts and member names per unit
        $query = "
            SELECT 
                rt.id, 
                rt.team_name, 
                rt.team_type, 
                COALESCE(rt.assigned_barangay, 'City-Wide') AS assigned_barangay, 
                rt.status,
                COUNT(u.id) AS member_count,
                COALESCE(
                    STRING_AGG(
                        CASE WHEN u.id IS NOT NULL THEN TRIM(CONCAT(u.first_name, ' ', u.last_name)) END,
                        ', '
                    ),
                    ''
                ) AS members
            FROM response_teams rt
            LEFT JOIN users u ON (
                LOWER(TRIM(u.role)) = 'responder'
                AND (
                    LOWER(TRIM(u.department)) = LOWER(TRIM(rt.team_name))
                    OR (rt.assigned_barangay IS NOT NULL AND LOWER(TRIM(u.barangay)) = LOWER(TRIM(rt.assigned_barangay)))
                )
            )
            GROUP BY rt.id, rt.team_name, rt.team_type, rt.assigned_barangay, rt.status
            ORDER BY rt.team_name ASC
        ";
        $stmt = $pdo->query($query);

        while ($row = $stmt->fetch()) {
            $row['member_count'] = (int)$row['member_count'];
            $teams[] = $row;
        }
    }
} catch (PDOException $e) {
    error_log("get_teams.php error: " . $e->getMessage());
}

echo json_encode($teams);
exit();
?>