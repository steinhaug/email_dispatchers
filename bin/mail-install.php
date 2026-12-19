<?php
use Steinhaug\EmailRoutesHq\MailLog;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

// email_routes_configure() also creates the tables on first use; this is for setups without CREATE at runtime.
try {
    $settings = require ($argv[1] ?? dirname(__DIR__).'/mail-bootstrap.php');
    (new MailLog($settings['db'], $settings['mail']['table_prefix'] ?? 'mail_'))->install();
    echo "E-posttabellene er klare.\n";
} catch (Throwable) {
    fwrite(STDERR, "Kunne ikke opprette e-posttabellene. Kontroller databaseoppsett og rettigheter.\n");
    exit(1);
}
