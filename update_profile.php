<?php
while (ob_get_level() > 0) { 
    ob_end_clean(); 
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header("Content-Type: application/json; charset=UTF-8");

if (file_exists(__DIR__ . '/php/config.php')) {
    require_once __DIR__ . '/php/config.php';
} elseif (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
} elseif (file_exists(__DIR__ . '/../php/config.php')) {
    require_once __DIR__ . '/../php/config.php';
} else {
    echo json_encode(["success" => false, "message" => "Database config file not found."]);
    exit();
}

$raw_id = $_POST['userId'] ?? $_POST['id'] ?? ($_SESSION['user_id'] ?? null);
$user_id = $raw_id !== null ? (int)$raw_id : null;

if (!$user_id) {
    echo json_encode(["success" => false, "message" => "Missing User ID"]);
    exit();
}

function getExistingProfile(PDO $pdo, int $user_id): array {
    $stmt = $pdo->prepare("
        SELECT up.theme, up.font_size, up.phone_number, up.profile_photo
        FROM users u
        LEFT JOIN user_profiles up ON u.id = up.user_id
        WHERE u.id = ? 
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $res = $stmt->fetch();
    return $res ?: [];
}

function profileRowExists(PDO $pdo, int $user_id): bool {
    $stmt = $pdo->prepare("SELECT id FROM user_profiles WHERE user_id = ? LIMIT 1");
    $stmt->execute([$user_id]);
    return (bool)$stmt->fetch();
}

// 1. Manage Personal Info (Phone & Password)
if (isset($_POST['action']) && $_POST['action'] === 'update_personal_info') {
    $phone       = $_POST['phone_number'] ?? null;
    $current_pwd = $_POST['current_password'] ?? '';
    $new_pwd     = $_POST['new_password'] ?? '';

    try {
        if ($phone !== null) {
            if (profileRowExists($pdo, $user_id)) {
                $stmt_phone = $pdo->prepare("UPDATE user_profiles SET phone_number = ? WHERE user_id = ?");
                $stmt_phone->execute([$phone, $user_id]);
            } else {
                $existing = getExistingProfile($pdo, $user_id);
                $existing_photo = $existing['profile_photo'] ?? null;
                $stmt_phone = $pdo->prepare("
                    INSERT INTO user_profiles (user_id, phone_number, theme, font_size, profile_photo) 
                    VALUES (?, ?, 'light', '16px', ?)
                ");
                $stmt_phone->execute([$user_id, $phone, $existing_photo]);
            }
        }

        if (!empty($new_pwd)) {
            if (empty($current_pwd)) {
                echo json_encode(["success" => false, "message" => "Current password is required to set a new password."]);
                exit();
            }

            $stmt_pwd = $pdo->prepare("SELECT password FROM users WHERE id = ?");
            $stmt_pwd->execute([$user_id]);
            $user = $stmt_pwd->fetch();

            if ($user && password_verify($current_pwd, $user['password'])) {
                $hashed_pwd = password_hash($new_pwd, PASSWORD_DEFAULT);
                $stmt_upd = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $stmt_upd->execute([$hashed_pwd, $user_id]);
                
                echo json_encode(["success" => true, "message" => "Profile & password updated successfully!"]);
                exit();
            } else {
                echo json_encode(["success" => false, "message" => "Incorrect current password!"]);
                exit();
            }
        }

        echo json_encode(["success" => true, "message" => "Profile updated successfully!"]);
    } catch (PDOException $e) {
        echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
    }
    exit();
}

// 2. Profile Photo Sync
if (isset($_POST['action']) && $_POST['action'] === 'update_photo') {
    $photo_url = trim($_POST['profile_photo'] ?? '');

    if (empty($photo_url)) {
        echo json_encode(["success" => false, "message" => "Photo URL is empty"]);
        exit();
    }

    try {
        if (profileRowExists($pdo, $user_id)) {
            $stmt1 = $pdo->prepare("UPDATE user_profiles SET profile_photo = ? WHERE user_id = ?");
            $stmt1->execute([$photo_url, $user_id]);
        } else {
            $stmt1 = $pdo->prepare("
                INSERT INTO user_profiles (user_id, profile_photo, theme, font_size) 
                VALUES (?, ?, 'light', '16px')
            ");
            $stmt1->execute([$user_id, $photo_url]);
        }
        echo json_encode(["success" => true, "message" => "Photo synced!"]);
    } catch (PDOException $e) {
        echo json_encode(["success" => false, "message" => "Sync failed: " . $e->getMessage()]);
    }
    exit();
}

// 3. Dynamic Partial Settings Update
$pdo->beginTransaction();
try {
    // 3a. Update Barangay
    if (isset($_POST['barangay'])) {
        $brgy = trim($_POST['barangay']);
        $stmt_b = $pdo->prepare("UPDATE users SET barangay = ? WHERE id = ?");
        $stmt_b->execute([$brgy, $user_id]);
        $_SESSION['barangay'] = $brgy;
    }

    // 3b. Update Responder Department (Team)
    if (isset($_POST['department'])) {
        $dept = trim($_POST['department']);
        $stmt_d = $pdo->prepare("UPDATE users SET department = ? WHERE id = ?");
        $stmt_d->execute([$dept, $user_id]);
    }

    // 3c. Update Responder Online Duty Status
    if (isset($_POST['is_online'])) {
        $is_online = (int)$_POST['is_online'];
        $stmt_o = $pdo->prepare("UPDATE users SET is_online = ? WHERE id = ?");
        $stmt_o->execute([$is_online, $user_id]);
    }

    // 3e. Link Fingerprint Biometric Token
    if (isset($_POST['biometric_token'])) {
        $bio_token = trim($_POST['biometric_token']);
        $bio_val = $bio_token !== '' ? $bio_token : null;
        $stmt_bio = $pdo->prepare("UPDATE users SET biometric_token = ? WHERE id = ?");
        $stmt_bio->execute([$bio_val, $user_id]);
    }

    // 3d. Update Theme and Font Preferences
    $theme     = $_POST['theme'] ?? null;
    $font_size = $_POST['font_size'] ?? null;

    if ($theme !== null || $font_size !== null) {
        $existing = getExistingProfile($pdo, $user_id);

        $final_theme = $theme !== null ? strtolower(trim($theme)) : ($existing['theme'] ?? 'light');
        $final_font  = $font_size !== null ? trim($font_size) : ($existing['font_size'] ?? '16px');
        $photo_keep  = $existing['profile_photo'] ?? null;

        if (profileRowExists($pdo, $user_id)) {
            $stmt_pref = $pdo->prepare("UPDATE user_profiles SET theme = ?, font_size = ? WHERE user_id = ?");
            $stmt_pref->execute([$final_theme, $final_font, $user_id]);
        } else {
            $stmt_pref = $pdo->prepare("
                INSERT INTO user_profiles (user_id, theme, font_size, profile_photo) 
                VALUES (?, ?, ?, ?)
            ");
            $stmt_pref->execute([$user_id, $final_theme, $final_font, $photo_keep]);
        }

        $_SESSION['theme'] = $final_theme;
        $_SESSION['font_size'] = $final_font;
    }

    $pdo->commit();
    echo json_encode(["success" => true, "message" => "Settings Saved Successfully!"]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}