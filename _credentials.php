<?php

// Kopier til credentials.php og fyll inn verdiene for installasjonen.
// I en vertsapplikasjon sendes bare 'mail' til email_routes_configure($mysqli, $mail_conf), sammen med vertens egen $mysqli.
return [
    // Brukes bare av prosjektets egne verktøy (bin/, tester, public_html/index.php) via mail-bootstrap.php.
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'email_routes',
        'user' => 'email_routes',
        'password' => '',
    ],
    'mail' => [
        'env' => 'production', // Sender ekte e-post, også lokalt. 'dev' er en overstyring som skriver .eml til dev_dir i stedet.
        'table_prefix' => 'mail_', // Gir tabellene {prefix}log, {prefix}state, {prefix}alert og {prefix}receipt. Opprettes automatisk.
        'from_email' => 'post@example.org',
        'from_name' => 'Eksempelbutikken',
        'dev_dir' => __DIR__.'/dev-files/mail-preview', // Opprett katalogen før bruk.
        'webroot' => __DIR__.'/public_html',
        'smtp' => [
            'host' => 'smtp.example.org',
            'port' => 587,
            'encryption' => 'tls',
            'username' => '',
            'password' => '',
            'timeout' => 10,
        ],
        'postmark' => [
            'server_token' => '', // Postmark-appens Server API Token. Tom verdi gir SMTP-oppsett.
            'stream_transactional' => 'outbound',
            'stream_transactional_sender' => '', // Avsender ved null via Postmark. Tom verdi gir from_email.
            'stream_internal' => '', // Valgfri transaksjonsstrøm for intern e-post.
            'stream_broadcast' => '', // ID for en egen Broadcast Message Stream.
            'stream_broadcast_sender' => '', // Avsender ved null for nyhetsbrev via Postmark. Tom verdi gir from_email.
            'timeout' => 10,
        ],
        'limits' => [
            'dedupe_minutes' => 5,
            'recipient_hour' => 20,
            'ip_hour' => 5,
            'installation_hour' => 300,
            'installation_day' => 2000,
            'broadcast_hour' => 300,
            'broadcast_day' => 2000,
        ],
    ],
];
