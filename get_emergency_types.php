<?php
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json');

require_once 'config.php';

// Hazard rows with ids and base severity (empty if the triage migration has not been run yet).
$itemsByType = [];
try {
    $ir = $pdo->query(
        "SELECT id, type_id, name, base_level
           FROM emergency_incidents
          WHERE status = 'active'
          ORDER BY type_id, sort_order, id"
    );
    while ($row = $ir->fetch()) {
        $itemsByType[(int)$row['type_id']][] = [
            'id'         => (int)$row['id'],
            'name'       => $row['name'],
            'base_level' => (int)$row['base_level'],
        ];
    }
} catch (Throwable $e) {
    $itemsByType = [];
}

$types = [];
try {
    $res = $pdo->query("SELECT id, name, icon, incidents FROM emergency_types WHERE status = 'active' ORDER BY name ASC");
    while ($row = $res->fetch()) {
        $incList = [];
        if (!empty($row['incidents'])) {
            $incList = array_values(array_filter(array_map('trim', explode(',', $row['incidents']))));
        }
        $types[] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'icon' => $row['icon'],
            // unchanged: plain names, so older app builds keep working
            'incidents' => $incList,
            // new: same hazards with ids, used by the triage questions
            'incident_items' => $itemsByType[(int)$row['id']] ?? []
        ];
    }
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage(), 'data' => []]);
    exit();
}

echo json_encode(['success' => true, 'data' => $types]);
