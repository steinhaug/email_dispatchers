<?php
use Steinhaug\EmailRoutesHq\MailAdmin;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';
if ($argc > 2) {
    fwrite(STDERR, "Usage: php bin/mail-maintain.php [/absolute/path/mail-bootstrap.php]\n");
    exit(1);
}
try {
    $settings = require ($argv[1] ?? dirname(__DIR__).'/mail-bootstrap.php');
    $counts = (new MailAdmin($settings['db'], $settings['mail']['table_prefix'] ?? 'mail_'))->maintain(
        $settings['anonymize_days'] ?? 90,
        $settings['delete_months'] ?? 24
    );
    echo json_encode($counts, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Mail maintenance failed. Check database access and configuration.\n");
    exit(1);
}
