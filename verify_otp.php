<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = $_POST['email'] ?? '';
    $otp   = $_POST['otp'] ?? '';

    if (empty($email) || empty($otp)) {
        echo json_encode(["status" => "error", "message" => "Email and OTP are required."]);
        exit();
    }

    try {
        $sql = "UPDATE users SET status = 'Active' WHERE LOWER(email) = LOWER(?) AND otp_code = ? AND status = 'Pending'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$email, $otp]);

        if ($stmt->rowCount() > 0) {
            echo json_encode(["status" => "success", "message" => "Account activated!"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Invalid code or account already active."]);
        }
    } catch (PDOException $e) {
        echo json_encode(["status" => "error", "message" => "Query failed: " . $e->getMessage()]);
    }
}
?>