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
    db()->exec("CREATE TABLE IF NOT EXISTS audit_medication_searches (
        medication_key VARCHAR(220) COLLATE utf8mb4_bin NOT NULL,
        source ENUM('staff','patient') NOT NULL,
        medication_name VARCHAR(220) NOT NULL,
        search_count BIGINT UNSIGNED NOT NULL DEFAULT 1,
        last_searched_at DATETIME NOT NULL,
        PRIMARY KEY (medication_key, source)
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

function countMedicationSearches(string $source, array $names): void {
    $namesByKey = [];
    foreach ($names as $name) {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name !== '') $namesByKey[mb_strtolower($name)] ??= $name;
    }
    ksort($namesByKey, SORT_STRING);

    $stmt = db()->prepare('INSERT INTO audit_medication_searches
        (medication_key, source, medication_name, last_searched_at)
        VALUES (?, ?, ?, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE search_count=search_count+1, last_searched_at=UTC_TIMESTAMP()');
    foreach ($namesByKey as $key => $name) {
        $stmt->execute([$key, $source, $name]);
    }
}

function finishMedicationConsultation(int $id, ?array $result, array $names = []): void {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE app_audit_events a
            INNER JOIN staff_medication_consultations c ON c.audit_id=a.id
            SET a.outcome=?, c.result_json=? WHERE a.id=? AND a.outcome='pending'");
        $stmt->execute([
            $result === null ? 'error' : 'success',
            $result === null ? null : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $id,
        ]);
        if ($result !== null && $stmt->rowCount() > 0) countMedicationSearches('staff', $names);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

function recordPatientMedicationConsultation(int $accountId, array $names): void {
    ensureAuditStorage();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        insertAuditEvent('patient_medication_consultation', 'success', 'patient', $accountId);
        countMedicationSearches('patient', $names);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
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
    $user = requireAuditAdmin();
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
    respond(['data' => ['user' => $user, 'events' => $events, 'next' => $more ? (string)end($events)['id'] : null]]);
}

function listAuditedMedicationSearches(): never {
    $user = requireAuditAdmin();
    ensureAuditStorage();
    $query = $_GET['q'] ?? '';
    $after = $_GET['after'] ?? '';
    if (!is_string($query) || mb_strlen($query) > 220 || !is_string($after) || mb_strlen($after) > 220) {
        respond(['error' => 'Filtro de medicamentos inválido.'], 422);
    }

    $search = strtr(mb_strtolower(trim($query)), ['!' => '!!', '%' => '!%', '_' => '!_']);
    $stmt = db()->prepare("SELECT medication_key, MIN(medication_name) AS name,
        SUM(CASE WHEN source='staff' THEN search_count ELSE 0 END) AS staff_count,
        SUM(CASE WHEN source='patient' THEN search_count ELSE 0 END) AS patient_count,
        SUM(search_count) AS total_count, MAX(last_searched_at) AS last_searched_at
        FROM audit_medication_searches
        WHERE medication_key > ? AND medication_key LIKE ? ESCAPE '!'
        GROUP BY medication_key ORDER BY medication_key LIMIT 51");
    $stmt->execute([$after, '%' . $search . '%']);
    $rows = $stmt->fetchAll();
    $more = count($rows) > 50;
    if ($more) array_pop($rows);
    respond(['data' => ['user' => $user, 'medications' => $rows, 'next' => $more ? end($rows)['medication_key'] : null]]);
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
