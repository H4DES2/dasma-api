<?php
// Enable CORS for Vercel Web & Mobile clients
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// Handle CORS Preflight check from browsers
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';
header("Content-Type: application/json; charset=UTF-8");

// Auto-create API rate limiting table if missing
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS api_rate_limits (
        id SERIAL PRIMARY KEY,
        identifier VARCHAR(64) NOT NULL,
        identifier_type VARCHAR(10) NOT NULL CHECK (identifier_type IN ('ip', 'user')),
        endpoint VARCHAR(50) NOT NULL,
        request_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rate_lookup ON api_rate_limits (identifier, identifier_type, endpoint, request_time)");

    // Check and repair older schema variations
    $check_identifier = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public'
          AND table_name = 'api_rate_limits'
          AND column_name = 'identifier'
    ");
    if ($check_identifier && $check_identifier->fetchColumn() === false) {
        $pdo->exec("DROP TABLE api_rate_limits");
        $pdo->exec("CREATE TABLE api_rate_limits (
            id SERIAL PRIMARY KEY,
            identifier VARCHAR(64) NOT NULL,
            identifier_type VARCHAR(10) NOT NULL CHECK (identifier_type IN ('ip', 'user')),
            endpoint VARCHAR(50) NOT NULL,
            request_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rate_lookup ON api_rate_limits (identifier, identifier_type, endpoint, request_time)");
    }
} catch (PDOException $e) {
    error_log('[rate_limit_setup] ' . $e->getMessage());
}

// 1. Identify Client IP & Extract User ID
$ip_address = $_SERVER['HTTP_CF_CONNECTING_IP'] 
    ?? $_SERVER['HTTP_X_FORWARDED_FOR'] 
    ?? $_SERVER['REMOTE_ADDR'] 
    ?? '0.0.0.0';
$ip_address = trim(explode(',', $ip_address)[0]);

$raw_id      = $_POST['reported_by'] ?? $_POST['user_id'] ?? null;
$user_id_int = (is_numeric($raw_id)) ? (int)$raw_id : null;

if (!$user_id_int) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Critical Error: No User ID provided."]);
    exit();
}

// Tier A: User-Level Limit (Strict 1 report per 30 seconds cooldown per account)
$endpoint_tag = 'submit_incident';
$user_str_id  = (string)$user_id_int;

$user_rate_stmt = $pdo->prepare("
    SELECT FLOOR(EXTRACT(EPOCH FROM (NOW() - MAX(request_time)))) AS elapsed_sec 
    FROM api_rate_limits 
    WHERE identifier = ? 
      AND identifier_type = 'user' 
      AND endpoint = ?
");
$user_rate_stmt->execute([$user_str_id, $endpoint_tag]);
$rate_res = $user_rate_stmt->fetch();

$elapsed = ($rate_res && $rate_res['elapsed_sec'] !== null) ? (int)$rate_res['elapsed_sec'] : null;

if ($elapsed !== null && $elapsed < 30) {
    $remaining = 30 - $elapsed;
    http_response_code(429);
    echo json_encode([
        "success" => false,
        "message" => "Please wait {$remaining} second" . ($remaining > 1 ? "s" : "") . " before submitting another report."
    ]);
    exit();
}

// Tier B: IP-Level Limit (Max 20 requests per 60 seconds to accommodate CGNAT mobile networks)
$ip_rate_stmt = $pdo->prepare("
    SELECT COUNT(*) AS cnt 
    FROM api_rate_limits 
    WHERE identifier = ? 
      AND identifier_type = 'ip' 
      AND endpoint = ? 
      AND request_time >= (NOW() - INTERVAL '1 MINUTE')
");
$ip_rate_stmt->execute([$ip_address, $endpoint_tag]);
$ip_rate = (int)($ip_rate_stmt->fetch()['cnt'] ?? 0);

if ($ip_rate >= 20) {
    http_response_code(429);
    echo json_encode([
        "success" => false,
        "message" => "Network traffic limit reached. Please wait a moment before trying again."
    ]);
    exit();
}

// 3. Collect Payload & Validate Sanity
$incident_type = $_POST['incident_type'] ?? 'General Emergency';
$description   = isset($_POST['description']) ? trim($_POST['description']) : '';
$latitude      = isset($_POST['latitude']) ? (float)$_POST['latitude'] : 0.0;
$longitude     = isset($_POST['longitude']) ? (float)$_POST['longitude'] : 0.0;
$raw_barangay  = $_POST['barangay'] ?? 'City of Dasmariñas';

$accuracy_raw     = $_POST['accuracy_meters'] ?? null;
$accuracy_meters  = is_numeric($accuracy_raw) ? round((float)$accuracy_raw, 2) : null;

$block         = isset($_POST['block']) && trim($_POST['block']) !== '' ? trim($_POST['block']) : null;
$lot           = isset($_POST['lot']) && trim($_POST['lot']) !== '' ? trim($_POST['lot']) : null;
$phase         = isset($_POST['phase']) && trim($_POST['phase']) !== '' ? trim($_POST['phase']) : null;
$subdivision   = isset($_POST['subdivision']) && trim($_POST['subdivision']) !== '' ? trim($_POST['subdivision']) : null;

// Coordinate sanity boundary for Dasmariñas City Jurisdiction
$min_lat = 14.2600;
$max_lat = 14.3750;
$min_lng = 120.9100;
$max_lng = 121.0100;

if ($latitude < $min_lat || $latitude > $max_lat || $longitude < $min_lng || $longitude > $max_lng) {
    echo json_encode([
        "success" => false,
        "message" => "Reporting is restricted to Dasmariñas City jurisdiction only."
    ]);
    exit();
}

// 4. Server-side Deduplication Guard
$stmt_dup = $pdo->prepare("
    SELECT id FROM incidents 
    WHERE reported_by = ? 
      AND incident_type = ? 
      AND created_at >= (NOW() - INTERVAL '30 SECOND')
    LIMIT 1
");
$stmt_dup->execute([$user_id_int, $incident_type]);

if ($dup_row = $stmt_dup->fetch()) {
    $existing_id = $dup_row['id'];
    echo json_encode([
        "success" => true,
        "message" => "SOS already received. Units are on alert.",
        "incident_id" => $existing_id,
        "resolved_barangay" => $raw_barangay
    ]);
    exit();
}

$barangay = trim($raw_barangay);
if ($barangay === '' || str_contains($barangay, 'Unknown') || str_contains($barangay, 'Outside')) {
    $barangay = 'City of Dasmariñas';
}
if (strcasecmp($barangay, 'Burol Main') === 0) {
    $barangay = 'Burol';
}

$severity_payload   = $_POST['severity'] ?? 'Minor';
$allowed_severities = ['Critical', 'Major', 'Minor'];
$severity = in_array($severity_payload, $allowed_severities) ? $severity_payload : 'Minor';

// 4b. Triage: when the app sent its answers, the server works out the severity itself.
// Old app versions (no incident_id / triage_option_ids) keep the severity they sent.
$triage_result      = null;
$triage_desc_raised = false;
$incident_id_in     = (isset($_POST['incident_id']) && is_numeric($_POST['incident_id'])) ? (int)$_POST['incident_id'] : 0;
if ($incident_id_in > 0 || array_key_exists('triage_option_ids', $_POST)) {
    try {
        require_once __DIR__ . '/triage_severity.php';
        $opt_ids = json_decode((string)($_POST['triage_option_ids'] ?? '[]'), true);
        if (!is_array($opt_ids)) $opt_ids = [];

        // The incident_type text is what gets stored, so it decides; the id is only a fallback.
        $triage_incident_id = triageResolveIncidentId($pdo, $incident_type);
        if ($triage_incident_id <= 0) $triage_incident_id = $incident_id_in;

        if ($triage_incident_id > 0) {
            $triage_result = triageComputeSeverity($pdo, $triage_incident_id, $opt_ids);
            if ($triage_result) {
                $final_level        = triageApplyDescription($triage_result['level'], $description);
                $triage_desc_raised = $final_level > $triage_result['level'];
                $severity           = triageLevelName($final_level);
            }
        }
    } catch (Throwable $e) {
        error_log('[triage] ' . $e->getMessage());
        $triage_result = null; // fall back to the severity the app sent
    }
}

$status        = 'active';
$admin_remarks = null;
$is_verified   = 0;
$image_path    = null;

// 5. Cloudinary Evidence Upload
if (isset($_FILES['evidence_photo']) && $_FILES['evidence_photo']['error'] === UPLOAD_ERR_OK) {
    $cloud_name = getenv('CLOUDINARY_CLOUD_NAME') ?: ($_ENV['CLOUDINARY_CLOUD_NAME'] ?? 'wyxsiraw');
    $api_key    = getenv('CLOUDINARY_API_KEY') ?: ($_ENV['CLOUDINARY_API_KEY'] ?? null);
    $api_secret = getenv('CLOUDINARY_API_SECRET') ?: ($_ENV['CLOUDINARY_API_SECRET'] ?? null);

    if ($cloud_name === 'dasma-api') {
        $cloud_name = 'wyxsiraw';
    }

    if ($cloud_name && $api_key && $api_secret) {
        $file_tmp   = $_FILES['evidence_photo']['tmp_name'];
        $file_mime  = mime_content_type($file_tmp);
        $file_name  = $_FILES['evidence_photo']['name'];
        $timestamp  = time();

        $params_to_sign = [
            'folder'    => 'dasma_evidence',
            'timestamp' => $timestamp
        ];
        ksort($params_to_sign);

        $sig_parts = [];
        foreach ($params_to_sign as $k => $v) {
            $sig_parts[] = "{$k}={$v}";
        }
        $sig_string = implode('&', $sig_parts) . $api_secret;
        $signature  = sha1($sig_string);

        $cfile = new CURLFile($file_tmp, $file_mime, $file_name);
        $post_fields = [
            'file'      => $cfile,
            'api_key'   => $api_key,
            'timestamp' => $timestamp,
            'signature' => $signature,
            'folder'    => 'dasma_evidence'
        ];

        $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloud_name}/image/upload");
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response  = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $json_res = json_decode($response, true);
        if ($http_code === 200 && !empty($json_res['secure_url'])) {
            $image_path = $json_res['secure_url'];
        }
    }
}

// 6. Database Insertion
$pdo->beginTransaction();

try {
    // Validate reported_by user exists to satisfy foreign key constraints
    $check_user = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
    $check_user->execute([$user_id_int]);
    $u_exists = $check_user->fetch();

    if (!$u_exists) {
        // Fall back to a default valid admin/user id or null if allowed
        $user_id_int = 1; 
    }

    $sql_inc = "INSERT INTO incidents 
                (reported_by, barangay, block, lot, phase, subdivision, incident_type, severity, latitude, longitude, accuracy_meters, status, is_verified, image_path, admin_remarks) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                RETURNING id";
    
    $stmt_inc = $pdo->prepare($sql_inc);
    $stmt_inc->execute([
        $user_id_int,
        $barangay,
        $block,
        $lot,
        $phase,
        $subdivision,
        $incident_type,
        $severity,
        $latitude,
        $longitude,
        $accuracy_meters,
        $status,
        $is_verified,
        $image_path,
        $admin_remarks
    ]);

    $new_incident_id = (int)$stmt_inc->fetchColumn();

    // Compile log entry
    $address_details = [];
    if ($subdivision) $address_details[] = "Subd: $subdivision";
    if ($phase)       $address_details[] = "Phase: $phase";
    if ($block)       $address_details[] = "Blk: $block";
    if ($lot)         $address_details[] = "Lot: $lot";

    $full_log = [];
    if (!empty($address_details)) {
        $full_log[] = "[" . implode(", ", $address_details) . "]";
    }
    if (!empty($description)) {
        $full_log[] = $description;
    }

    if (!empty($full_log)) {
        $sql_log = "INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)";
        $stmt_log = $pdo->prepare($sql_log);
        $formatted_log = "REPORTER LOG: " . implode(" - ", $full_log);
        $stmt_log->execute([$new_incident_id, $user_id_int, $formatted_log]);
    }

    // Triage details: keep the answers with the report and show them to dispatchers in the log
    if ($triage_result) {
        try {
            $pdo->exec("SAVEPOINT sp_triage_answers");
            $snapshot = json_encode([
                'severity'           => $severity,
                'triage_severity'    => $triage_result['severity'],
                'description_raised' => $triage_desc_raised,
                'answers'            => $triage_result['answers'],
                'unanswered'         => $triage_result['unanswered'],
            ], JSON_UNESCAPED_UNICODE);
            $stmt_t = $pdo->prepare("UPDATE incidents SET triage_answers = ? WHERE id = ?");
            $stmt_t->execute([$snapshot, $new_incident_id]);
            $pdo->exec("RELEASE SAVEPOINT sp_triage_answers");
        } catch (Throwable $te) {
            $pdo->exec("ROLLBACK TO SAVEPOINT sp_triage_answers");
            error_log('[triage] could not store answers: ' . $te->getMessage());
        }

        try {
            $pdo->exec("SAVEPOINT sp_triage_log");
            $pairs = [];
            foreach ($triage_result['answers'] as $a) {
                $pairs[] = $a['question'] . ' > ' . $a['answer'];
            }
            $triage_log = "TRIAGE: {$severity}";
            if ($pairs) $triage_log .= ' | ' . implode(' | ', $pairs);
            if ($triage_result['unanswered'] > 0) $triage_log .= ' | Not answered: ' . $triage_result['unanswered'];
            $stmt_tl = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
            $stmt_tl->execute([$new_incident_id, $user_id_int, $triage_log]);
            $pdo->exec("RELEASE SAVEPOINT sp_triage_log");
        } catch (Throwable $te) {
            $pdo->exec("ROLLBACK TO SAVEPOINT sp_triage_log");
            error_log('[triage] could not write triage log: ' . $te->getMessage());
        }
    }

    // Record valid submission for both User and IP tiers
    $stmt_track = $pdo->prepare("INSERT INTO api_rate_limits (identifier, identifier_type, endpoint) VALUES (?, 'user', ?), (?, 'ip', ?)");
    $stmt_track->execute([$user_str_id, $endpoint_tag, $ip_address, $endpoint_tag]);

    $pdo->commit();
    echo json_encode([
        "success" => true,
        "message" => "SOS Transmitted successfully!",
        "incident_id" => $new_incident_id,
        "severity" => $severity,
        "resolved_barangay" => $barangay
    ]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(["success" => false, "message" => "System Error: " . $e->getMessage()]);
}