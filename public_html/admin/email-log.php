<?php

use Steinhaug\EmailRoutesHq\MailAdmin;

if (!is_file(__DIR__.'/func.inc.php')) {
    http_response_code(503);
    exit('Denne siden kjøres i Easy Webshop-administrasjonen.');
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST', true, 405);
    exit;
}
header('Cache-Control: no-store');

// Called by the shell template after session_start() and ValidateUser(), so POST is authenticated too.
$renderPage = static function (mysqli $mysqli, array $mail_conf): string {
    $admin = new MailAdmin($mysqli, $mail_conf['table_prefix'] ?? 'mail_');
    $_SESSION['mail_csrf'] ??= bin2hex(random_bytes(32));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sendTest = static fn () => email_transactional(null, $mail_conf['from_email'] ?? '', 'Testmail fra e-postloggen',
            'Denne testmeldingen ble sendt fra e-postloggen i administrasjonen.', false,
            opt: ['template' => 'admin_test', 'dedupe_key' => 'admin_test:'.bin2hex(random_bytes(8))]);
        // Resending needs the order data to rebuild the message; do that from the order view.
        $resend = static fn () => throw new RuntimeException('Send på nytt gjøres fra ordrevisningen.');
        try {
            $flash = ['msg' => $admin->handle($_POST, $_SESSION['mail_csrf'], $sendTest, $resend)];
        } catch (RuntimeException $e) {
            $flash = ['error' => $e->getMessage()];
        }
        header('Location: email-log.php?'.http_build_query($flash), true, 303);
        exit;
    }
    ob_start();
    try {
        $admin->render($mail_conf, array_diff_key($_GET, ['msg' => 1, 'error' => 1]), $_SESSION['mail_csrf']);
        return ob_get_clean();
    } catch (Throwable) {
        ob_end_clean();
        http_response_code(503);
        return '<p>E-postloggen kunne ikke lastes. Kontroller databaseforbindelsen og loggtabellene.</p>';
    }
};

require __DIR__.'/__shell_template.php';
