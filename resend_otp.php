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

function sendBrevoResendOtpEmail($recipientEmail, $recipientName, $otpCode) {
    $apiKey = getenv('BREVO_API_KEY') ?: ($_ENV['BREVO_API_KEY'] ?? '');

    if (empty($apiKey)) {
        $envPath = __DIR__ . '/.env';
        if (file_exists($envPath)) {
            $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line) || str_starts_with($line, '#')) continue;
                if (str_contains($line, '=')) {
                    [$k, $v] = explode('=', $line, 2);
                    if (trim($k) === 'BREVO_API_KEY') {
                        $apiKey = trim($v, " \t\n\r\0\x0B\"'");
                        break;
                    }
                }
            }
        }
    }

    $senderEmail = 'jacobbataclanortega@gmail.com';

    $payload = [
        'sender'      => ['name' => 'Dasma Alert', 'email' => $senderEmail],
        'to'          => [['email' => $recipientEmail, 'name' => $recipientName]],
        'subject'     => 'Dasma Alert - Resent Verification Code',
        'htmlContent' => '
            <div style="font-family: Arial, sans-serif; padding: 20px; color: #333;">
                <h2 style="color: #d32f2f;">Dasma Alert Verification</h2>
                <p>Hello ' . htmlspecialchars($recipientName) . ',</p>
                <p>Your new one-time verification code is:</p>
                <div style="font-size: 28px; font-weight: bold; letter-spacing: 4px; color: #d32f2f; margin: 16px 0;">' . $otpCode . '</div>
                <p>This code will expire in <strong>5 minutes</strong>. Do not share it with anyone.</p>
            </div>'
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'api-key: ' . trim($apiKey),
        'Content-Type: application/json',
        'Accept: application/json'
    ]);

    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ($httpCode === 201 || $httpCode === 200);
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

        $emailSent = sendBrevoResendOtpEmail($email, $user['first_name'] ?? 'User', $new_otp);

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
                "message" => "Email dispatch failed. Please try again in a moment."
            ]);
        }
    } catch (PDOException $e) {
        echo json_encode(["status" => "error", "success" => false, "message" => "Database error: " . $e->getMessage()]);
    }
} else {
    echo json_encode(["status" => "error", "success" => false, "message" => "Invalid request method."]);
}
