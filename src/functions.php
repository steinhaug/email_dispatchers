<?php
use Steinhaug\EmailRoutesHq\Dispatcher;
use Steinhaug\EmailRoutesHq\MailLog;
use Steinhaug\EmailRoutesHq\MailResult;

function email_routes_configure(mysqli $db, ?array $mail_conf = null): void
{
    if (!$mail_conf) {
        unset($GLOBALS['email_routes_dispatcher']);
        throw new RuntimeException('error missing credentials');
    }
    $log = new MailLog($db, $mail_conf['table_prefix'] ?? 'mail_');
    try {
        $log->ensureSchema();
    } catch (Throwable) {
        // Sends will report INTERNAL_ERROR; a missing CREATE privilege must not take the whole site down.
        error_log('email_routes: could not create mail tables, check the CREATE privilege');
    }
    $GLOBALS['email_routes_dispatcher'] = new Dispatcher($log, $mail_conf);
}

function email_routes_send(...$args): MailResult
{
    $dispatcher = $GLOBALS['email_routes_dispatcher'] ?? null;
    if (!$dispatcher instanceof Dispatcher) {
        // No database yet, so the PHP error log is the only place this can be recorded.
        error_log('email_routes: send called before email_routes_configure(), mail not sent');
        return new MailResult('blocked', 'CONFIG_MISSING');
    }
    return $dispatcher->send(...$args);
}

function email_dispatch($from, $to, $subject, $body, $is_html = true, $attachments = [], $altBody = null, $headers = [], $postmark = true, array $opt = []): MailResult
{
    return email_routes_send('dispatch', $from, $to, $subject, $body, $is_html, $attachments, $altBody, $headers, $opt);
}

function email_transactional($from, $to, $subject, $body, $is_html = true, $attachments = [], $altBody = null, $headers = [], $postmark = true, array $opt = []): MailResult
{
    return email_routes_send('transactional', $from, $to, $subject, $body, $is_html, $attachments, $altBody, $headers, $opt);
}

function email_broadcast($from, $to, $subject, $body, $is_html = true, $attachments = [], $altBody = null, $headers = [], $postmark = true, array $opt = []): MailResult
{
    return email_routes_send('broadcast', $from, $to, $subject, $body, $is_html, $attachments, $altBody, $headers, $opt);
}

/** @deprecated Use email_dispatch() and inspect MailResult. */
function email_dispatch_legacy($from, $to, $subject, $body, $is_html = true, $attachments = [], $altBody = null, $headers = [], $postmark = true, array $opt = []): ?string
{
    $opt += ['template' => 'legacy_dispatch'];
    $result = email_dispatch($from, $to, $subject, $body, $is_html, $attachments, $altBody, $headers, $postmark, $opt);
    return $result->ok ? null : trim($result->code . ' ' . $result->ref);
}
