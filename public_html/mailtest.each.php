<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $settings = require ($argv[1] ?? dirname(__DIR__).'/mail-bootstrap.php');
    email_routes_configure($settings['db'], $settings['mail'] ?? null);
} catch (Throwable $e) {
    $message = $e->getMessage() === 'error missing credentials'
        ? $e->getMessage()
        : 'Kunne ikke laste testoppsettet. Kontroller databaseforbindelsen og konfigurasjonen.';
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

$to = $settings['mail']['from_email'];
$run = bin2hex(random_bytes(8));
$exitCode = 0;
foreach (['email_dispatch', 'email_transactional', 'email_broadcast'] as $send) {
    $options = ['template' => 'test_'.$send, 'dedupe_key' => $send.':'.$run];
    $result = $send(null, $to, 'Test av '.$send, 'Dette er en vanlig testmelding fra '.$send.'.', false, opt: $options);
    echo implode(' ', array_filter([$send, $result->status, $result->transport, $result->code, $result->ref])), PHP_EOL;
    if (!$result->ok) {
        $exitCode = 1;
    }
}
exit($exitCode);
