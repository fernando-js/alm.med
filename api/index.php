<?php
declare(strict_types=1);
const ALM_API_VERSION = 'patient-portal-v2-documents';

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = preg_replace('#^/api(?=/|$)#', '', $path) ?: '/';
$isPortalRequest = str_starts_with($path, '/portal/') || $path === '/pre-assessment';
require __DIR__ . '/config/bootstrap.php';
require __DIR__ . '/config/patient-portal.php';
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method === 'GET' && $path === '/health') respond(['status' => 'ok', 'app' => 'alm-api', 'version' => ALM_API_VERSION]);
function ensurePreAssessmentStorage(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS patients (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(180) NOT NULL,
        cpf VARCHAR(20) NOT NULL UNIQUE,
        birth_date DATE NULL,
        whatsapp VARCHAR(60) NOT NULL,
        email VARCHAR(190) NULL,
        address TEXT NULL,
        city VARCHAR(120) NULL,
        consent_accepted_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_patients_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("CREATE TABLE IF NOT EXISTS pre_anesthetic_assessments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        patient_id BIGINT UNSIGNED NOT NULL,
        surgery_date DATE NULL,
        surgeon_name VARCHAR(180) NULL,
        hospital VARCHAR(180) NULL,
        procedure_name VARCHAR(220) NOT NULL,
        anesthesia_type VARCHAR(160) NULL,
        allergies TEXT NULL,
        previous_surgeries TEXT NULL,
        current_medications TEXT NULL,
        known_conditions TEXT NULL,
        smoking TEXT NULL,
        alcohol_use TEXT NULL,
        functional_capacity TEXT NULL,
        cardiovascular_symptoms TEXT NULL,
        respiratory_symptoms TEXT NULL,
        dental_status TEXT NULL,
        exams TEXT NULL,
        anesthesia_problems TEXT NULL,
        observations TEXT NULL,
        ai_report MEDIUMTEXT NULL,
        ai_report_generated_at DATETIME NULL,
        report_status ENUM('pending','generated','failed') NOT NULL DEFAULT 'pending',
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        status ENUM('new','awaiting_medical_review','reviewed','contacted','archived') NOT NULL DEFAULT 'awaiting_medical_review',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_pre_anesthetic_patient_created (patient_id, created_at),
        INDEX idx_pre_anesthetic_status_created (status, created_at),
        CONSTRAINT fk_pre_anesthetic_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("CREATE TABLE IF NOT EXISTS patient_access_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        patient_id BIGINT UNSIGNED NOT NULL,
        assessment_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        purpose ENUM('status') NOT NULL DEFAULT 'status',
        expires_at DATETIME NOT NULL,
        access_count INT UNSIGNED NOT NULL DEFAULT 0,
        last_accessed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_patient_access_assessment (assessment_id),
        INDEX idx_patient_access_expires (expires_at),
        CONSTRAINT fk_patient_access_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
        CONSTRAINT fk_patient_access_assessment FOREIGN KEY (assessment_id) REFERENCES pre_anesthetic_assessments(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("CREATE TABLE IF NOT EXISTS pre_anesthetic_documents (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        assessment_id BIGINT UNSIGNED NOT NULL,
        document_type ENUM('laudo_cardiologista','exames_laboratorio','comprovante_pix') NOT NULL,
        original_name VARCHAR(255) NOT NULL,
        stored_name VARCHAR(120) NOT NULL,
        mime_type VARCHAR(100) NOT NULL,
        size_bytes BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_pre_anesthetic_documents_assessment_type (assessment_id, document_type),
        CONSTRAINT fk_pre_anesthetic_documents_assessment FOREIGN KEY (assessment_id) REFERENCES pre_anesthetic_assessments(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function documentUploadLimits(): array {
    global $config;
    $uploads = is_array($config['uploads'] ?? null) ? $config['uploads'] : [];
    return [
        'max_file_bytes' => max(1024, min((int)($uploads['max_file_bytes'] ?? 10485760), 26214400)),
        'max_total_bytes' => max(1024, min((int)($uploads['max_total_bytes'] ?? 31457280), 52428800)),
        'max_files' => max(1, min((int)($uploads['max_files'] ?? 12), 20)),
    ];
}

function documentUploadBaseDir(): string {
    global $config;
    $configured = trim((string)($config['uploads']['dir'] ?? ''));
    if ($configured !== '') {
        return rtrim($configured, DIRECTORY_SEPARATOR);
    }

    // api/index.php fica em public_html/api; o padrão fica ao lado de
    // public_html e de alm-config, fora da raiz pública do site.
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'alm-uploads';
}

function documentUploadDirIsPublic(string $baseDir): bool {
    $isAbsolute = str_starts_with($baseDir, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $baseDir);
    if (!$isAbsolute) return true;
    $normalizedBase = rtrim(str_replace('\\', '/', $baseDir), '/');
    $realBase = realpath($baseDir);
    if ($realBase) $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/');
    $publicDir = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    $normalizedPublic = rtrim(str_replace('\\', '/', $publicDir), '/');
    return $normalizedBase === $normalizedPublic || str_starts_with($normalizedBase . '/', $normalizedPublic . '/');
}

function ensureDocumentUploadDir(int $assessmentId): string {
    $baseDir = documentUploadBaseDir();
    if (documentUploadDirIsPublic($baseDir)) {
        throw new RuntimeException('Diretório de uploads configurado dentro da pasta pública do site.');
    }

    $dir = $baseDir . DIRECTORY_SEPARATOR . 'pre-assessments' . DIRECTORY_SEPARATOR . $assessmentId;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Não foi possível criar a pasta segura de documentos no servidor.');
    }
    @chmod($baseDir, 0700);
    @chmod(dirname($dir), 0700);
    @chmod($dir, 0700);
    if (!is_writable($dir)) {
        throw new RuntimeException('A pasta segura de documentos não tem permissão de escrita no servidor.');
    }
    return $dir;
}

function assertDocumentUploadStorageReady(): void {
    $baseDir = documentUploadBaseDir();
    if (documentUploadDirIsPublic($baseDir)) {
        respond(['error' => 'Envio de documentos temporariamente indisponível. Entre em contato com a ALM.'], 503);
    }
    $dir = $baseDir . DIRECTORY_SEPARATOR . 'pre-assessments';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        respond(['error' => 'Envio de documentos temporariamente indisponível. Entre em contato com a ALM.'], 503);
    }
    @chmod($baseDir, 0700);
    @chmod($dir, 0700);
    if (!is_writable($dir)) {
        respond(['error' => 'Envio de documentos temporariamente indisponível. Entre em contato com a ALM.'], 503);
    }
}

function normalizedUploadedFiles(): array {
    $fields = [
        'cardiologist_report' => 'laudo_cardiologista',
        'lab_exams' => 'exames_laboratorio',
        'pix_receipt' => 'comprovante_pix',
    ];
    $files = [];
    foreach ($fields as $field => $type) {
        if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) continue;
        $upload = $_FILES[$field];
        $names = is_array($upload['name'] ?? null) ? $upload['name'] : [$upload['name'] ?? ''];
        foreach ($names as $index => $name) {
            $error = is_array($upload['error'] ?? null) ? (int)($upload['error'][$index] ?? UPLOAD_ERR_NO_FILE) : (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE || trim((string)$name) === '') continue;
            $files[] = [
                'type' => $type,
                'name' => (string)$name,
                'tmp_name' => is_array($upload['tmp_name'] ?? null) ? (string)($upload['tmp_name'][$index] ?? '') : (string)($upload['tmp_name'] ?? ''),
                'error' => $error,
                'size' => is_array($upload['size'] ?? null) ? (int)($upload['size'][$index] ?? 0) : (int)($upload['size'] ?? 0),
            ];
        }
    }
    return $files;
}

function validateUploadedDocuments(array $files): array {
    $limits = documentUploadLimits();
    if (count($files) > $limits['max_files']) {
        respond(['error' => 'Envie no máximo ' . $limits['max_files'] . ' arquivos por pré-avaliação.'], 422);
    }

    $allowed = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];
    $perTypeLimits = ['laudo_cardiologista' => 3, 'exames_laboratorio' => 10, 'comprovante_pix' => 3];
    $counts = array_fill_keys(array_keys($perTypeLimits), 0);
    $totalBytes = 0;
    $validated = [];

    foreach ($files as $file) {
        $counts[$file['type']]++;
        if ($counts[$file['type']] > $perTypeLimits[$file['type']]) {
            respond(['error' => 'Quantidade de arquivos excedida para um dos tipos de documento.'], 422);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || $file['tmp_name'] === '' || !is_uploaded_file($file['tmp_name'])) {
            $message = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Um arquivo excede o tamanho permitido pelo servidor.'
                : 'Falha no envio de um arquivo. Tente novamente.';
            respond(['error' => $message], 422);
        }
        $size = filesize($file['tmp_name']);
        if ($size === false || $size <= 0 || $size !== $file['size']) {
            respond(['error' => 'Arquivo vazio ou inválido.'], 422);
        }
        if ($size > $limits['max_file_bytes']) {
            respond(['error' => 'Cada arquivo pode ter no máximo ' . round($limits['max_file_bytes'] / 1048576, 1) . ' MB.'], 422);
        }
        $totalBytes += $size;
        if ($totalBytes > $limits['max_total_bytes']) {
            respond(['error' => 'O total de arquivos pode ter no máximo ' . round($limits['max_total_bytes'] / 1048576, 1) . ' MB.'], 422);
        }

        $originalName = mb_substr(basename(str_replace('\\', '/', $file['name'])), 0, 255);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!isset($allowed[$extension])) {
            respond(['error' => 'Envie somente arquivos PDF, JPG, PNG ou WEBP.'], 422);
        }

        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? (string)finfo_file($finfo, $file['tmp_name']) : '';
        if ($finfo) finfo_close($finfo);
        if ($mime !== $allowed[$extension]) {
            respond(['error' => 'O conteúdo de um arquivo não corresponde ao formato informado.'], 422);
        }
        if ($extension === 'pdf') {
            $handle = fopen($file['tmp_name'], 'rb');
            $header = $handle ? fread($handle, 5) : false;
            if ($handle) fclose($handle);
            if ($header !== '%PDF-') respond(['error' => 'Arquivo PDF inválido.'], 422);
        } elseif (@getimagesize($file['tmp_name']) === false) {
            respond(['error' => 'Arquivo de imagem inválido.'], 422);
        }

        $validated[] = [
            'type' => $file['type'],
            'original_name' => $originalName,
            'tmp_name' => $file['tmp_name'],
            'extension' => $extension === 'jpeg' ? 'jpg' : $extension,
            'mime_type' => $mime,
            'size_bytes' => $size,
        ];
    }

    return $validated;
}

function storeUploadedDocuments(int $assessmentId, array $documents): array {
    if (!$documents) return [];
    $dir = ensureDocumentUploadDir($assessmentId);
    $storedPaths = [];
    try {
        $stmt = db()->prepare('INSERT INTO pre_anesthetic_documents (assessment_id, document_type, original_name, stored_name, mime_type, size_bytes) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($documents as $document) {
            $storedName = bin2hex(random_bytes(24)) . '.' . $document['extension'];
            $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
            if (!move_uploaded_file($document['tmp_name'], $destination)) {
                throw new RuntimeException('Não foi possível salvar um documento no servidor.');
            }
            @chmod($destination, 0600);
            $storedPaths[] = $destination;
            $stmt->execute([$assessmentId, $document['type'], $document['original_name'], $storedName, $document['mime_type'], $document['size_bytes']]);
        }
    } catch (Throwable $exception) {
        foreach ($storedPaths as $path) @unlink($path);
        throw $exception;
    }
    return $storedPaths;
}

function documentCountsByType(array $documents): array {
    $counts = ['laudo_cardiologista' => 0, 'exames_laboratorio' => 0, 'comprovante_pix' => 0];
    foreach ($documents as $document) {
        if (isset($counts[$document['type']])) $counts[$document['type']]++;
    }
    return $counts;
}

function ensureAdminStorage(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS admin_users (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(190) NOT NULL UNIQUE,
        role ENUM('admin','secretaria') NOT NULL DEFAULT 'admin',
        password_hash VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    addColumnIfMissing('admin_users', 'role', "role ENUM('admin','secretaria') NOT NULL DEFAULT 'admin' AFTER email");
}

function medicationGuidanceRuleSeeds(): array {
    $file = __DIR__ . '/data/medication_guidance_rules.php';
    if (!is_file($file)) return [];

    $rules = require $file;
    return is_array($rules) ? $rules : [];
}

function ensureMedicationGuidanceStorage(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS medication_guidance_rules (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        rule_key VARCHAR(120) NOT NULL UNIQUE,
        category VARCHAR(120) NOT NULL,
        medication_aliases MEDIUMTEXT NOT NULL,
        condition_keywords MEDIUMTEXT NOT NULL,
        requires_condition TINYINT(1) NOT NULL DEFAULT 0,
        action_label VARCHAR(40) NOT NULL,
        action_text VARCHAR(180) NOT NULL,
        timing_text VARCHAR(255) NOT NULL,
        suspend_days_min TINYINT UNSIGNED NULL,
        suspend_days_max TINYINT UNSIGNED NULL,
        reason TEXT NOT NULL,
        source_label VARCHAR(180) NOT NULL,
        source_url VARCHAR(255) NOT NULL,
        priority INT NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_medication_guidance_active_priority (active, priority)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("CREATE TABLE IF NOT EXISTS medication_guidance_cache (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        medication_normalized VARCHAR(220) NOT NULL,
        context_hash CHAR(64) NOT NULL,
        context_normalized TEXT NOT NULL,
        medication_original VARCHAR(220) NOT NULL,
        guidance_json MEDIUMTEXT NOT NULL,
        source_type ENUM('table','ai','unmatched') NOT NULL DEFAULT 'ai',
        hit_count INT UNSIGNED NOT NULL DEFAULT 0,
        last_used_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_medication_context (medication_normalized, context_hash),
        INDEX idx_medication_cache_lookup (medication_normalized, context_hash),
        INDEX idx_medication_cache_updated (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    seedMedicationGuidanceRules();
}

function seedMedicationGuidanceRules(): void {
    static $seeded = false;
    if ($seeded) return;
    $seeded = true;

    $rules = medicationGuidanceRuleSeeds();
    if (!$rules) return;

    $stmt = db()->prepare("INSERT INTO medication_guidance_rules (
        rule_key, category, medication_aliases, condition_keywords, requires_condition,
        action_label, action_text, timing_text, suspend_days_min, suspend_days_max,
        reason, source_label, source_url, priority, active
    ) VALUES (
        :rule_key, :category, :medication_aliases, :condition_keywords, :requires_condition,
        :action_label, :action_text, :timing_text, :suspend_days_min, :suspend_days_max,
        :reason, :source_label, :source_url, :priority, 1
    ) ON DUPLICATE KEY UPDATE
        category=VALUES(category),
        medication_aliases=VALUES(medication_aliases),
        condition_keywords=VALUES(condition_keywords),
        requires_condition=VALUES(requires_condition),
        action_label=VALUES(action_label),
        action_text=VALUES(action_text),
        timing_text=VALUES(timing_text),
        suspend_days_min=VALUES(suspend_days_min),
        suspend_days_max=VALUES(suspend_days_max),
        reason=VALUES(reason),
        source_label=VALUES(source_label),
        source_url=VALUES(source_url),
        priority=VALUES(priority),
        active=1");

    foreach ($rules as $rule) {
        $stmt->execute([
            ':rule_key' => (string)$rule['rule_key'],
            ':category' => (string)$rule['category'],
            ':medication_aliases' => json_encode($rule['medication_aliases'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':condition_keywords' => json_encode($rule['condition_keywords'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':requires_condition' => !empty($rule['requires_condition']) ? 1 : 0,
            ':action_label' => (string)$rule['action_label'],
            ':action_text' => (string)$rule['action_text'],
            ':timing_text' => (string)$rule['timing_text'],
            ':suspend_days_min' => $rule['suspend_days_min'],
            ':suspend_days_max' => $rule['suspend_days_max'],
            ':reason' => (string)$rule['reason'],
            ':source_label' => (string)$rule['source_label'],
            ':source_url' => (string)$rule['source_url'],
            ':priority' => (int)($rule['priority'] ?? 0),
        ]);
    }
}

function normalizeClinicalText(string $value): string {
    $value = mb_strtolower(trim($value), 'UTF-8');
    $ascii = function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : false;
    $value = is_string($ascii) ? $ascii : $value;
    $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?: '';
    return trim(preg_replace('/\s+/', ' ', $value) ?: '');
}

function decodeRuleList(string $value): array {
    $decoded = json_decode($value, true);
    return is_array($decoded) ? array_values(array_filter(array_map('strval', $decoded))) : [];
}

function splitMedicationLines(string $medications): array {
    $parts = preg_split('/[\r\n;]+/', $medications) ?: [];
    $lines = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part !== '') $lines[] = mb_substr($part, 0, 220);
    }

    if (count($lines) === 1 && str_contains($lines[0], ',')) {
        $commaParts = preg_split('/,+/', $lines[0]) ?: [];
        $lines = [];
        foreach ($commaParts as $part) {
            $part = trim($part);
            if ($part !== '') $lines[] = mb_substr($part, 0, 220);
        }
    }

    return array_slice(array_values(array_unique($lines)), 0, 30);
}

function clinicalTextContainsAlias(string $normalizedHaystack, string $alias): bool {
    $normalizedAlias = normalizeClinicalText($alias);
    if ($normalizedAlias === '') return false;

    if (strlen($normalizedAlias) <= 4) {
        return (bool)preg_match('/(^|[^a-z0-9])' . preg_quote($normalizedAlias, '/') . '([^a-z0-9]|$)/', $normalizedHaystack);
    }

    return str_contains($normalizedHaystack, $normalizedAlias);
}

function clinicalTextContainsAny(string $normalizedHaystack, array $keywords): bool {
    foreach ($keywords as $keyword) {
        if (clinicalTextContainsAlias($normalizedHaystack, $keyword)) return true;
    }

    return false;
}

function loadMedicationGuidanceRules(): array {
    ensureMedicationGuidanceStorage();
    $stmt = db()->query('SELECT * FROM medication_guidance_rules WHERE active=1 ORDER BY priority DESC, id ASC');
    return $stmt->fetchAll();
}

function findMedicationRule(string $medicationLine, string $contextText, array $rules): ?array {
    $normalizedLine = normalizeClinicalText($medicationLine);
    $normalizedContext = normalizeClinicalText($medicationLine . ' ' . $contextText);

    foreach ($rules as $rule) {
        $aliases = decodeRuleList((string)$rule['medication_aliases']);
        if (!clinicalTextContainsAny($normalizedLine, $aliases)) continue;

        $conditionKeywords = decodeRuleList((string)$rule['condition_keywords']);
        if ((int)$rule['requires_condition'] === 1 && !clinicalTextContainsAny($normalizedContext, $conditionKeywords)) {
            continue;
        }

        return $rule;
    }

    return null;
}

function medicationCacheKey(string $medicationLine, string $contextText): array {
    $medicationNormalized = mb_substr(normalizeClinicalText($medicationLine), 0, 220);
    $contextNormalized = normalizeClinicalText($contextText);

    return [$medicationNormalized, hash('sha256', $contextNormalized), $contextNormalized];
}

function findMedicationGuidanceCache(string $medicationLine, string $contextText): ?array {
    ensureMedicationGuidanceStorage();
    [$medicationNormalized, $contextHash] = medicationCacheKey($medicationLine, $contextText);
    if ($medicationNormalized === '') return null;

    $stmt = db()->prepare("SELECT id, guidance_json FROM medication_guidance_cache WHERE medication_normalized=? AND context_hash=? AND source_type <> 'unmatched' LIMIT 1");
    $stmt->execute([$medicationNormalized, $contextHash]);
    $row = $stmt->fetch();
    if (!$row) return null;

    $guidance = json_decode((string)$row['guidance_json'], true);
    if (!is_array($guidance)) return null;

    $updateStmt = db()->prepare('UPDATE medication_guidance_cache SET hit_count=hit_count+1, last_used_at=NOW() WHERE id=?');
    $updateStmt->execute([(int)$row['id']]);

    $guidance['name'] = $medicationLine;
    $guidance['sourceType'] = 'cache';
    $guidance['sourceLabel'] = ($guidance['sourceLabel'] ?? '') === 'OpenAI fallback' ? 'Cache local (OpenAI fallback)' : ($guidance['sourceLabel'] ?? 'Cache local');

    return $guidance;
}

function saveMedicationGuidanceCache(string $medicationLine, string $contextText, array $item): void {
    ensureMedicationGuidanceStorage();
    [$medicationNormalized, $contextHash, $contextNormalized] = medicationCacheKey($medicationLine, $contextText);
    if ($medicationNormalized === '') return;

    $cacheItem = $item;
    $cacheItem['name'] = $medicationLine;
    $sourceType = in_array(($item['sourceType'] ?? ''), ['table', 'ai', 'unmatched'], true) ? $item['sourceType'] : 'ai';

    $stmt = db()->prepare("INSERT INTO medication_guidance_cache (
        medication_normalized, context_hash, context_normalized, medication_original, guidance_json, source_type, hit_count, last_used_at
    ) VALUES (?, ?, ?, ?, ?, ?, 0, NULL)
    ON DUPLICATE KEY UPDATE
        medication_original=VALUES(medication_original),
        guidance_json=VALUES(guidance_json),
        source_type=VALUES(source_type),
        context_normalized=VALUES(context_normalized)");
    $stmt->execute([
        $medicationNormalized,
        $contextHash,
        $contextNormalized,
        mb_substr($medicationLine, 0, 220),
        json_encode($cacheItem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $sourceType,
    ]);
}

function medicationItemFromRule(string $medicationLine, array $rule): array {
    return [
        'name' => $medicationLine,
        'category' => $rule['category'],
        'actionLabel' => $rule['action_label'],
        'actionText' => $rule['action_text'],
        'timingText' => $rule['timing_text'],
        'suspendDaysMin' => isset($rule['suspend_days_min']) ? (int)$rule['suspend_days_min'] : null,
        'suspendDaysMax' => isset($rule['suspend_days_max']) ? (int)$rule['suspend_days_max'] : null,
        'reason' => $rule['reason'],
        'sourceLabel' => $rule['source_label'],
        'sourceUrl' => $rule['source_url'],
        'sourceType' => 'table',
    ];
}

function unknownMedicationItem(string $medicationLine): array {
    return [
        'name' => $medicationLine,
        'category' => 'Sem regra local',
        'actionLabel' => 'sem_regra',
        'actionText' => 'Sem regra cadastrada',
        'timingText' => 'Completar dados e cadastrar regra local ou usar revisão com IA/anestesiologista.',
        'suspendDaysMin' => null,
        'suspendDaysMax' => null,
        'reason' => 'Medicamento não encontrado na tabela local.',
        'sourceLabel' => 'Tabela local ALM',
        'sourceUrl' => '',
        'sourceType' => 'unmatched',
    ];
}

function medicationGuidanceRisk(array $items): array {
    $labels = array_column($items, 'actionLabel');
    if (array_intersect($labels, ['verificar_contexto', 'informar_indicacao', 'sem_regra'])) {
        return ['attention', 'Completar contexto clínico'];
    }
    if (in_array('suspender', $labels, true)) {
        return ['attention', 'Há medicamentos para pausar'];
    }

    return ['low', 'Sem pausa pela tabela'];
}

function buildMedicationGuidanceResponse(array $items, array $unknownLines, bool $usedAi, ?string $aiError = null): array {
    [$riskLevel, $riskLabel] = medicationGuidanceRisk($items);
    $tableCount = count(array_filter($items, static fn (array $item): bool => ($item['sourceType'] ?? '') === 'table'));
    $cacheCount = count(array_filter($items, static fn (array $item): bool => ($item['sourceType'] ?? '') === 'cache'));
    $aiCount = count(array_filter($items, static fn (array $item): bool => ($item['sourceType'] ?? '') === 'ai'));
    $unmatchedCount = count(array_filter($items, static fn (array $item): bool => ($item['sourceType'] ?? '') === 'unmatched'));
    $unknownCount = count($unknownLines);

    $nextSteps = ['Revisar a lista final antes de orientar o paciente.'];
    if (array_intersect(array_column($items, 'actionLabel'), ['informar_indicacao', 'verificar_contexto'])) {
        $nextSteps[] = 'Completar indicação clínica, função renal, risco de sangramento/trombose e tipo de anestesia quando solicitado.';
    }
    if ($unmatchedCount > 0) {
        $nextSteps[] = 'Cadastrar novas regras locais para medicamentos não encontrados.';
    }

    $redFlags = [];
    if ($aiError) $redFlags[] = $aiError;
    foreach ($items as $item) {
        if (in_array($item['category'] ?? '', ['Anticoagulante', 'Antiagregante'], true)) {
            $redFlags[] = 'Anticoagulante/antiagregante: conferir risco trombótico, sangramento, stent recente e protocolo institucional.';
            break;
        }
    }

    return [
        'riskLevel' => $riskLevel,
        'riskLabel' => $riskLabel,
        'summary' => $unknownCount > 0
            ? "Tabela: {$tableCount}. Cache: {$cacheCount}. IA: {$aiCount}. Sem regra: {$unmatchedCount}."
            : "Resultado gerado pela tabela local de medicamentos.",
        'notMedicalOrder' => 'Apoio à triagem: não substitui avaliação médica nem protocolo institucional.',
        'source' => $usedAi || $cacheCount > 0 ? 'mixed' : 'table',
        'medications' => $items,
        'redFlags' => array_values(array_unique($redFlags)),
        'nextSteps' => array_values(array_unique($nextSteps)),
    ];
}

function requestAiMedicationGuidance(array $caseData, array $unknownLines): array {
    global $config;

    $apiKey = trim((string)($config['openai']['api_key'] ?? ''));
    if ($apiKey === '' || str_starts_with($apiKey, 'COLOQUE_')) {
        return [
            'items' => array_map('unknownMedicationItem', $unknownLines),
            'error' => 'OpenAI não configurada; itens sem regra local não foram interpretados por IA.',
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'items' => array_map('unknownMedicationItem', $unknownLines),
            'error' => 'cURL indisponível; itens sem regra local não foram interpretados por IA.',
        ];
    }

    $model = trim((string)($config['openai']['model'] ?? 'gpt-5')) ?: 'gpt-5';
    $schema = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['medications'],
        'properties' => [
            'medications' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['name', 'category', 'actionLabel', 'actionText', 'timingText', 'reason'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'category' => ['type' => 'string'],
                        'actionLabel' => ['type' => 'string', 'enum' => ['suspender', 'nao_suspender', 'verificar_contexto', 'informar_indicacao', 'sem_regra']],
                        'actionText' => ['type' => 'string'],
                        'timingText' => ['type' => 'string'],
                        'reason' => ['type' => 'string'],
                    ],
                ],
            ],
        ],
    ];

    $systemPrompt = <<<'PROMPT'
Você é apoio à triagem pré-anestésica para equipe médica. Responda em português do Brasil, de forma curta.
Para cada medicamento sem regra local, retorne UMA ação simples:
- "Suspender" + prazo em dias quando houver conduta perioperatória padronizada.
- "Não suspender" quando geralmente deve manter.
- "Informar indicação" quando a conduta depende da doença de base, como AAS.
- "Verificar contexto" quando depende de função renal, risco de sangramento/trombose, técnica neuraxial, dose ou tipo de procedimento.
Não escreva textos longos, não emita prescrição final e não invente regra quando o contexto é insuficiente.
PROMPT;

    $requestBody = [
        'model' => $model,
        'input' => [
            ['role' => 'system', 'content' => [['type' => 'input_text', 'text' => $systemPrompt]]],
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => json_encode([
                'unknownMedications' => $unknownLines,
                'caseData' => $caseData,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]],
        ],
        'text' => [
            'format' => [
                'type' => 'json_schema',
                'name' => 'alm_unknown_medication_guidance',
                'strict' => true,
                'schema' => $schema,
            ],
            'verbosity' => 'low',
        ],
        'max_output_tokens' => 1800,
    ];

    $ch = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $rawResponse = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($rawResponse === false) {
        return ['items' => array_map('unknownMedicationItem', $unknownLines), 'error' => 'Falha ao consultar IA: ' . $curlError];
    }

    $openAiPayload = json_decode($rawResponse, true);
    if ($httpStatus < 200 || $httpStatus >= 300 || !is_array($openAiPayload)) {
        return ['items' => array_map('unknownMedicationItem', $unknownLines), 'error' => 'IA indisponível para itens sem regra local.'];
    }

    $jsonText = trim(extractOpenAiOutputText($openAiPayload));
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $jsonText, $matches)) {
        $jsonText = trim($matches[1]);
    } elseif (!str_starts_with($jsonText, '{') && preg_match('/\{.*\}/s', $jsonText, $matches)) {
        $jsonText = trim($matches[0]);
    }

    $guidance = json_decode($jsonText, true);
    if (!is_array($guidance) || !isset($guidance['medications']) || !is_array($guidance['medications'])) {
        return ['items' => array_map('unknownMedicationItem', $unknownLines), 'error' => 'IA retornou formato inesperado para itens sem regra local.'];
    }

    $items = [];
    foreach ($guidance['medications'] as $item) {
        if (!is_array($item)) continue;
        $items[] = [
            'name' => (string)($item['name'] ?? 'Medicamento não identificado'),
            'category' => (string)($item['category'] ?? 'IA'),
            'actionLabel' => (string)($item['actionLabel'] ?? 'verificar_contexto'),
            'actionText' => (string)($item['actionText'] ?? 'Verificar contexto'),
            'timingText' => (string)($item['timingText'] ?? 'Sem prazo definido.'),
            'suspendDaysMin' => null,
            'suspendDaysMax' => null,
            'reason' => (string)($item['reason'] ?? 'Item não encontrado na tabela local.'),
            'sourceLabel' => 'OpenAI fallback',
            'sourceUrl' => '',
            'sourceType' => 'ai',
        ];
    }

    return ['items' => $items ?: array_map('unknownMedicationItem', $unknownLines), 'error' => null];
}

function createPatientAccessUrl(int $patientId, int $assessmentId): string {
    ensurePreAssessmentStorage();
    $token = bin2hex(random_bytes(32));
    $stmt = db()->prepare("INSERT INTO patient_access_tokens (patient_id, assessment_id, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 48 HOUR))");
    $stmt->execute([$patientId, $assessmentId, hash('sha256', $token)]);

    return siteUrl('/paciente/acesso?token=' . rawurlencode($token));
}

if ($method === 'GET' && $path === '/portal/session') {
    respond(['data' => ['user' => patientAccount(), 'csrfToken' => patientCsrfToken()]]);
}

if ($method === 'POST' && preg_match('#^/portal/(register|resend|login|logout|verify|forgot|reset)$#', $path, $matches)) {
    handlePatientAuth($matches[1]);
}

if ($method === 'GET' && $path === '/portal/assessments') {
    $account = requirePatientAccount();
    ensurePatientPortalStorage();
    $stmt = db()->prepare('SELECT a.id, a.created_at, a.updated_at, a.status, a.procedure_name
        FROM patient_portal_assessments p
        INNER JOIN pre_anesthetic_assessments a ON a.id=p.assessment_id
        WHERE p.account_id=? ORDER BY a.id DESC');
    $stmt->execute([$account['id']]);
    $assessments = $stmt->fetchAll();
    foreach ($assessments as &$assessment) {
        $assessment['status_label'] = assessmentStatusLabel($assessment['status']);
    }
    unset($assessment);
    respond(['data' => $assessments]);
}

if (preg_match('#^/portal/assessments/([1-9][0-9]*)/files(?:/([1-9][0-9]*))?$#', $path, $matches)) {
    $account = requirePatientAccount();
    $assessmentId = (int)$matches[1];
    ensurePatientPortalStorage();

    if ($method === 'GET' && isset($matches[2])) {
        downloadPatientAssessmentFile($assessmentId, (int)$matches[2], $account['id']);
    }
    if ($method === 'GET') {
        $stmt = db()->prepare('SELECT 1 FROM patient_portal_assessments WHERE assessment_id=? AND account_id=?');
        $stmt->execute([$assessmentId, $account['id']]);
        if (!$stmt->fetchColumn()) respond(['error' => 'Avaliação não encontrada.'], 404);
        respond(['data' => patientAssessmentFiles($assessmentId)]);
    }
    if ($method === 'POST' && !isset($matches[2])) {
        requirePatientCsrf();
        enforcePortalRateLimit('portal-uploads:' . $account['id'], 40, 3600);
        uploadPatientAssessmentFile($assessmentId, $account['id']);
    }
}

if ($method === 'POST' && $path === '/portal/medication-guidance') {
    $account = requirePatientAccount();
    requirePatientCsrf();
    require __DIR__ . '/config/patient-guidance.php';
    consultPatientMedicationAi($account['id']);
}

if ($method === 'GET' && preg_match('#^/admin/pre-assessments/([1-9][0-9]*)/files/([1-9][0-9]*)$#', $path, $matches)) {
    requireAdmin();
    ensurePatientPortalStorage();
    downloadPatientAssessmentFile((int)$matches[1], (int)$matches[2]);
}

if ($method === 'POST' && $path === '/admin/setup') {
    global $config;
    ensureAdminStorage();
    $payload = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($payload)) respond(['error' => 'Dados inválidos'], 400);

    $adminCount = (int)db()->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
    $setupCode = trim((string)($config['app']['admin_setup_code'] ?? ''));
    if ($adminCount > 0 || $setupCode === '' || str_starts_with($setupCode, 'COLOQUE_')) {
        respond(['error' => 'Criação inicial de administrador indisponível.'], 403);
    }

    $providedCode = trim((string)($payload['setupCode'] ?? ''));
    $name = trim(mb_substr((string)($payload['name'] ?? ''), 0, 100));
    $email = trim(mb_substr((string)($payload['email'] ?? ''), 0, 190));
    $password = (string)($payload['password'] ?? '');

    if (!hash_equals($setupCode, $providedCode)) respond(['error' => 'Código de setup inválido.'], 403);
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
        respond(['error' => 'Informe nome, e-mail válido e senha com pelo menos 10 caracteres.'], 422);
    }

    $stmt = db()->prepare('INSERT INTO admin_users (name,email,role,password_hash) VALUES (?,?,?,?)');
    $stmt->execute([$name, $email, 'admin', password_hash($password, PASSWORD_DEFAULT)]);
    respond(['data' => ['created' => true]]);
}

if ($method === 'POST' && $path === '/admin/login') {
    ensureAdminStorage();
    $payload = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($payload)) respond(['error' => 'Dados inválidos'], 400);

    $email = trim((string)($payload['email'] ?? ''));
    $password = (string)($payload['password'] ?? '');
    $stmt = db()->prepare('SELECT id,name,email,role,password_hash FROM admin_users WHERE email=? LIMIT 1');
    $stmt->execute([$email]);
    $admin = $stmt->fetch();

    if (!$admin || !password_verify($password, $admin['password_hash'])) {
        respond(['error' => 'E-mail ou senha inválidos.'], 401);
    }

    session_regenerate_id(true);
    $_SESSION['admin_user'] = ['id' => (int)$admin['id'], 'name' => $admin['name'], 'email' => $admin['email'], 'role' => $admin['role'] ?? 'admin'];
    respond(['data' => $_SESSION['admin_user']]);
}

if ($method === 'POST' && $path === '/admin/logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool)$params['secure'], (bool)$params['httponly']);
    }
    session_destroy();
    respond(['data' => ['loggedOut' => true]]);
}

if ($method === 'GET' && $path === '/admin/session') {
    respond(['data' => ['user' => $_SESSION['admin_user'] ?? null]]);
}

if ($method === 'GET' && $path === '/admin/users') {
    requireAdminRole();
    ensureAdminStorage();
    $stmt = db()->query('SELECT id,name,email,role,created_at FROM admin_users ORDER BY created_at ASC, id ASC');
    respond(['data' => $stmt->fetchAll()]);
}

if ($method === 'POST' && $path === '/admin/users') {
    requireAdminRole();
    ensureAdminStorage();
    $payload = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($payload)) respond(['error' => 'Dados inválidos'], 400);

    $name = trim(mb_substr((string)($payload['name'] ?? ''), 0, 100));
    $email = trim(mb_substr((string)($payload['email'] ?? ''), 0, 190));
    $role = (string)($payload['role'] ?? 'secretaria');
    $password = (string)($payload['password'] ?? '');

    if (!in_array($role, ['admin', 'secretaria'], true)) {
        respond(['error' => 'Perfil inválido.'], 422);
    }
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
        respond(['error' => 'Informe nome, e-mail válido e senha com pelo menos 10 caracteres.'], 422);
    }

    try {
        $stmt = db()->prepare('INSERT INTO admin_users (name,email,role,password_hash) VALUES (?,?,?,?)');
        $stmt->execute([$name, $email, $role, password_hash($password, PASSWORD_DEFAULT)]);
    } catch (PDOException $exception) {
        if (($exception->errorInfo[1] ?? null) === 1062) {
            respond(['error' => 'Já existe um usuário com este e-mail.'], 409);
        }
        throw $exception;
    }

    respond(['data' => ['created' => true]]);
}

if ($method === 'GET' && $path === '/admin/pre-assessments') {
    requireAdmin();
    ensurePatientPortalStorage();
    $stmt = db()->query("SELECT
        a.id, a.patient_id, a.procedure_name, a.surgery_date, a.hospital, a.status, a.report_status, a.created_at,
        COALESCE(portal.patient_name,p.name) AS patient_name, p.cpf,
        COALESCE(portal.birth_date,p.birth_date) AS birth_date, COALESCE(portal.whatsapp,p.whatsapp) AS whatsapp,
        COALESCE(portal.email,p.email) AS email, CASE WHEN portal.assessment_id IS NULL THEN p.city ELSE portal.city END AS city,
        (SELECT COUNT(*) FROM patient_assessment_files f WHERE f.assessment_id=a.id) AS file_count,
        (SELECT COUNT(*) FROM pre_anesthetic_documents d WHERE d.assessment_id=a.id AND d.document_type='laudo_cardiologista') AS cardiologist_report_count,
        (SELECT COUNT(*) FROM pre_anesthetic_documents d WHERE d.assessment_id=a.id AND d.document_type='exames_laboratorio') AS lab_exams_count,
        (SELECT COUNT(*) FROM pre_anesthetic_documents d WHERE d.assessment_id=a.id AND d.document_type='comprovante_pix') AS pix_receipt_count
        FROM pre_anesthetic_assessments a
        INNER JOIN patients p ON p.id = a.patient_id
        LEFT JOIN patient_portal_assessments portal ON portal.assessment_id=a.id
        ORDER BY a.updated_at DESC, a.id DESC
        LIMIT 100");
    respond(['data' => $stmt->fetchAll()]);
}

if ($method === 'GET' && preg_match('#^/admin/pre-assessments/(\d+)$#', $path, $matches)) {
    requireAdmin();
    ensurePatientPortalStorage();
    $stmt = db()->prepare("SELECT
        a.*, COALESCE(portal.patient_name,p.name) AS patient_name, p.cpf,
        COALESCE(portal.birth_date,p.birth_date) AS birth_date, COALESCE(portal.whatsapp,p.whatsapp) AS whatsapp,
        COALESCE(portal.email,p.email) AS email, COALESCE(portal.address,p.address) AS address,
        CASE WHEN portal.assessment_id IS NULL THEN p.city ELSE portal.city END AS city
        FROM pre_anesthetic_assessments a
        INNER JOIN patients p ON p.id = a.patient_id
        LEFT JOIN patient_portal_assessments portal ON portal.assessment_id=a.id
        WHERE a.id=?
        LIMIT 1");
    $stmt->execute([(int)$matches[1]]);
    $assessment = $stmt->fetch();
    if (!$assessment) respond(['error' => 'Avaliação não encontrada'], 404);
    $assessment['files'] = patientAssessmentFiles((int)$assessment['id']);
    $documentsStmt = db()->prepare('SELECT id, document_type, original_name, mime_type, size_bytes, created_at FROM pre_anesthetic_documents WHERE assessment_id=? ORDER BY document_type, created_at, id');
    $documentsStmt->execute([(int)$matches[1]]);
    $assessment['documents'] = $documentsStmt->fetchAll();
    respond(['data' => $assessment]);
}

if ($method === 'GET' && preg_match('#^/admin/pre-assessments/(\d+)/documents/(\d+)/download$#', $path, $matches)) {
    requireAdmin();
    ensurePreAssessmentStorage();
    $stmt = db()->prepare('SELECT id, assessment_id, original_name, stored_name, mime_type, size_bytes FROM pre_anesthetic_documents WHERE assessment_id=? AND id=? LIMIT 1');
    $stmt->execute([(int)$matches[1], (int)$matches[2]]);
    $document = $stmt->fetch();
    if (!$document) respond(['error' => 'Documento não encontrado'], 404);

    $storedName = (string)$document['stored_name'];
    if (!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png|webp)$/', $storedName)) {
        respond(['error' => 'Documento inválido'], 404);
    }
    $dir = documentUploadBaseDir() . DIRECTORY_SEPARATOR . 'pre-assessments' . DIRECTORY_SEPARATOR . (int)$document['assessment_id'];
    $realDir = realpath($dir);
    $realPath = $realDir ? realpath($realDir . DIRECTORY_SEPARATOR . $storedName) : false;
    if (!$realDir || !$realPath || !str_starts_with($realPath, $realDir . DIRECTORY_SEPARATOR) || !is_file($realPath)) {
        respond(['error' => 'Arquivo não encontrado no servidor'], 404);
    }

    $downloadName = preg_replace('/[\r\n"\\\\\/]+/', '_', basename((string)$document['original_name'])) ?: 'documento';
    header('Content-Type: ' . $document['mime_type']);
    header('Content-Length: ' . filesize($realPath));
    header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    readfile($realPath);
    exit;
}

if ($method === 'POST' && preg_match('#^/admin/pre-assessments/(\d+)/mark-reviewed$#', $path, $matches)) {
    requireAdmin();
    ensurePatientPortalStorage();
    $stmt = db()->prepare("SELECT a.id, a.patient_id, a.procedure_name, a.status, COALESCE(portal.whatsapp,p.whatsapp) AS whatsapp
        FROM pre_anesthetic_assessments a
        INNER JOIN patients p ON p.id = a.patient_id
        LEFT JOIN patient_portal_assessments portal ON portal.assessment_id=a.id
        WHERE a.id=?
        LIMIT 1");
    $stmt->execute([(int)$matches[1]]);
    $assessment = $stmt->fetch();
    if (!$assessment) respond(['error' => 'Avaliação não encontrada'], 404);

    $updateStmt = db()->prepare("UPDATE pre_anesthetic_assessments SET status='reviewed' WHERE id=?");
    $updateStmt->execute([(int)$assessment['id']]);
    $accessUrl = createPatientAccessUrl((int)$assessment['patient_id'], (int)$assessment['id']);

    $message = "ALM Anestesia: sua pré-avaliação foi revisada pela equipe médica. Acesse o status por este link temporário: {$accessUrl}";
    $sent = sendWhatsAppNotice((string)$assessment['whatsapp'], $message);

    respond(['data' => [
        'reviewed' => true,
        'whatsappSent' => $sent,
        'patientAccessUrl' => $accessUrl,
    ]]);
}

if ($method === 'GET' && $path === '/patient/status') {
    ensurePreAssessmentStorage();
    $token = trim((string)($_GET['token'] ?? ''));
    if ($token === '') respond(['error' => 'Link inválido.'], 400);

    $stmt = db()->prepare("SELECT t.id AS token_id, t.expires_at, t.access_count,
        a.id AS assessment_id, a.status, a.report_status, a.updated_at
        FROM patient_access_tokens t
        INNER JOIN pre_anesthetic_assessments a ON a.id = t.assessment_id
        WHERE t.token_hash=?
        LIMIT 1");
    $stmt->execute([hash('sha256', $token)]);
    $access = $stmt->fetch();

    if (!$access || strtotime((string)$access['expires_at']) < time() || (int)$access['access_count'] >= 10) {
        respond(['error' => 'Este link expirou. Entre em contato com a ALM Anestesia.'], 410);
    }

    $updateAccess = db()->prepare('UPDATE patient_access_tokens SET access_count=access_count+1, last_accessed_at=NOW() WHERE id=?');
    $updateAccess->execute([(int)$access['token_id']]);

    respond(['data' => [
        'assessmentId' => (int)$access['assessment_id'],
        'status' => $access['status'],
        'statusLabel' => assessmentStatusLabel($access['status']),
        'reportStatus' => $access['report_status'],
        'updatedAt' => $access['updated_at'],
        'contactWhatsApp' => 'https://wa.me/5533987128010',
    ]]);
}

if ($method === 'POST' && $path === '/medication-guidance') {
    requireAdmin();
    $payload = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($payload)) {
        respond(['error' => 'Dados inválidos'], 400);
    }

    $field = static fn (string $key, int $max = 2500): string => trim(mb_substr((string)($payload[$key] ?? ''), 0, $max));
    $medications = $field('medications', 5000);
    $professionalConsent = (bool)($payload['professionalConsent'] ?? false);

    if ($medications === '' || !$professionalConsent) {
        respond(['error' => 'Informe os medicamentos em uso e confirme a revisão profissional obrigatória.'], 422);
    }

    $configuredAccessCode = trim((string)($config['app']['medication_access_code'] ?? ''));
    if ($configuredAccessCode !== '' && !hash_equals($configuredAccessCode, $field('accessCode', 120))) {
        respond(['error' => 'Código de acesso inválido.'], 403);
    }

    $caseData = [
        'medications' => $medications,
        'procedureName' => $field('procedureName', 220),
        'surgeryDate' => $field('surgeryDate', 20),
        'anesthesiaType' => $field('anesthesiaType', 160),
        'conditions' => $field('conditions', 2500),
        'observations' => $field('observations', 2500),
    ];

    $contextText = implode(' ', [
        $caseData['procedureName'],
        $caseData['anesthesiaType'],
        $caseData['conditions'],
        $caseData['observations'],
    ]);
    $rules = loadMedicationGuidanceRules();
    $items = [];
    $unknownLines = [];
    $uncachedUnknownLines = [];

    foreach (splitMedicationLines($medications) as $medicationLine) {
        $rule = findMedicationRule($medicationLine, $contextText, $rules);
        if ($rule) {
            $item = medicationItemFromRule($medicationLine, $rule);
            $items[] = $item;
            saveMedicationGuidanceCache($medicationLine, $contextText, $item);
            continue;
        }

        $unknownLines[] = $medicationLine;
        $cachedItem = findMedicationGuidanceCache($medicationLine, $contextText);
        if ($cachedItem) {
            $items[] = $cachedItem;
        } else {
            $uncachedUnknownLines[] = $medicationLine;
        }
    }

    $usedAi = false;
    $aiError = null;
    if ($uncachedUnknownLines) {
        $aiGuidance = requestAiMedicationGuidance($caseData, $uncachedUnknownLines);
        $usedAi = count(array_filter($aiGuidance['items'], static fn (array $item): bool => ($item['sourceType'] ?? '') === 'ai')) > 0;
        $aiError = $aiGuidance['error'] ?? null;
        foreach ($aiGuidance['items'] as $index => $item) {
            $medicationLine = $uncachedUnknownLines[$index] ?? (string)($item['name'] ?? '');
            saveMedicationGuidanceCache($medicationLine, $contextText, $item);
        }
        $items = array_merge($items, $aiGuidance['items']);
    }

    respond(['data' => buildMedicationGuidanceResponse($items, $unknownLines, $usedAi, $aiError)]);
}
if ($method === 'POST' && $path === '/pre-assessment') {
    $account = requirePatientAccount();
    requirePatientCsrf();
    $GLOBALS['alm_error_stage'] = 'pre_assessment_payload';
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'multipart/form-data')) {
        $payload = json_decode((string)($_POST['payload'] ?? ''), true);
        if (!is_array($payload)) {
            $payload = $_POST;
            unset($payload['payload']);
            if (isset($payload['consent'])) $payload['consent'] = filter_var($payload['consent'], FILTER_VALIDATE_BOOLEAN);
        }
    } else {
        $payload = json_decode(file_get_contents('php://input') ?: '[]', true);
    }
    if (!is_array($payload)) {
        respond(['error' => 'Dados inválidos'], 400);
    }
    $uploadedDocuments = validateUploadedDocuments(normalizedUploadedFiles());
    $documentCounts = documentCountsByType($uploadedDocuments);

    $field = static fn (string $key, int $max = 2500): string => trim(mb_substr((string)($payload[$key] ?? ''), 0, $max));
    if ($field('website', 200) !== '') {
        respond(['data' => [
            'id' => null,
            'reportStatus' => 'pending',
            'reviewPath' => '/apa-aguardando-avaliacao-medico-final',
        ]]);
    }

    $requestId = $field('requestId', 36);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $requestId)) {
        respond(['error' => 'Recarregue o formulário antes de enviar.'], 422);
    }
    $patientName = $field('patientName', 180);
    $whatsapp = $field('whatsapp', 60);
    $email = $account['email'];
    $cpf = $field('cpf', 20);
    $cpfDigits = preg_replace('/\D+/', '', $cpf) ?: '';
    $birthDate = $field('birthDate', 20);
    $address = $field('address', 500);
    $procedureName = $field('procedureName', 220);
    $consent = (bool)($payload['consent'] ?? false);

    if ($patientName === '' || $whatsapp === '' || $email === '' || $cpfDigits === '' || $birthDate === '' || $address === '' || $procedureName === '' || !$consent) {
        respond(['error' => 'Informe nome, CPF, nascimento, WhatsApp, e-mail, endereço, procedimento e aceite os termos.'], 422);
    }

    if (strlen($cpfDigits) !== 11) {
        respond(['error' => 'Informe um CPF válido com 11 dígitos.'], 422);
    }

    $parsedBirthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
    if (!$parsedBirthDate || $parsedBirthDate->format('Y-m-d') !== $birthDate || $parsedBirthDate > new DateTimeImmutable('today')) {
        respond(['error' => 'Informe uma data de nascimento válida.'], 422);
    }

    if ($uploadedDocuments) assertDocumentUploadStorageReady();

    $GLOBALS['alm_error_stage'] = 'pre_assessment_storage';
    ensurePatientPortalStorage();
    $previousId = previousPatientAssessment($account['id'], $requestId);
    if ($previousId !== null) confirmPatientAssessment($previousId);
    enforcePortalRateLimit('portal-pre-assessment-account:' . $account['id'], 5, 3600);
    enforcePortalRateLimit('portal-pre-assessment-ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 3600);
    session_write_close();

    $surgeryDate = $field('surgeryDate', 20);
    $surgeryDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $surgeryDate) ? $surgeryDate : null;

    db()->beginTransaction();
    try {
        $GLOBALS['alm_error_stage'] = 'pre_assessment_patient_upsert';
        $patientStmt = db()->prepare("INSERT INTO patients (
            name, cpf, birth_date, whatsapp, email, address, city, consent_accepted_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            id = LAST_INSERT_ID(id)");
        $patientStmt->execute([
            $patientName,
            $cpfDigits,
            $birthDate,
            $whatsapp,
            $email,
            $address,
            $field('city', 120) ?: null,
        ]);
        $patientId = (int)db()->lastInsertId();

        $GLOBALS['alm_error_stage'] = 'pre_assessment_insert_assessment';
        $stmt = db()->prepare("INSERT INTO pre_anesthetic_assessments (
            patient_id, surgery_date, surgeon_name, hospital, procedure_name, anesthesia_type,
            allergies, previous_surgeries, current_medications, known_conditions, smoking, alcohol_use,
            functional_capacity, cardiovascular_symptoms, respiratory_symptoms, dental_status, exams,
            anesthesia_problems, observations, ip_address, user_agent
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $patientId,
            $surgeryDate,
            $field('surgeonName', 180) ?: null,
            $field('hospital', 180) ?: null,
            $procedureName,
            $field('anesthesiaType', 160) ?: null,
            $field('allergies') ?: null,
            $field('previousSurgeries') ?: null,
            $field('currentMedications') ?: null,
            $field('knownConditions') ?: null,
            $field('smoking') ?: null,
            $field('alcoholUse') ?: null,
            $field('functionalCapacity') ?: null,
            $field('cardiovascularSymptoms') ?: null,
            $field('respiratorySymptoms') ?: null,
            $field('dentalStatus') ?: null,
            $field('exams', 5000) ?: null,
            $field('anesthesiaProblems') ?: null,
            $field('observations') ?: null,
            $_SERVER['REMOTE_ADDR'] ?? null,
            mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        ]);
        $assessmentId = (int)db()->lastInsertId();
        $link = db()->prepare('INSERT INTO patient_portal_assessments
            (assessment_id, account_id, request_id, patient_name, birth_date, whatsapp, email, address, city)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $link->execute([$assessmentId, $account['id'], $requestId, $patientName, $birthDate, $whatsapp, $email, $address, $field('city', 120) ?: null]);
        $GLOBALS['alm_error_stage'] = 'pre_assessment_documents';
        storeUploadedDocuments($assessmentId, $uploadedDocuments);
        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        if ($exception instanceof PDOException && (int)($exception->errorInfo[1] ?? 0) === 1062) {
            $previousId = previousPatientAssessment($account['id'], $requestId);
            if ($previousId !== null) confirmPatientAssessment($previousId);
        }
        throw $exception;
    }


    $aiReport = null;
    $reportStatus = 'pending';
    $apiKey = trim((string)($config['openai']['api_key'] ?? ''));
    if ($apiKey !== '' && !str_starts_with($apiKey, 'COLOQUE_') && function_exists('curl_init')) {
        $GLOBALS['alm_error_stage'] = 'pre_assessment_openai';
        $age = $parsedBirthDate->diff(new DateTimeImmutable('today'))->y;
        $reportData = [
            'age' => $age,
            'surgeonName' => $field('surgeonName', 180),
            'procedureName' => $procedureName,
            'surgeryDate' => $surgeryDate,
            'hospital' => $field('hospital', 180),
            'anesthesiaType' => $field('anesthesiaType', 160),
            'allergies' => $field('allergies'),
            'previousSurgeries' => $field('previousSurgeries'),
            'currentMedications' => $field('currentMedications'),
            'knownConditions' => $field('knownConditions'),
            'smoking' => $field('smoking'),
            'alcoholUse' => $field('alcoholUse'),
            'functionalCapacity' => $field('functionalCapacity'),
            'cardiovascularSymptoms' => $field('cardiovascularSymptoms'),
            'respiratorySymptoms' => $field('respiratorySymptoms'),
            'dentalStatus' => $field('dentalStatus'),
            'exams' => $field('exams', 5000),
            'anesthesiaProblems' => $field('anesthesiaProblems'),
            'observations' => $field('observations'),
        ];
        $reportPrompt = <<<'PROMPT'
Crie uma MINUTA de avaliação pré-anestésica em português formal para revisão e assinatura médica.
Siga exatamente esta ordem de títulos:
AVALIAÇÃO PRÉ-ANESTÉSICA
ANTECEDENTES E ANAMNESE
EXAME FÍSICO
AVALIAÇÃO DA VIA AÉREA
EXAMES COMPLEMENTARES
ESTRATIFICAÇÃO PRÉ-ANESTÉSICA
ORIENTAÇÕES PRÉ-OPERATÓRIAS
PARECER

Regras obrigatórias:
- Não invente exame físico, sinais vitais, Mallampati, distâncias, ECG, RX, ecocardiograma, exames ou ausência de doença.
- Use Não informado, Não apresentado, A confirmar ou A definir quando faltar dado.
- Calcule IMC somente se peso e altura forem informados.
- Proponha ASA apenas como hipótese com base nos dados; se faltar informação, escreva ASA a confirmar.
- Não use "liberado" automaticamente. Prefira parecer condicionado à revisão médica final.
- Não prescreva suspensão de medicamento quando faltarem indicação, cirurgia, função renal ou risco trombótico.
- Inclua a assinatura:
Dr. Fernando Xavier Ferreira
Médico Anestesiologista
CRM-MG 30.746
PROMPT;
        $model = trim((string)($config['openai']['model'] ?? 'gpt-5')) ?: 'gpt-5';
        $requestBody = [
            'model' => $model,
            'store' => false,
            'input' => [
                ['role' => 'system', 'content' => [['type' => 'input_text', 'text' => $reportPrompt]]],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Dados relatados pelo paciente para minuta de APA: ' . json_encode($reportData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]],
            ],
            'text' => ['verbosity' => 'low'],
            'max_output_tokens' => 5000,
        ];

        $ch = curl_init('https://api.openai.com/v1/responses');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 45,
        ]);
        $rawResponse = curl_exec($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $openAiPayload = is_string($rawResponse) ? json_decode($rawResponse, true) : null;
        if ($httpStatus >= 200 && $httpStatus < 300 && is_array($openAiPayload) && ($openAiPayload['status'] ?? '') !== 'incomplete') {
            $aiReport = extractOpenAiOutputText($openAiPayload) ?: null;
        }
    }

    $GLOBALS['alm_error_stage'] = 'pre_assessment_report_update';
    if ($aiReport) {
        $reportStatus = 'generated';
        $updateStmt = db()->prepare("UPDATE pre_anesthetic_assessments SET ai_report=?, ai_report_generated_at=NOW(), report_status='generated' WHERE id=?");
        $updateStmt->execute([$aiReport, $assessmentId]);
    } else {
        $reportStatus = 'failed';
        $updateStmt = db()->prepare("UPDATE pre_anesthetic_assessments SET report_status='failed' WHERE id=?");
        $updateStmt->execute([$assessmentId]);
    }

    $GLOBALS['alm_error_stage'] = 'pre_assessment_email_prepare';
    $notificationEmail = $config['app']['notification_email'] ?? 'contato@alm-anestesia.com';
    $mailFromEmail = filter_var($config['app']['mail_from_email'] ?? '', FILTER_VALIDATE_EMAIL) ? $config['app']['mail_from_email'] : $notificationEmail;
    $mailFromName = trim((string)($config['app']['mail_from_name'] ?? 'ALM Anestesia')) ?: 'ALM Anestesia';
    $emailBody = "Nova pré-avaliação recebida no portal da ALM. APA #{$assessmentId}.\n\n"
        . "Documentos recebidos: laudo do cardiologista ({$documentCounts['laudo_cardiologista']}), exames de laboratório ({$documentCounts['exames_laboratorio']}), comprovante do Pix ({$documentCounts['comprovante_pix']}).\n\n"
        . 'Acesse o painel da equipe: ' . siteUrl('/admin');
    $GLOBALS['alm_error_stage'] = 'pre_assessment_email_notice';
    try {
        @mail(
            $notificationEmail,
            'APA aguardando avaliação médica final - ALM',
            $emailBody,
            "From: {$mailFromName} <{$mailFromEmail}>\r\nContent-Type: text/plain; charset=UTF-8"
        );
    } catch (Throwable $exception) {
        error_log('Pre-assessment email notification failed: ' . $exception->getMessage());
    }

    $GLOBALS['alm_error_stage'] = 'pre_assessment_whatsapp_notice';
    try {
        if (!empty($config['whatsapp']['notify_team_on_submit'])) {
            $documentsNotice = $uploadedDocuments ? ' Documentos recebidos para conferência no painel.' : '';
            $teamMessage = "ALM Anestesia: nova pré-avaliação recebida. APA #{$assessmentId}. Pré-laudo: {$reportStatus}.{$documentsNotice} Aguardando avaliação médica final em " . siteUrl('/admin');
            sendTeamWhatsAppNotice($teamMessage);
        }

        if (!empty($config['whatsapp']['notify_patient_on_submit'])) {
            sendWhatsAppNotice($whatsapp, 'ALM Anestesia: recebemos seus dados para pré-avaliação. O pré-laudo aguarda avaliação médica final da equipe.');
        }
    } catch (Throwable $exception) {
        error_log('Pre-assessment WhatsApp notification failed: ' . $exception->getMessage());
    }

    $GLOBALS['alm_error_stage'] = null;
    confirmPatientAssessment($assessmentId);
}
if ($method === 'GET' && $path === '/posts') {
    $requestedLimit = (int)($_GET['limit'] ?? $_GET['per_page'] ?? 12);
    $limit = max(1, min($requestedLimit, 50));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;
    $queryLimit = $limit + 1;
    $searchTerm = trim((string)($_GET['q'] ?? ''));

    if ($searchTerm !== '') {
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $searchTerm) . '%';
        $stmt = db()->prepare("SELECT id,title,slug,excerpt,featured_image,published_at FROM posts WHERE status='published' AND (title LIKE ? OR excerpt LIKE ? OR content LIKE ?) ORDER BY published_at DESC LIMIT {$queryLimit} OFFSET {$offset}");
        $stmt->execute([$like, $like, $like]);
    } else {
        $stmt = db()->query("SELECT id,title,slug,excerpt,featured_image,published_at FROM posts WHERE status='published' ORDER BY published_at DESC LIMIT {$queryLimit} OFFSET {$offset}");
    }
    $posts = $stmt->fetchAll();
    $hasMore = count($posts) > $limit;

    respond([
        'data' => array_slice($posts, 0, $limit),
        'meta' => [
            'page' => $page,
            'limit' => $limit,
            'has_more' => $hasMore,
        ],
    ]);
}
if ($method === 'GET' && preg_match('#^/posts/([a-z0-9-]+)$#', $path, $matches)) {
    $stmt = db()->prepare("SELECT id,title,slug,excerpt,content,featured_image,published_at FROM posts WHERE slug=? AND status='published' LIMIT 1");
    $stmt->execute([$matches[1]]);
    $post = $stmt->fetch();
    $post ? respond(['data' => $post]) : respond(['error' => 'Conteúdo não encontrado'], 404);
}
respond(['error' => 'Rota não encontrada'], 404);
