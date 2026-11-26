<?php
/** Helpers for the password-reset flow (6-digit code + link). */
// Settings: how long a reset code/link is valid and how many wrong code guesses are allowed.
const RESET_TTL_MINUTES = 30;
const RESET_MAX_ATTEMPTS = 5;

/** Creates/upgrades the password_resets table so the flow works on older databases. */
function ensure_reset_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `password_resets` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `customer_id` INT NOT NULL,
        `token_hash` CHAR(64) NOT NULL UNIQUE,
        `code_hash` CHAR(64) NULL,
        `attempts` INT NOT NULL DEFAULT 0,
        `expires_at` DATETIME NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`customer_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['code_hash' => 'CHAR(64) NULL', 'attempts' => 'INT NOT NULL DEFAULT 0'] as $col => $def) {
        $has = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_resets' AND COLUMN_NAME = ?");
        $has->execute([$col]);
        if (!(int) $has->fetchColumn()) {
            $pdo->exec("ALTER TABLE `password_resets` ADD COLUMN `$col` $def");
        }
    }
}

/**
 * Hashes a reset code together with the customer id (SHA-256) so the plain code is never stored.
 *
 * @param int    $customer_id
 * @param string $code 6-digit code
 * @return string
 */
function reset_code_hash(int $customer_id, string $code): string {
    return hash('sha256', 'code:' . $customer_id . ':' . $code);
}

/** Resolve a reset request from a link token. Returns row or null. */
function find_reset_by_token(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $stmt = $pdo->prepare('SELECT id, customer_id FROM password_resets WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP() LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}

/** Resolve a reset request from email + 6-digit code. Counts failed attempts. */
function find_reset_by_code(PDO $pdo, string $email, string $code): ?array {
    if (!preg_match('/^\d{6}$/', $code)) return null;
    $c = $pdo->prepare('SELECT id FROM customers WHERE email = ? LIMIT 1');
    $c->execute([$email]);
    $customer = $c->fetch();
    if (!$customer) return null;
    $stmt = $pdo->prepare('SELECT id, customer_id, code_hash, attempts FROM password_resets WHERE customer_id = ? AND code_hash IS NOT NULL AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1');
    $stmt->execute([$customer['id']]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['attempts'] >= RESET_MAX_ATTEMPTS) return null;
    if (hash_equals($row['code_hash'], reset_code_hash((int) $customer['id'], $code))) {
        return ['id' => $row['id'], 'customer_id' => $row['customer_id']];
    }
    $pdo->prepare('UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
    return null;
}
