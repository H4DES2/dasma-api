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

$conn->query("CREATE TABLE IF NOT EXISTS api_rate_limits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    identifier VARCHAR(64) NOT NULL,
    identifier_type ENUM('ip', 'user') NOT NULL,
    endpoint VARCHAR(50) NOT NULL,
    request_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rate_lookup (identifier, identifier_type, endpoint, request_time)
)");

// Check and repair older schema variations
$check_identifier = $conn->query("SHOW COLUMNS FROM api_rate_limits LIKE 'identifier'");
if ($check_identifier && $check_identifier->num_rows === 0) {
    $conn->query("DROP TABLE api_rate_limits");
    $conn->query("CREATE TABLE api_rate_limits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        identifier VARCHAR(64) NOT NULL,
        identifier_type ENUM('ip', 'user') NOT NULL,
        endpoint VARCHAR(50) NOT NULL,
        request_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_rate_lookup (identifier, identifier_type, endpoint, request_time)
    )");
}
// Auto-create API rate limiting table if missing
$conn->query("CREATE TABLE IF NOT EXISTS api_rate_limits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    identifier VARCHAR(64) NOT NULL,
    identifier_type ENUM('ip', 'user') NOT NULL,
    endpoint VARCHAR(50) NOT NULL,
    request_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rate_lookup (identifier, identifier_type, endpoint, request_time)
)");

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

$user_rate_stmt = $conn->prepare("
    SELECT TIMESTAMPDIFF(SECOND, MAX(request_time), NOW()) AS elapsed_sec 
    FROM api_rate_limits 
    WHERE identifier = ? 
      AND identifier_type = 'user' 
      AND endpoint = ?
");
$user_rate_stmt->bind_param("ss", $user_str_id, $endpoint_tag);
$user_rate_stmt->execute();
$rate_res = $user_rate_stmt->get_result()->fetch_assoc();
$user_rate_stmt->close();

$elapsed = $rate_res['elapsed_sec'] !== null ? (int)$rate_res['elapsed_sec'] : null;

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
$ip_rate_stmt = $conn->prepare("
    SELECT COUNT(*) as cnt 
    FROM api_rate_limits 
    WHERE identifier = ? 
      AND identifier_type = 'ip' 
      AND endpoint = ? 
      AND request_time >= (NOW() - INTERVAL 1 MINUTE)
");
$ip_rate_stmt->bind_param("ss", $ip_address, $endpoint_tag);
$ip_rate_stmt->execute();
$ip_rate = $ip_rate_stmt->get_result()->fetch_assoc()['cnt'] ?? 0;
$ip_rate_stmt->close();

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
$stmt_dup = $conn->prepare("
    SELECT id FROM incidents 
    WHERE reported_by = ? 
      AND incident_type = ? 
      AND created_at >= (NOW() - INTERVAL 30 SECOND)
    LIMIT 1
");
$stmt_dup->bind_param("is", $user_id_int, $incident_type);
$stmt_dup->execute();
$dup_res = $stmt_dup->get_result();

if ($dup_row = $dup_res->fetch_assoc()) {
    $existing_id = $dup_row['id'];
    $stmt_dup->close();
    echo json_encode([
        "success" => true,
        "message" => "SOS already received. Units are on alert.",
        "incident_id" => $existing_id,
        "resolved_barangay" => $raw_barangay
    ]);
    $conn->close();
    exit();
}
$stmt_dup->close();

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
        $triage_incident_id = triageResolveIncidentId($conn, $incident_type);
        if ($triage_incident_id <= 0) $triage_incident_id = $incident_id_in;

        if ($triage_incident_id > 0) {
            $triage_result = triageComputeSeverity($conn, $triage_incident_id, $opt_ids);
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
$conn->begin_transaction();

try {
    // Validate reported_by user exists to satisfy foreign key constraints
    $check_user = $conn->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
    $check_user->bind_param("i", $user_id_int);
    $check_user->execute();
    $u_exists = $check_user->get_result()->fetch_assoc();
    $check_user->close();

    if (!$u_exists) {
        // Fall back to a default valid admin/user id or null if allowed
        $user_id_int = 1; 
    }

    $sql_inc = "INSERT INTO incidents 
                (reported_by, barangay, block, lot, phase, subdivision, incident_type, severity, latitude, longitude, accuracy_meters, status, is_verified, image_path, admin_remarks) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    $stmt_inc = $conn->prepare($sql_inc);
    if (!$stmt_inc) {
        throw new Exception("Prepare failed: " . $conn->error);
    }

    $stmt_inc->bind_param(
        "isssssssdddsiss",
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
    );

    if (!$stmt_inc->execute()) {
        throw new Exception("Execute failed: " . $stmt_inc->error);
    }
    
    $new_incident_id = $conn->insert_id;
    $stmt_inc->close();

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
        $stmt_log = $conn->prepare($sql_log);
        $formatted_log = "REPORTER LOG: " . implode(" - ", $full_log);
        $stmt_log->bind_param("iis", $new_incident_id, $user_id_int, $formatted_log);
        $stmt_log->execute();
        $stmt_log->close();
    }

    // Triage details: keep the answers with the report and show them to dispatchers in the log
    if ($triage_result) {
        try {
            $snapshot = json_encode([
                'severity'           => $severity,
                'triage_severity'    => $triage_result['severity'],
                'description_raised' => $triage_desc_raised,
                'answers'            => $triage_result['answers'],
                'unanswered'         => $triage_result['unanswered'],
            ], JSON_UNESCAPED_UNICODE);
            $stmt_t = $conn->prepare("UPDATE incidents SET triage_answers = ? WHERE id = ?");
            $stmt_t->bind_param("si", $snapshot, $new_incident_id);
            $stmt_t->execute();
            $stmt_t->close();
        } catch (Throwable $te) {
            error_log('[triage] could not store answers: ' . $te->getMessage());
        }

        try {
            $pairs = [];
            foreach ($triage_result['answers'] as $a) {
                $pairs[] = $a['question'] . ' > ' . $a['answer'];
            }
            $triage_log = "TRIAGE: {$severity}";
            if ($pairs) $triage_log .= ' | ' . implode(' | ', $pairs);
            if ($triage_result['unanswered'] > 0) $triage_log .= ' | Not answered: ' . $triage_result['unanswered'];
            $stmt_tl = $conn->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
            $stmt_tl->bind_param("iis", $new_incident_id, $user_id_int, $triage_log);
            $stmt_tl->execute();
            $stmt_tl->close();
        } catch (Throwable $te) {
            error_log('[triage] could not write triage log: ' . $te->getMessage());
        }
    }

    // Record valid submission for both User and IP tiers
    $stmt_track = $conn->prepare("INSERT INTO api_rate_limits (identifier, identifier_type, endpoint) VALUES (?, 'user', ?), (?, 'ip', ?)");
    if ($stmt_track) {
        $stmt_track->bind_param("ssss", $user_str_id, $endpoint_tag, $ip_address, $endpoint_tag);
        $stmt_track->execute();
        $stmt_track->close();
    }

    $conn->commit();
    echo json_encode([
        "success" => true,
        "message" => "SOS Transmitted successfully!",
        "incident_id" => $new_incident_id,
        "severity" => $severity,
        "resolved_barangay" => $barangay
    ]);

} catch (Exception $e) {
    $conn->rollback();
    echo json_encode(["success" => false, "message" => "System Error: " . $e->getMessage()]);
}

$conn->close();