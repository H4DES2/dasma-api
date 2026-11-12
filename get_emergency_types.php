<?php
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json');

require_once 'config.php';

// Hazard rows with ids and base severity (empty if the triage migration has not been run yet).
$itemsByType = [];
try {
    $ir = $conn->query(
        "SELECT id, type_id, name, base_level
           FROM emergency_incidents
          WHERE status = 'active'
          ORDER BY type_id, sort_order, id"
    );
    if ($ir) {
        while ($row = $ir->fetch_assoc()) {
            $itemsByType[(int)$row['type_id']][] = [
                'id'         => (int)$row['id'],
                'name'       => $row['name'],
                'base_level' => (int)$row['base_level'],
            ];
        }
    }
} catch (Throwable $e) {
    $itemsByType = [];
}

$types = [];
$res = $conn->query("SELECT id, name, icon, incidents FROM emergency_types WHERE status = 'active' ORDER BY name ASC");

if ($res) {
    while ($row = $res->fetch_assoc()) {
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
}

echo json_encode(['success' => true, 'data' => $types]);
$conn->close();
