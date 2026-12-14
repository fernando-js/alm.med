<?php
return [
    'db' => [
        'host' => 'localhost',
        'name' => 'u586486438_alm',
        'user' => 'u586486438_almuser',
        'pass' => 'COLOQUE_A_SENHA_DIRETAMENTE_NA_HOSTINGER',
    ],
    'app' => [
        'allowed_origin' => 'https://alm.med.br',
        'notification_email' => 'contato@alm-anestesia.com',
        'mail_from_email' => 'contato@alm-anestesia.com',
        'patient_mail_from_email' => 'contato@alm.med.br',
        'mail_from_name' => 'ALM Anestesia',
        'medication_access_code' => '',
        'patient_file_directory' => '', // Absolute path outside public_html, or use the default sibling directory.
        'admin_setup_code' => 'COLOQUE_UM_CODIGO_FORTE_PARA_CRIAR_O_PRIMEIRO_ADMIN',
        'debug' => false,
    ],
    'openai' => [
        'api_key' => 'COLOQUE_A_CHAVE_OPENAI_DIRETAMENTE_NA_HOSTINGER',
        'model' => 'gpt-6.2-sol',
        'patient_medication_model' => 'gpt-6-luna',
    ],
    'whatsapp' => [
        'enabled' => false,
        'base_url' => 'https://SEU_SUBDOMINIO.uazapi.com',
        'token' => 'COLOQUE_O_TOKEN_DA_INSTANCIA_UAZAPI',
        'send_text_path' => '/send/text',
        'timeout_seconds' => 8,
        'team_numbers' => [
            '5533987128010',
        ],
        'notify_team_on_submit' => true,
        'notify_patient_on_submit' => true,
    ],
];
