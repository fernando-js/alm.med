<?php
declare(strict_types=1);

const PATIENT_FILE_MAX_BYTES = 10 * 1024 * 1024;
const PATIENT_FILE_LIMIT = 10;

function ensurePatientAccountStorage(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS patient_accounts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(180) NOT NULL,
        email VARCHAR(190) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        verified_at DATETIME NULL,
        session_version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS patient_account_tokens (
        token_hash CHAR(64) PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL,
        purpose ENUM('verify','reset') NOT NULL,
        expires_at DATETIME NOT NULL,
        INDEX idx_patient_account_token_owner (account_id, purpose),
        INDEX idx_patient_account_token_expiry (expires_at),
        FOREIGN KEY (account_id) REFERENCES patient_accounts(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensurePatientPortalStorage(): void {
    ensurePatientAccountStorage();
    ensurePreAssessmentStorage();
    db()->exec("CREATE TABLE IF NOT EXISTS patient_portal_assessments (
        assessment_id BIGINT UNSIGNED PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL,
        request_id CHAR(36) NOT NULL,
        patient_name VARCHAR(180) NOT NULL,
        birth_date DATE NOT NULL,
        whatsapp VARCHAR(60) NOT NULL,
        email VARCHAR(190) NOT NULL,
        address TEXT NOT NULL,
        city VARCHAR(120) NULL,
        UNIQUE KEY idx_portal_assessment_request (account_id, request_id),
        INDEX idx_portal_assessment_owner (account_id, assessment_id),
        FOREIGN KEY (assessment_id) REFERENCES pre_anesthetic_assessments(id) ON DELETE CASCADE,
        FOREIGN KEY (account_id) REFERENCES patient_accounts(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS patient_assessment_files (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        assessment_id BIGINT UNSIGNED NOT NULL,
        storage_key CHAR(64) NOT NULL UNIQUE,
        checksum CHAR(64) NOT NULL,
        original_name VARCHAR(180) NOT NULL,
        size_bytes INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY idx_patient_file_checksum (assessment_id, checksum),
        FOREIGN KEY (assessment_id) REFERENCES patient_portal_assessments(assessment_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensureSubmissionRateLimitStorage(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS submission_rate_limits (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        scope_hash CHAR(64) NOT NULL UNIQUE,
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        INDEX idx_submission_rate_first_seen (first_seen_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function enforcePortalRateLimit(string $scope, int $limit, int $seconds): void {
    ensureSubmissionRateLimitStorage();
    $key = hash('sha256', $scope);
    $cutoff = "DATE_SUB(NOW(), INTERVAL {$seconds} SECOND)";
    $update = db()->prepare("INSERT INTO submission_rate_limits (scope_hash, attempts, first_seen_at, last_seen_at)
        VALUES (?, 1, NOW(), NOW())
        ON DUPLICATE KEY UPDATE attempts=IF(first_seen_at <= {$cutoff}, 1, attempts + 1),
        first_seen_at=IF(first_seen_at <= {$cutoff}, NOW(), first_seen_at), last_seen_at=NOW()");
    $update->execute([$key]);
    $read = db()->prepare('SELECT attempts FROM submission_rate_limits WHERE scope_hash=?');
    $read->execute([$key]);
    if ((int)$read->fetchColumn() > $limit) {
        header('Retry-After: ' . $seconds);
        respond(['error' => 'Muitas tentativas. Aguarde antes de tentar novamente.'], 429);
    }
}

function patientAccount(): ?array {
    $session = $_SESSION['patient_account'] ?? null;
    if (!$session) return null;

    if ($session['last_seen'] < time() - 1800 || $session['signed_in_at'] < time() - 28800) {
        unset($_SESSION['patient_account']);
        return null;
    }

    $stmt = db()->prepare('SELECT id, name, email, session_version FROM patient_accounts WHERE id=? AND verified_at IS NOT NULL');
    $stmt->execute([$session['id']]);
    $account = $stmt->fetch();
    if (!$account || (int)$account['session_version'] !== $session['version']) {
        unset($_SESSION['patient_account']);
        return null;
    }

    $_SESSION['patient_account']['last_seen'] = time();
    return ['id' => (int)$account['id'], 'name' => $account['name'], 'email' => $account['email']];
}

function requirePatientAccount(): array {
    $account = patientAccount();
    if (!$account) respond(['error' => 'Entre na sua conta para continuar.'], 401);
    return $account;
}

function patientCsrfToken(): string {
    return $_SESSION['patient_csrf'] ??= bin2hex(random_bytes(32));
}

function requirePatientCsrf(): void {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!isset($_SESSION['patient_csrf']) || !hash_equals($_SESSION['patient_csrf'], $token)) {
        respond(['error' => 'Sua sessão expirou. Recarregue a página e tente novamente.'], 403);
    }
}

function patientJsonPayload(int $maxBytes = 16384): array {
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1) ?: '';
    if (strlen($raw) > $maxBytes) respond(['error' => 'O formulário ultrapassou o tamanho permitido.'], 413);
    $data = json_decode($raw, true);
    if (!is_array($data)) respond(['error' => 'Dados inválidos.'], 400);
    return $data;
}

function patientEmail(array $payload): string {
    $email = is_string($payload['email'] ?? null) ? strtolower(trim($payload['email'])) : '';
    if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(['error' => 'Informe um e-mail válido.'], 422);
    }
    return $email;
}

function requireNewPatientPassword(string $password): void {
    if (str_contains($password, "\0") || mb_strlen($password) < 12 || strlen($password) > 72) {
        respond(['error' => 'Use uma senha com pelo menos 12 caracteres e até 72 bytes.'], 422);
    }
}

function sendPatientAccountToken(array $account, string $purpose): void {
    global $config;
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    db()->exec('DELETE FROM patient_account_tokens WHERE expires_at <= NOW()');
    $insert = db()->prepare('INSERT INTO patient_account_tokens (account_id, purpose, token_hash, expires_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))');
    $insert->execute([(int)$account['id'], $purpose, $hash]);

    $action = $purpose === 'verify' ? 'verificar' : 'redefinir';
    $subject = $purpose === 'verify' ? 'Confirme seu e-mail na ALM Anestesia' : 'Redefina sua senha na ALM Anestesia';
    $url = siteUrl('/paciente?acao=' . $action . '#token=' . $token);
    $from = filter_var($config['app']['patient_mail_from_email'] ?? '', FILTER_VALIDATE_EMAIL) ?: 'contato@alm.med.br';
    $headers = "From: ALM Anestesia <{$from}>\r\nContent-Type: text/plain; charset=UTF-8";
    try {
        if (mail($account['email'], $subject, "Acesse o link em até uma hora:\n\n{$url}\n\nSe você não fez este pedido, pode ignorar a mensagem.", $headers)) {
            return;
        }
    } catch (Throwable) {
        // Keep the public response the same for registered and unregistered addresses.
    }
    $delete = db()->prepare('DELETE FROM patient_account_tokens WHERE token_hash=?');
    $delete->execute([$hash]);
    error_log('Não foi possível enviar o e-mail do portal do paciente.');
}

function redeemPatientAccountToken(string $token, string $purpose, string $password, string $name): int {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        respond(['error' => 'Link inválido ou expirado. Solicite um novo e-mail.'], 422);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare('SELECT account_id FROM patient_account_tokens WHERE token_hash=? AND purpose=? AND expires_at > NOW()');
        $stmt->execute([$hash, $purpose]);
        $accountId = $stmt->fetchColumn();
        if (!$accountId) {
            $pdo->rollBack();
            respond(['error' => 'Link inválido ou expirado. Solicite um novo e-mail.'], 422);
        }

        // Lock the account before consuming any of its tokens.
        $lock = $pdo->prepare('SELECT id FROM patient_accounts WHERE id=? FOR UPDATE');
        $lock->execute([$accountId]);
        $consume = $pdo->prepare('DELETE FROM patient_account_tokens WHERE token_hash=? AND expires_at > NOW()');
        $consume->execute([$hash]);
        if (!$consume->rowCount()) {
            $pdo->rollBack();
            respond(['error' => 'Link inválido ou expirado. Solicite um novo e-mail.'], 422);
        }

        if ($purpose === 'verify') {
            $update = $pdo->prepare('UPDATE patient_accounts SET name=?, password_hash=?, verified_at=NOW() WHERE id=? AND verified_at IS NULL');
            $update->execute([$name, password_hash($password, PASSWORD_DEFAULT), $accountId]);
        } else {
            $update = $pdo->prepare('UPDATE patient_accounts SET password_hash=?, session_version=session_version+1 WHERE id=? AND verified_at IS NOT NULL');
            $update->execute([password_hash($password, PASSWORD_DEFAULT), $accountId]);
            unset($_SESSION['patient_account']);
        }

        $delete = $pdo->prepare('DELETE FROM patient_account_tokens WHERE account_id=? AND purpose=?');
        $delete->execute([$accountId, $purpose]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
    return (int)$accountId;
}

function handlePatientAuth(string $action): never {
    requirePatientCsrf();
    $payload = patientJsonPayload();
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    if ($action === 'logout') {
        $accountId = (int)($_SESSION['patient_account']['id'] ?? 0);
        if ($accountId) recordAuditEvent('patient_logout', 'patient', $accountId);
        $_SESSION = [];
        session_regenerate_id(true);
        respond(['data' => ['user' => null, 'csrfToken' => patientCsrfToken()]]);
    }

    enforcePortalRateLimit("portal-auth:{$action}:ip:{$ip}", 30, 900);
    ensurePatientAccountStorage();
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';

    if ($action === 'verify' || $action === 'reset') {
        requireNewPatientPassword($password);
        $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
        if ($action === 'verify' && ($name === '' || mb_strlen($name) > 180)) {
            respond(['error' => 'Informe seu nome.'], 422);
        }
        $token = is_string($payload['token'] ?? null) ? $payload['token'] : '';
        $accountId = redeemPatientAccountToken($token, $action, $password, $name);
        recordAuditEvent($action === 'verify' ? 'patient_account_verified' : 'patient_password_reset', 'patient', $accountId);
        respond(['data' => ['updated' => true]]);
    }

    $email = patientEmail($payload);
    enforcePortalRateLimit("portal-auth:{$action}:email:{$email}", $action === 'login' ? 8 : 3, 900);
    $stmt = db()->prepare('SELECT id, name, email, password_hash, verified_at, session_version FROM patient_accounts WHERE email=?');
    $stmt->execute([$email]);
    $account = $stmt->fetch();

    if ($action === 'login') {
        $hash = $account['password_hash'] ?? '$2y$12$7fCf9CzKLqmiFYVrtBfIS.MUlkbdMkzjPmvx8H8McoCShboH2.lQi';
        $valid = strlen($password) <= 72 && !str_contains($password, "\0") && password_verify($password, $hash);
        if (!$valid || !$account) {
            recordAuditEvent('patient_login', $account ? 'patient' : 'anonymous', isset($account['id']) ? (int)$account['id'] : null, outcome: 'error');
            respond(['error' => 'E-mail ou senha inválidos.'], 401);
        }
        if (!$account['verified_at']) respond(['error' => 'Confirme seu e-mail antes de entrar.'], 403);

        session_regenerate_id(true);
        unset($_SESSION['patient_csrf']);
        $_SESSION['patient_account'] = [
            'id' => (int)$account['id'], 'version' => (int)$account['session_version'],
            'last_seen' => time(), 'signed_in_at' => time(),
        ];
        recordAuditEvent('patient_login', 'patient', (int)$account['id']);
        respond(['data' => [
            'user' => ['id' => (int)$account['id'], 'name' => $account['name'], 'email' => $account['email']],
            'csrfToken' => patientCsrfToken(),
        ]]);
    }

    if ($action === 'register') {
        if (!$account) {
            try {
                $insert = db()->prepare('INSERT INTO patient_accounts (name, email, password_hash) VALUES (?, ?, ?)');
                $insert->execute(['', $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
                $account = ['id' => (int)db()->lastInsertId(), 'email' => $email, 'verified_at' => null];
                recordAuditEvent('patient_account_created', 'patient', $account['id']);
            } catch (PDOException $exception) {
                if ((int)($exception->errorInfo[1] ?? 0) !== 1062) throw $exception;
            }
        }
        if ($account && !$account['verified_at']) sendPatientAccountToken($account, 'verify');
    }

    if ($action === 'resend' && $account && !$account['verified_at']) sendPatientAccountToken($account, 'verify');
    if ($action === 'forgot' && $account && $account['verified_at']) sendPatientAccountToken($account, 'reset');

    respond(['data' => ['accepted' => true]], 202);
}

function previousPatientAssessment(int $accountId, string $requestId): ?int {
    $stmt = db()->prepare('SELECT assessment_id FROM patient_portal_assessments WHERE account_id=? AND request_id=?');
    $stmt->execute([$accountId, $requestId]);
    return (int)$stmt->fetchColumn() ?: null;
}

function confirmPatientAssessment(int $assessmentId): never {
    respond(['data' => ['assessmentId' => $assessmentId, 'reviewPath' => '/paciente?avaliacao=' . $assessmentId]]);
}

function assessmentStatusLabel(string $status): string {
    return match ($status) {
        'awaiting_medical_review' => 'Aguardando avaliação médica final',
        'reviewed' => 'Avaliação revisada pela equipe médica',
        'contacted' => 'Contato realizado pela equipe',
        'archived' => 'Atendimento arquivado',
        'new' => 'Recebido pela equipe',
        default => 'Em acompanhamento pela equipe',
    };
}

function patientAssessmentFiles(int $assessmentId): array {
    $stmt = db()->prepare('SELECT id, original_name, size_bytes, created_at FROM patient_assessment_files WHERE assessment_id=? ORDER BY id');
    $stmt->execute([$assessmentId]);
    return $stmt->fetchAll();
}

function patientFileDirectory(bool $create = false): string {
    global $config;
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!$root || $root === DIRECTORY_SEPARATOR) throw new RuntimeException('Document root indisponível.');
    $configured = (string)($config['app']['patient_file_directory'] ?? '');
    $path = $configured !== '' ? rtrim($configured, '/') : dirname($root) . '/alm-patient-files';
    if (!str_starts_with($path, '/') || in_array(basename($path), ['.', '..'], true)) {
        throw new RuntimeException('Diretório de arquivos do paciente inválido.');
    }
    $parent = realpath(dirname($path));
    $directory = $parent ? $parent . '/' . basename($path) : '';
    if ($directory === '' || str_starts_with($directory . '/', $root . '/') || is_link($directory)) {
        throw new RuntimeException('O armazenamento de pacientes precisa ficar fora da raiz pública.');
    }
    if ($create && !is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Não foi possível criar o armazenamento de arquivos.');
    }
    return $directory;
}

function uploadPatientAssessmentFile(int $assessmentId, int $accountId): never {
    $file = $_FILES['file'] ?? null;
    if (!$file || in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        respond(['error' => 'Selecione um arquivo de até 10 MB.'], 422);
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        respond(['error' => 'O arquivo não foi recebido por completo.'], 422);
    }

    $size = filesize($file['tmp_name']);
    if ($size === false || $size === 0 || $size > PATIENT_FILE_MAX_BYTES) {
        respond(['error' => 'Selecione um arquivo de até 10 MB.'], 422);
    }
    $name = basename(str_replace('\\', '/', $file['name']));
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
    $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($types[$extension]) || $types[$extension] !== $type) {
        respond(['error' => 'Envie um arquivo PDF, JPG ou PNG válido.'], 422);
    }
    $stem = preg_replace('/[\p{C}]/u', '', pathinfo($name, PATHINFO_FILENAME)) ?? 'documento';
    $name = (mb_substr(trim($stem), 0, 170) ?: 'documento') . '.' . $extension;
    $checksum = hash_file('sha256', $file['tmp_name']);

    $pdo = db();
    $pdo->beginTransaction();
    $destination = null;
    try {
        $assessment = $pdo->prepare('SELECT a.status FROM patient_portal_assessments p
            INNER JOIN pre_anesthetic_assessments a ON a.id=p.assessment_id
            WHERE p.assessment_id=? AND p.account_id=? FOR UPDATE');
        $assessment->execute([$assessmentId, $accountId]);
        $status = $assessment->fetchColumn();
        if (!$status || $status === 'archived') {
            $pdo->rollBack();
            respond(['error' => 'Avaliação indisponível para envio.'], 404);
        }

        $fileQuery = $pdo->prepare('SELECT id FROM patient_assessment_files WHERE assessment_id=? AND checksum=?');
        $fileQuery->execute([$assessmentId, $checksum]);
        if ($fileQuery->fetchColumn()) {
            $pdo->commit();
            respond(['data' => patientAssessmentFiles($assessmentId)]);
        }

        $count = $pdo->prepare('SELECT COUNT(*) FROM patient_assessment_files WHERE assessment_id=?');
        $count->execute([$assessmentId]);
        if ((int)$count->fetchColumn() >= PATIENT_FILE_LIMIT) {
            $pdo->rollBack();
            respond(['error' => 'Esta avaliação já tem 10 arquivos.'], 422);
        }

        $key = bin2hex(random_bytes(32));
        $path = patientFileDirectory(true) . '/' . $key;
        if (!move_uploaded_file($file['tmp_name'], $path)) throw new RuntimeException('Falha ao gravar arquivo do paciente.');
        $destination = $path;
        if (!chmod($path, 0600)) throw new RuntimeException('Falha ao restringir acesso ao arquivo.');
        $insert = $pdo->prepare('INSERT INTO patient_assessment_files (assessment_id, storage_key, checksum, original_name, size_bytes)
            VALUES (?, ?, ?, ?, ?)');
        $insert->execute([$assessmentId, $key, $checksum, $name, $size]);
        $touchAssessment = $pdo->prepare('UPDATE pre_anesthetic_assessments SET updated_at=NOW() WHERE id=?');
        $touchAssessment->execute([$assessmentId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($destination !== null) unlink($destination);
        throw $exception;
    }
    recordAuditEvent('patient_file_uploaded', 'patient', $accountId, referenceId: $assessmentId);
    respond(['data' => patientAssessmentFiles($assessmentId)], 201);
}

function downloadPatientAssessmentFile(int $assessmentId, int $fileId, ?int $accountId = null): never {
    $sql = 'SELECT f.storage_key, f.original_name, f.size_bytes FROM patient_assessment_files f
        INNER JOIN patient_portal_assessments p ON p.assessment_id=f.assessment_id
        WHERE f.id=? AND f.assessment_id=?';
    $params = [$fileId, $assessmentId];
    if ($accountId !== null) {
        $sql .= ' AND p.account_id=?';
        $params[] = $accountId;
    }
    $query = db()->prepare($sql);
    $query->execute($params);
    $file = $query->fetch();
    if (!$file) respond(['error' => 'Arquivo não encontrado.'], 404);

    $path = patientFileDirectory() . '/' . $file['storage_key'];
    $stream = is_file($path) && !is_link($path) ? @fopen($path, 'rb') : false;
    if (!$stream) respond(['error' => 'Arquivo não encontrado.'], 404);
    if ($accountId === null) {
        recordAuditEvent('staff_file_downloaded', 'staff', staff: $_SESSION['admin_user'], referenceId: $assessmentId);
    } else {
        recordAuditEvent('patient_file_downloaded', 'patient', $accountId, referenceId: $assessmentId);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Cache-Control: no-store, private');
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($file['original_name']));
    header('Content-Length: ' . $file['size_bytes']);
    fpassthru($stream);
    fclose($stream);
    exit;
}
