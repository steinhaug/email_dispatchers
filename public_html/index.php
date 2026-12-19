<?php
use Steinhaug\EmailRoutesHq\MailAdmin;

ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$local = PHP_SAPI === 'cli-server'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
    && preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:[0-9]+)?$/iD', $_SERVER['HTTP_HOST'] ?? '');
if (!$local && empty($_SERVER['REMOTE_USER'])) {
    http_response_code(403);
    exit('Adminområdet krever innlogging på webserveren.');
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) {
    header('Allow: GET, HEAD', true, 405);
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';
ob_start();
try {
    $settings = require dirname(__DIR__).'/mail-bootstrap.php';
    (new MailAdmin($settings['db'], $settings['mail']['table_prefix'] ?? 'mail_'))->render($settings['mail'], $_GET);
    $panel = ob_get_clean();
} catch (Throwable) {
    ob_end_clean();
    http_response_code(503);
    $panel = '<p>E-postloggen kunne ikke lastes. Kontroller databaseforbindelsen og at loggtabellene er opprettet.</p>';
}
?>
<!doctype html>
<html lang="nb"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>E-postlogg</title><link rel="stylesheet" href="admin.css"></head>
<body><main><h1>E-postlogg</h1><?= $panel ?></main></body></html>
