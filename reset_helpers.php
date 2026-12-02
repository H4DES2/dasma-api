<?php
/**
 * Shared helpers for the password-reset flow.
 * Put this file next to send_reset_code.php, verify_reset_code.php and reset_password.php.
 */

const RESET_MAX_ATTEMPTS = 5;

/** Creates the table if needed and adds the `attempts` column to an existing table. */
function ensure_reset_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id SERIAL PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        code VARCHAR(10) NOT NULL,
        attempts INT NOT NULL DEFAULT 0,
        expires_at TIMESTAMP NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_email_code ON password_resets (email, code)");

    // Table created by the old version of the script? Add the missing column once.
    $pdo->exec("ALTER TABLE password_resets ADD COLUMN IF NOT EXISTS attempts INT NOT NULL DEFAULT 0");
}

/**
 * Checks the code for this email.
 * Returns [true, ''] or [false, 'message for the user'].
 * Wrong guesses are counted; after RESET_MAX_ATTEMPTS the code is destroyed.
 */
function check_reset_code(PDO $pdo, string $email, string $code): array
{
    $invalid = [false, "Invalid or expired verification code."];

    $stmt = $pdo->prepare(
        "SELECT id, code, attempts FROM password_resets
         WHERE email = ? AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$email]);
    $row = $stmt->fetch();

    if (!$row) {
        return $invalid;
    }

    if ((int)$row['attempts'] >= RESET_MAX_ATTEMPTS) {
        $del = $pdo->prepare("DELETE FROM password_resets WHERE email = ?");
        $del->execute([$email]);
        return [false, "Too many wrong attempts. Please request a new code."];
    }

    if (!hash_equals((string)$row['code'], $code)) {
        $upd = $pdo->prepare("UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?");
        $upd->execute([(int)$row['id']]);
        return $invalid;
    }

    return [true, ''];
}