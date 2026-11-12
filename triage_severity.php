<?php
/**
 * Server-side severity calculation for incident reports.
 * Put this file next to api_submit_incident.php (the folder that holds config.php).
 *
 * Levels: 1 = Minor, 2 = Major, 3 = Critical.
 *
 *   level = max( incident base level,
 *                level of each chosen option,
 *                "unsure" level of each linked question left unanswered )
 *   then the reporter's free-text description can only raise it (same rules as the app).
 */

if (!function_exists('triageLevelName')) {
    function triageLevelName(int $level): string {
        return [1 => 'Minor', 2 => 'Major', 3 => 'Critical'][max(1, min(3, $level))];
    }
}

if (!function_exists('triageResolveIncidentId')) {
    /** Find the incident id from a "Type - Sub-type" string (used when the app sends no id). */
    function triageResolveIncidentId(mysqli $conn, string $incidentType): int {
        $parts = explode(' - ', $incidentType, 2);
        if (count($parts) !== 2) return 0;
        $type = trim($parts[0]);
        $name = trim($parts[1]);
        $st = $conn->prepare(
            "SELECT ei.id FROM emergency_incidents ei
               JOIN emergency_types t ON t.id = ei.type_id
              WHERE t.name = ? AND ei.name = ? LIMIT 1"
        );
        $st->bind_param('ss', $type, $name);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        return $row ? (int)$row['id'] : 0;
    }
}

if (!function_exists('triageApplyDescription')) {
    /** The description can only raise severity. Mirrors the keyword rules in the app. */
    function triageApplyDescription(int $level, string $description): int {
        // The app puts "[Street: ...]" in front of the text; street names must not trigger keywords.
        $text = preg_replace('/^\[Street:[^\]]*\]\s*/u', '', $description);
        $text = strtolower(trim((string)$text));
        if ($text === '' || $level >= 3) return $level;

        foreach (['trapped', 'dead', 'unconscious', 'explosion', 'severe bleeding', 'unresponsive', 'gun', 'weapon', 'hostage'] as $k) {
            if (strpos($text, $k) !== false) return 3;
        }
        if ($level === 1) {
            foreach (['fire', 'injury', 'accident', 'flood', 'smoke'] as $k) {
                if (strpos($text, $k) !== false) return 2;
            }
        }
        return $level;
    }
}

if (!function_exists('triageComputeSeverity')) {
    /**
     * Returns ['level','severity','answers','unanswered'] or null when the incident id is unknown.
     * Options that do not belong to a question linked to this incident are ignored.
     */
    function triageComputeSeverity(mysqli $conn, int $incidentId, array $optionIds): ?array {
        $st = $conn->prepare("SELECT type_id, base_level FROM emergency_incidents WHERE id = ?");
        $st->bind_param('i', $incidentId);
        $st->execute();
        $inc = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$inc) return null;

        $typeId = (int)$inc['type_id'];
        $st = $conn->prepare(
            "SELECT DISTINCT q.id, q.unsure_level
               FROM triage_questions q
               JOIN triage_question_links l ON l.question_id = q.id
              WHERE q.status = 'active'
                AND (l.incident_id = ? OR (l.incident_id IS NULL AND l.type_id = ?) OR (l.incident_id IS NULL AND l.type_id IS NULL))"
        );
        $st->bind_param('ii', $incidentId, $typeId);
        $st->execute();
        $linked = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $linked[(int)$r['id']] = (int)$r['unsure_level'];
        }
        $st->close();

        $answered = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $optionIds), fn($v) => $v > 0)));
        if ($ids && $linked) {
            $in = implode(',', $ids); // integers only
            $res = $conn->query(
                "SELECT o.question_id, o.level, o.label, q.question_text
                   FROM triage_options o JOIN triage_questions q ON q.id = o.question_id
                  WHERE o.id IN ($in)"
            );
            foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
                $qid = (int)$r['question_id'];
                if (!isset($linked[$qid])) continue;
                $lvl = (int)$r['level'];
                if (!isset($answered[$qid]) || $lvl > $answered[$qid]['level']) {
                    $answered[$qid] = ['question' => $r['question_text'], 'answer' => $r['label'], 'level' => $lvl];
                }
            }
        }

        $level = max(1, (int)$inc['base_level']);
        $unanswered = 0;
        foreach ($linked as $qid => $unsure) {
            if (isset($answered[$qid])) {
                $level = max($level, $answered[$qid]['level']);
            } else {
                $level = max($level, $unsure);
                $unanswered++;
            }
        }
        $level = min(3, $level);

        return [
            'level'      => $level,
            'severity'   => triageLevelName($level),
            'answers'    => array_values($answered),
            'unanswered' => $unanswered,
        ];
    }
}
