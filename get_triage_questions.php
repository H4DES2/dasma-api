<?php
/**
 * Returns every active triage question once, plus which questions each incident shows.
 *
 * {
 *   "success": true,
 *   "questions": [ { "id": 5, "text": "...", "unsure_level": 2,
 *                    "options": [ { "id": 11, "label": "...", "level": 0 } ] } ],
 *   "incident_questions": { "12": [5, 9, 14] }     // incident id -> question ids, in display order
 * }
 *
 * Levels: 0 = no escalation, 1 = Minor, 2 = Major, 3 = Critical.
 * The app uses the levels only for a live preview; the server recalculates on submit.
 */
header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json');
header('Cache-Control: no-cache');

require_once 'config.php';

try {
    $questions = [];   // id => question (already in display order)
    $res = $conn->query(
        "SELECT id, question_text, unsure_level
           FROM triage_questions
          WHERE status = 'active'
          ORDER BY sort_order, id"
    );
    while ($r = $res->fetch_assoc()) {
        $questions[(int)$r['id']] = [
            'id'           => (int)$r['id'],
            'text'         => $r['question_text'],
            'unsure_level' => (int)$r['unsure_level'],
            'options'      => [],
        ];
    }

    $res = $conn->query("SELECT id, question_id, label, level FROM triage_options ORDER BY question_id, sort_order, id");
    while ($r = $res->fetch_assoc()) {
        $qid = (int)$r['question_id'];
        if (isset($questions[$qid])) {
            $questions[$qid]['options'][] = [
                'id'    => (int)$r['id'],
                'label' => $r['label'],
                'level' => (int)$r['level'],
            ];
        }
    }
    // A question nobody can answer is useless; hide it.
    foreach ($questions as $qid => $q) {
        if (count($q['options']) === 0) unset($questions[$qid]);
    }
    $order = array_flip(array_keys($questions));

    $global = [];
    $byType = [];
    $byInc  = [];
    $res = $conn->query("SELECT question_id, type_id, incident_id FROM triage_question_links");
    while ($r = $res->fetch_assoc()) {
        $qid = (int)$r['question_id'];
        if (!isset($questions[$qid])) continue;
        if ($r['incident_id'] !== null)   $byInc[(int)$r['incident_id']][$qid] = true;
        elseif ($r['type_id'] !== null)   $byType[(int)$r['type_id']][$qid] = true;
        else                              $global[$qid] = true;
    }

    $map = [];
    $res = $conn->query("SELECT id, type_id FROM emergency_incidents WHERE status = 'active'");
    while ($r = $res->fetch_assoc()) {
        $iid = (int)$r['id'];
        $tid = (int)$r['type_id'];
        $ids = $global + ($byType[$tid] ?? []) + ($byInc[$iid] ?? []);
        $qids = array_keys($ids);
        usort($qids, fn($a, $b) => $order[$a] <=> $order[$b]);
        if ($qids) $map[(string)$iid] = $qids;
    }

    echo json_encode([
        'success'            => true,
        'questions'          => array_values($questions),
        'incident_questions' => (object)$map,
    ]);
} catch (Throwable $e) {
    // Tables not created yet, or a database problem: the app falls back to its built-in rules.
    http_response_code(200);
    echo json_encode(['success' => false, 'message' => 'Triage questions unavailable.']);
}
$conn->close();
