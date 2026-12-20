<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';

function sendBrevoResendOtpEmail(string $toEmail, string $toName, string $otpCode): array {
    $apiKey = trim((string)(getenv('BREVO_API_KEY') ?: ($_ENV['BREVO_API_KEY'] ?? '')));
    if ($apiKey === '') {
        error_log('resend_otp: BREVO_API_KEY is not set');
        return [false, 'Email service is not configured on the server.'];
    }

    $fromEmail = trim((string)(getenv('FROM_EMAIL') ?: ($_ENV['FROM_EMAIL'] ?? (defined('FROM_EMAIL') ? FROM_EMAIL : ''))));
    $fromName  = trim((string)(getenv('FROM_NAME')  ?: ($_ENV['FROM_NAME']  ?? (defined('FROM_NAME') ? FROM_NAME : 'Dasma Alert'))));
    if ($fromEmail === '') {
        error_log('resend_otp: FROM_EMAIL is not set');
        return [false, 'Email sender is not configured on the server.'];
    }

    $html = '
        <div style="font-family: Arial, sans-serif; padding: 20px; color: #333;">
            <h2 style="color: #d32f2f;">Dasma Alert Verification</h2>
            <p>Hello ' . htmlspecialchars($toName) . ',</p>
            <p>Your new one-time verification code is:</p>
            <div style="font-size: 28px; font-weight: bold; letter-spacing: 4px; color: #d32f2f; margin: 16px 0;">' . $otpCode . '</div>
            <p>This code will expire in <strong>5 minutes</strong>. Do not share it with anyone.</p>
        </div>';

    $payload = json_encode([
        'sender'      => ['name' => $fromName, 'email' => $fromEmail],
        'to'          => [['email' => $toEmail, 'name' => $toName]],
        'subject'     => 'Dasma Alert - Resent Verification Code',
        'htmlContent' => $html,
    ]);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);

    $response = curl_exec($ch);
    $status   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        error_log('resend_otp: Brevo request failed: ' . $curlErr);
        return [false, 'Could not reach the email service. Please try again.'];
    }
    if ($status < 200 || $status >= 300) {
        error_log("resend_otp: Brevo returned HTTP $status: $response");
        $decoded = json_decode((string)$response, true);
        $detail = is_array($decoded) ? ($decoded['message'] ?? $decoded['code'] ?? '') : '';
        return [false, "Email service rejected ($status)" . ($detail !== '' ? ": $detail" : '.')];
    }
    return [true, ''];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if (empty($email)) {
        echo json_encode(["status" => "error", "success" => false, "message" => "Email is required."]);
        exit();
    }

    try {
        $stmt = $pdo->prepare("SELECT id, first_name, status FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            echo json_encode(["status" => "error", "success" => false, "message" => "Account not found."]);
            exit();
        }

        if (strcasecmp($user['status'], 'Active') === 0) {
            echo json_encode(["status" => "error", "success" => false, "message" => "Account is already verified. Please sign in."]);
            exit();
        }

        $new_otp = (string)rand(100000, 999999);
        $up_stmt = $pdo->prepare("UPDATE users SET otp_code = ? WHERE id = ?");
        $up_stmt->execute([$new_otp, $user['id']]);

        [$emailSent, $errMsg] = sendBrevoResendOtpEmail($email, $user['first_name'] ?? 'User', $new_otp);

        if ($emailSent) {
            echo json_encode([
                "status" => "success",
                "success" => true,
                "message" => "A new verification code has been sent to your email."
            ]);
        } else {
            echo json_encode([
                "status" => "error",
                "success" => false,
                "message" => $errMsg
            ]);
        }
    } catch (PDOException $e) {
        echo json_encode(["status" => "error", "success" => false, "message" => "Database error: " . $e->getMessage()]);
    }
} else {
    echo json_encode(["status" => "error", "success" => false, "message" => "Invalid request method."]);
}
