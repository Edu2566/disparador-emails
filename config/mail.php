<?php

return [
    'driver' => getenv('MAIL_DRIVER') ?: 'smtp',
    'from' => getenv('MAIL_FROM') ?: 'nao-responda@sistema.local',
    'from_name' => getenv('MAIL_FROM_NAME') ?: 'Sistema Local',
    'log_path' => getenv('MAIL_LOG_PATH') ?: __DIR__ . '/../storage/mail.log',
    'mail_parameters' => getenv('MAIL_PARAMETERS') ?: '',
    'smtp_host' => getenv('SMTP_HOST') ?: '',
    'smtp_port' => getenv('SMTP_PORT') ?: '587',
    'smtp_user' => getenv('SMTP_USER') ?: '',
    'smtp_password' => getenv('SMTP_PASSWORD') ?: '',
    'smtp_secure' => getenv('SMTP_SECURE') ?: 'tls',
    'smtp_timeout' => getenv('SMTP_TIMEOUT') ?: 20,
];
