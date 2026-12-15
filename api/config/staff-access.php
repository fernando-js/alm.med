<?php
declare(strict_types=1);

function ensureStaffInviteStorage(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS staff_access_invites (
        token_hash CHAR(64) PRIMARY KEY,
        staff_id BIGINT UNSIGNED NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        FOREIGN KEY (staff_id) REFERENCES admin_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function activateStaffAccount(): never {
    $payload = patientJsonPayload();
    $token = is_string($payload['token'] ?? null) ? $payload['token'] : '';
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        respond(['error' => 'Este link de primeiro acesso é inválido ou expirou.'], 422);
    }
    if (mb_strlen($password) < 10 || strlen($password) > 72 || str_contains($password, "\0")) {
        respond(['error' => 'Use pelo menos 10 caracteres e até 72 bytes.'], 422);
    }

    ensureAdminStorage();
    ensureStaffInviteStorage();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $hash = hash('sha256', $token);
        $get = $pdo->prepare('SELECT staff_id FROM staff_access_invites WHERE token_hash=? AND expires_at > NOW() FOR UPDATE');
        $get->execute([$hash]);
        $staffId = (int)$get->fetchColumn();
        if (!$staffId) {
            $pdo->rollBack();
            respond(['error' => 'Este link de primeiro acesso é inválido ou expirou.'], 422);
        }
        $update = $pdo->prepare('UPDATE admin_users SET password_hash=? WHERE id=?');
        $update->execute([password_hash($password, PASSWORD_DEFAULT), $staffId]);
        $delete = $pdo->prepare('DELETE FROM staff_access_invites WHERE token_hash=?');
        $delete->execute([$hash]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    $getStaff = $pdo->prepare('SELECT id, name, role FROM admin_users WHERE id=?');
    $getStaff->execute([$staffId]);
    $staff = $getStaff->fetch();
    recordAuditEvent('staff_account_activated', 'staff', staff: $staff ?: null, actorId: $staffId);
    respond(['data' => ['activated' => true]]);
}
