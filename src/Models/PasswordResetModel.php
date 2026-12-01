<?php
// src/Models/PasswordResetModel.php
namespace App\Models;

use PDO;

class PasswordResetModel {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

public function create(string $id, string $userId, string $tokenHash, ?string $requestedBy = null): bool {
    $sql = "INSERT INTO password_resets (id, user_id, requested_by, token_hash, expires_at, used, created_at)
            VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE), 0, NOW())";
    $stmt = $this->db->prepare($sql);
    return $stmt->execute([$id, $userId, $requestedBy, $tokenHash]);
}

    public function findValidByHash(string $tokenHash): ?array {
        $sql = "SELECT * FROM password_resets
                WHERE token_hash = ? AND used = 0 AND expires_at > NOW()
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function markUsed(string $id): bool {
        $stmt = $this->db->prepare("UPDATE password_resets SET used = 1 WHERE id = ?");
        return $stmt->execute([$id]);
    }

    // Optional but recommended: invalidate old unused tokens when issuing a new one
    public function invalidateForUser(string $userId): bool {
        $stmt = $this->db->prepare("UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0");
        return $stmt->execute([$userId]);
    }

    // Add inside PasswordResetModel

public function createOtp(string $id, string $userId, string $tokenHash, string $otpHash, ?string $requestedBy = null): bool {
    $sql = "INSERT INTO password_resets
              (id, user_id, requested_by, token_hash, otp_hash, channel, attempts, expires_at, used, created_at)
            VALUES (?, ?, ?, ?, ?, 'sms', 0, DATE_ADD(NOW(), INTERVAL 10 MINUTE), 0, NOW())";
    return $this->db->prepare($sql)->execute([$id, $userId, $requestedBy, $tokenHash, $otpHash]);
}

public function findActiveOtpByPhone(string $last9): ?array {
    $sql = "SELECT pr.* FROM password_resets pr
            JOIN users u ON u.id = pr.user_id
            WHERE RIGHT(REPLACE(u.phone, ' ', ''), 9) = ?
              AND pr.channel = 'sms'
              AND pr.otp_hash IS NOT NULL
              AND pr.used = 0
              AND pr.expires_at > NOW()
            ORDER BY pr.created_at DESC
            LIMIT 1";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$last9]);
    return $stmt->fetch() ?: null;
}


public function incrementAttempts(string $id): void {
    $this->db->prepare("UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?")->execute([$id]);
}

// After a correct code: swap in a real reset token and clear the OTP so it can't be reused
public function rotateToken(string $id, string $newTokenHash): void {
    $this->db->prepare(
        "UPDATE password_resets
         SET token_hash = ?, otp_hash = NULL, expires_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
         WHERE id = ?"
    )->execute([$newTokenHash, $id]);
}

public function countRecentSms(string $userId, int $minutes = 60): int {
    $stmt = $this->db->prepare(
        "SELECT COUNT(*) FROM password_resets
         WHERE user_id = ? AND channel = 'sms'
           AND created_at > DATE_SUB(NOW(), INTERVAL {$minutes} MINUTE)"
    );
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}
public function countRecentFailures(string $ip, int $minutes = 15): int {
    $stmt = $this->db->prepare(
        "SELECT COUNT(*) FROM otp_failures
         WHERE ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL {$minutes} MINUTE)"
    );
    $stmt->execute([$ip]);
    return (int) $stmt->fetchColumn();
}

public function recordFailure(string $ip): void {
    $this->db->prepare("INSERT INTO otp_failures (ip) VALUES (?)")->execute([$ip]);
    // ያረጁ ረድፎችን አጽዳ
    $this->db->exec("DELETE FROM otp_failures WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
}
}