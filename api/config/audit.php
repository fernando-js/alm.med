<?php
declare(strict_types=1);

function ensureAuditStorage(): void {
    static $ready = false;
    if ($ready) return;

    db()->exec("CREATE TABLE IF NOT EXISTS app_audit_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        activity VARCHAR(48) NOT NULL,
        outcome ENUM('pending','success','error') NOT NULL,
        actor_type ENUM('staff','patient','anonymous','system') NOT NULL,
        actor_id BIGINT UNSIGNED NULL,
        staff_name VARCHAR(100) NULL,
        staff_role ENUM('admin','secretaria') NULL,
        reference_id BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_audit_activity_id (activity, id),
        INDEX idx_audit_role_id (staff_role, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS staff_medication_consultations (
        audit_id BIGINT UNSIGNED PRIMARY KEY,
        form_json MEDIUMTEXT NOT NULL,
        result_json MEDIUMTEXT NULL,
        FOREIGN KEY (audit_id) REFERENCES app_audit_events(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready = true;
}

function insertAuditEvent(
    string $activity,
    string $outcome,
    string $actorType,
    ?int $actorId = null,
    ?array $staff = null,
    ?int $referenceId = null,
): int {
    ensureAuditStorage();
    $stmt = db()->prepare('INSERT INTO app_audit_events
        (activity, outcome, actor_type, actor_id, staff_name, staff_role, reference_id, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
    $stmt->execute([
        $activity, $outcome, $actorType, $actorId ?? $staff['id'] ?? null,
        $staff['name'] ?? null, $staff['role'] ?? null, $referenceId,
    ]);
    return (int)db()->lastInsertId();
}

function recordAuditEvent(
    string $activity,
    string $actorType,
    ?int $actorId = null,
    ?array $staff = null,
    ?int $referenceId = null,
    string $outcome = 'success',
): void {
    try {
        insertAuditEvent($activity, $outcome, $actorType, $actorId, $staff, $referenceId);
    } catch (Throwable) {
        error_log('Falha ao gravar evento de auditoria: ' . $activity);
    }
}

function startMedicationConsultation(array $staff, array $fields): int {
    ensureAuditStorage();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $id = insertAuditEvent('staff_medication_consultation', 'pending', 'staff', staff: $staff);
        $stmt = $pdo->prepare('INSERT INTO staff_medication_consultations (audit_id, form_json) VALUES (?, ?)');
        $stmt->execute([$id, json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $pdo->commit();
        return $id;
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function finishMedicationConsultation(int $id, ?array $result): void {
    $stmt = db()->prepare("UPDATE app_audit_events a
        INNER JOIN staff_medication_consultations c ON c.audit_id=a.id
        SET a.outcome=?, c.result_json=? WHERE a.id=? AND a.outcome='pending'");
    $stmt->execute([
        $result === null ? 'error' : 'success',
        $result === null ? null : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        $id,
    ]);
}

function requireAuditAdmin(): array {
    $staff = requireAdmin();
    $stmt = db()->prepare('SELECT id, name, email, role FROM admin_users WHERE id=?');
    $stmt->execute([(int)$staff['id']]);
    $current = $stmt->fetch();
    if (!$current || $current['role'] !== 'admin') {
        respond(['error' => 'A auditoria é exclusiva do administrador.'], 403);
    }
    return $current;
}

function listAuditEvents(): never {
    requireAuditAdmin();
    ensureAuditStorage();

    $scope = $_GET['scope'] ?? 'all';
    $where = match ($scope) {
        'all' => '1=1',
        'consultations' => "activity='staff_medication_consultation'",
        'secretaria' => "activity='staff_medication_consultation' AND staff_role='secretaria'",
        default => null,
    };
    $before = $_GET['before'] ?? '';
    if ($where === null || !is_string($before) || ($before !== '' && !ctype_digit($before))) {
        respond(['error' => 'Filtro de auditoria inválido.'], 422);
    }

    $sql = "SELECT id, activity, outcome, actor_type, actor_id, staff_name, staff_role, reference_id, created_at
        FROM app_audit_events WHERE {$where}";
    if ($before !== '') $sql .= ' AND id < ?';
    $stmt = db()->prepare($sql . ' ORDER BY id DESC LIMIT 51');
    $stmt->execute($before === '' ? [] : [$before]);
    $events = $stmt->fetchAll();
    $more = count($events) > 50;
    if ($more) array_pop($events);
    respond(['data' => ['events' => $events, 'next' => $more ? (string)end($events)['id'] : null]]);
}

function viewAuditedMedicationConsultation(int $id): never {
    $staff = requireAuditAdmin();
    ensureAuditStorage();
    $stmt = db()->prepare('SELECT a.id, a.staff_name, a.staff_role, a.outcome, a.created_at, c.form_json, c.result_json
        FROM staff_medication_consultations c INNER JOIN app_audit_events a ON a.id=c.audit_id WHERE c.audit_id=?');
    $stmt->execute([$id]);
    $record = $stmt->fetch();
    if (!$record) respond(['error' => 'Consulta não encontrada.'], 404);
    $record['form'] = json_decode($record['form_json'], true, 512, JSON_THROW_ON_ERROR);
    $record['result'] = $record['result_json'] === null ? null : json_decode($record['result_json'], true, 512, JSON_THROW_ON_ERROR);
    unset($record['form_json'], $record['result_json']);
    recordAuditEvent('audit_consultation_viewed', 'staff', staff: $staff, referenceId: $id);
    respond(['data' => $record]);
}
