<?php
require_once 'config.php';

class Auth {
    private $pdo;
    
    public function __construct($database_connection) {
        $this->pdo = $database_connection;
    }
    
    // Accepts registration parameters
    public function signup($username, $email, $password, $password_confirm, $first_name, $last_name, $mobile) {
        if (empty($username) || empty($email) || empty($password) || empty($first_name) || empty($last_name) || empty($mobile)) {
            return ['success' => false, 'message' => 'All fields are required.'];
        }
        
        if ($password !== $password_confirm) {
            return ['success' => false, 'message' => 'Passwords do not match.'];
        }
        
        $hash = password_hash($password, PASSWORD_DEFAULT);
        
        try {
            $stmt = $this->pdo->prepare("INSERT INTO users (username, email, password, role, status) VALUES (?, ?, ?, 'user', 'Active') RETURNING id");
            $stmt->execute([$username, $email, $hash]);
            $user_id = $stmt->fetchColumn();
            
            $stmt_profile = $this->pdo->prepare("INSERT INTO client_profiles (user_id, first_name, last_name, phone) VALUES (?, ?, ?, ?)");
            $stmt_profile->execute([$user_id, $first_name, $last_name, $mobile]);
            
            return ['success' => true, 'message' => 'Account created!'];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'DB Error or Username taken'];
        }
    }

    public function login($username, $password) {
        try {
            $stmt = $this->pdo->prepare("SELECT id, username, password, first_name, last_name, role FROM users WHERE LOWER(username) = LOWER(?)");
            $stmt->execute([$username]);

            if ($user = $stmt->fetch()) {
                if (password_verify($password, $user['password'])) {
                    return [
                        "success" => true,
                        "id" => $user['id'],
                        "username" => $user['username'],
                        "fname" => $user['first_name'],
                        "lname" => $user['last_name'],
                        "role" => $user['role']
                    ];
                }
            }
        } catch (PDOException $e) {
            return ["success" => false, "message" => "Invalid credentials"];
        }
        return ["success" => false, "message" => "Invalid credentials"];
    }

    public function is_logged_in() { 
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        return isset($_SESSION['user_id']); 
    }
    
    public function isSuperAdmin() { return $this->is_logged_in() && ($_SESSION['role'] ?? '') === 'superadmin'; }
    public function isAdmin() { return $this->is_logged_in() && ($_SESSION['role'] ?? '') === 'admin'; }
    public function isResponder() { return $this->is_logged_in() && ($_SESSION['role'] ?? '') === 'responder'; }
    public function isUser() { return $this->is_logged_in() && ($_SESSION['role'] ?? '') === 'user'; }

    public function logout() { 
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        session_unset(); 
        session_destroy(); 
    }
}

$auth = new Auth($pdo);
?>