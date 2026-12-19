<?php
require dirname(__DIR__).'/vendor/autoload.php';

use Steinhaug\EmailRoutesHq\{Dispatcher, MailAdmin, MailLog};

function check(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
}

// Create an isolated schema even if the supplied server already hosts other apps.
$port = getenv('MAIL_TEST_MYSQL_PORT') ?: throw new RuntimeException('Set MAIL_TEST_MYSQL_PORT');
$db = new mysqli('127.0.0.1', getenv('MAIL_TEST_MYSQL_USER') ?: 'root', getenv('MAIL_TEST_MYSQL_PASSWORD') ?: '', '', (int)$port);
$schema = 'mail_test_'.bin2hex(random_bytes(8));
$db->query("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
$dir = sys_get_temp_dir().'/'.$schema;
mkdir($dir, 0700);
try {
    $db->select_db($schema);
    $db->multi_query(file_get_contents(dirname(__DIR__).'/schema.sql'));
    while ($db->more_results()) {
        $db->next_result();
    }
    $base = ['from_email'=>'shop@example.org', 'from_name'=>'Shop', 'dev_dir'=>$dir];
    $smtp = ['smtp'=>['host'=>'smtp.invalid','port'=>587,'username'=>'user','password'=>'private-password','encryption'=>'tls']];
    $pm = ['postmark'=>['server_token'=>'private-token','stream_transactional'=>'outbound','stream_internal'=>'internal']];
    $calls = [];
    $deliver = function ($transport,$config,$message,$stream) use (&$calls) {
        $calls[] = [$transport,$stream];
        return $transport === 'postmark' ? ['failed','AUTH_FAILED',null,'HTTP 401'] : ['accepted',null,'smtp-id',null];
    };
    $log = new MailLog($db);
    $send = function ($fn, $cfg, $ref, array $opt = [], $subject = 'private subject') use ($base,$log,$deliver) {
        $dispatcher = new Dispatcher($log, $cfg+$base, $deliver);
        return $dispatcher->send($fn, null, 'test@example.org', $subject, 'private body', opt: $opt+['template'=>'order','ref_type'=>'order','ref_id'=>$ref]);
    };
    check($send('dispatch', $smtp, '1')->ok, 'SMTP dispatch');
    $admin = new MailAdmin($db);
    ob_start();
    $admin->render($smtp, []);
    $panel = ob_get_clean();
    check(str_contains($panel, 'Ingen sendefeil registrert siste døgn.') && !str_contains($panel, '<table>'), 'quiet during normal operation');
    check($send('transactional', $smtp, 'smtp-transactional')->ok, 'SMTP only transactional');
    check($send('dispatch', $smtp, '1')->code === 'DUPLICATE', 'same order');
    $r = $send('dispatch', $smtp, '1', ['force_resend'=>true]);
    check($r->ok && $db->query("SELECT resend_of FROM mail_log WHERE id=$r->log_id")->fetch_row()[0] > 0, 'manual resend');
    check($send('transactional',$pm, '2')->code === 'AUTH_FAILED', 'Postmark only');
    $issues = $admin->history(['view'=>'issues','transport'=>'postmark']);
    check(count($issues) === 1 && $issues[0]['error_code'] === 'AUTH_FAILED','individual Postmark failure');
    ob_start();
    $admin->render($pm, []);
    $panel = ob_get_clean();
    check(str_contains($panel, 'HTTP 401') && str_contains($panel,'MAIL-'.$issues[0]['id']), 'provider detail and reference visible');
    check($send('transactional',$pm+$smtp,'3',['category'=>'internal'])->code === 'AUTH_FAILED', 'both auth failed');
    check($calls === [['smtp',null],['smtp',null],['smtp',null],['postmark','outbound'],['postmark','internal']], 'no fallback');
    $noInternal = $pm;
    unset($noInternal['postmark']['stream_internal']);
    check($send('transactional',$noInternal+$smtp,'internal',['category'=>'internal'])->code === 'AUTH_FAILED' && end($calls) === ['postmark','outbound'], 'internal falls back to transactional stream');
    check($send('dispatch',$pm,'4')->code === 'CONFIG_MISSING', 'dispatch requires SMTP');
    check($send('dispatch',[],'5')->code === 'CONFIG_MISSING' && !glob($dir.'/*.eml'), 'no implicit dev');
    check($send('dispatch',$smtp,'6',[], "bad\r\nBcc: a@b.no")->code === 'INVALID_RECIPIENT', 'CRLF');
    // Without a ref only identical content is a duplicate; template defaults to the function name.
    $plain = new Dispatcher($log, $smtp+$base, $deliver);
    $r = $plain->send('dispatch', null, 'owner@example.org', 'Ny ordre #1', 'A');
    check($r->ok && $db->query("SELECT template FROM mail_log WHERE id=$r->log_id")->fetch_row()[0] === 'dispatch', 'default template');
    check($plain->send('dispatch', null, 'owner@example.org', 'Ny ordre #2', 'B')->ok, 'different content is not a duplicate');
    check($plain->send('dispatch', null, 'owner@example.org', 'Ny ordre #2', 'B')->code === 'DUPLICATE', 'identical content is a duplicate');
    $newsletter = ['postmark'=>['server_token'=>'token','stream_broadcast'=>'newsletter'], 'limits'=>['broadcast_hour'=>1]];
    check($send('broadcast',$pm+$smtp,'7')->code === 'CONFIG_MISSING','requires broadcast stream');
    check($send('broadcast',$newsletter,'7')->code === 'AUTH_FAILED' && end($calls) === ['postmark','newsletter'],'Postmark only broadcast');
    $r = $send('broadcast',$newsletter+$smtp,'8');
    check($r->code === 'RATE_LIMITED' && $r->transport === 'postmark','broadcast quota, Postmark wins over SMTP');
    check($send('broadcast',$smtp,'smtp-broadcast')->transport === 'smtp' && end($calls) === ['smtp',null], 'SMTP only newsletter');
    // A null sender uses the stream's own sender on Postmark, otherwise from_email.
    $senders = [];
    $capture = function ($t, $c, $m) use (&$senders) { $senders[] = $m['from']; return ['accepted', null, 'id', null]; };
    $withSender = ['postmark'=>['server_token'=>'t','stream_transactional'=>'outbound','stream_transactional_sender'=>'ordre@example.org',
        'stream_broadcast'=>'news','stream_broadcast_sender'=>'nyhet@example.org']] + $smtp + $base;
    foreach (['transactional','broadcast','dispatch'] as $fn) {
        (new Dispatcher($log, $withSender, $capture))->send($fn, null, 'sender@example.org', 'S', 'B', opt:['template'=>'sender_'.$fn]);
    }
    (new Dispatcher($log, $pm+$base, $capture))->send('transactional', null, 'sender@example.org', 'S', 'B', opt:['template'=>'sender_fallback']);
    (new Dispatcher($log, $withSender, $capture))->send('transactional', 'egen@example.org', 'sender@example.org', 'S', 'B', opt:['template'=>'sender_explicit']);
    check($senders === ['ordre@example.org','nyhet@example.org','shop@example.org','shop@example.org','egen@example.org'], 'per-stream default sender');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    for ($i=0; $i<10; $i++) {
        $r = $send('dispatch',$smtp,'ip'.$i,['user_triggered'=>true]);
        check($i < 5 ? $r->ok : $r->code === 'RATE_LIMITED','IP quota');
    }
    $logsBefore = $db->query('SELECT COUNT(*) FROM mail_log')->fetch_row()[0];
    foreach ([null, []] as $missingConfig) {
        try {
            email_routes_configure($db, $missingConfig);
            throw new LogicException('Expected configure to reject missing credentials');
        } catch (RuntimeException $e) {
            check($e->getMessage() === 'error missing credentials', 'missing configuration message');
        }
    }
    $errorLog = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    foreach (['email_dispatch', 'email_transactional', 'email_broadcast'] as $sendWithoutConfig) {
        $r = $sendWithoutConfig(null, 'test@example.org', 'Test subject', 'Test body');
        check($r->code === 'CONFIG_MISSING' && $r->log_id === null, 'unconfigured send returns CONFIG_MISSING');
    }
    ini_set('error_log', $errorLog);
    check($db->query('SELECT COUNT(*) FROM mail_log')->fetch_row()[0] === $logsBefore, 'no log entry without configuration');
    email_routes_configure($db,['env'=>'dev']+$base);
    $r = email_dispatch(null,'mime@example.org','Private subject','Private body',opt:['template'=>'dev']);
    check($r->status === 'stored' && count(glob($dir.'/*.eml')) === 1,'real dev MIME');
    $db->query('CREATE TEMPORARY TABLE checkout_order (id INT) ENGINE=InnoDB');
    $db->begin_transaction();
    $db->query('INSERT INTO checkout_order VALUES (1)');
    $r = email_dispatch(null,'mime@example.org','Private subject','Private body',opt:['template'=>'outer']);
    check(!$r->ok, 'sending inside checkout transaction');
    $db->rollback();
    check(!$db->query('SELECT id FROM checkout_order')->num_rows, 'caller rollback preserved');
    $db->query('INSERT INTO checkout_order VALUES (2)');
    $r = $send('transactional',$pm,'checkout');
    check($db->query('SELECT id FROM checkout_order')->num_rows === 1 && str_contains(MailAdmin::userMessage('checkout',$r->code),'Bestillingen er registrert'), 'checkout survives mail failure');
    $before = count($calls);
    $limits = ['limits'=>['installation_hour'=>15,'recipient_hour'=>1000]]+$smtp;
    for ($i=0; $i<1000; $i++) {
        $r = $send('dispatch',$limits,'loop'.$i);
        check($r->ok || $r->code === 'MAIL_HALTED','loop breaker '.$i);
    }
    check($r->code === 'MAIL_HALTED' && count($calls)-$before <= 15, 'persistent breaker');
    $admin = new MailAdmin($db);
    check(in_array('MAIL_HALTED', array_column($admin->alerts(),'error_code'),true),'breaker alert');
    $abandoned = $db->query("SELECT MIN(id) FROM mail_log WHERE status='accepted'")->fetch_row()[0];
    $db->query("UPDATE mail_log SET status='pending', created_at=NOW()-INTERVAL 11 MINUTE WHERE id=$abandoned");
    check($admin->history(['id'=>$abandoned,'status'=>'unknown'])[0]['error_code'] === 'SEND_UNKNOWN','crashed send visible');
    $admin->handle(['mail_action'=>'reactivate','mail_csrf'=>'test-csrf'],'test-csrf',fn()=>null,fn()=>null);
    check($send('dispatch',$limits,'after-resume')->ok, 'admin reactivation');
    $rows = json_encode($db->query('SELECT * FROM mail_log')->fetch_all(MYSQLI_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE);
    foreach (['private body','private subject','private-token','private-password'] as $sensitive) {
        check(stripos($rows,$sensitive) === false, 'log privacy');
    }
    // configure() creates the tables under the configured prefix on first use, and the admin reads them.
    email_routes_configure($db, ['env'=>'dev', 'table_prefix'=>'ews_mail_']+$base);
    email_routes_configure($db, ['env'=>'dev', 'table_prefix'=>'ews_mail_']+$base); // second call finds the schema
    $r = email_dispatch(null, 'prefix@example.org', 'S', 'B');
    check($r->status === 'stored' && (int)$db->query('SELECT COUNT(*) FROM ews_mail_log')->fetch_row()[0] === 1, 'prefixed tables created and used');
    check(count((new MailAdmin($db, 'ews_mail_'))->history(['view'=>'all'])) === 1, 'admin reads prefixed tables');
    // Wrappers such as Mysqli2 throw their own exception from query(); table creation must not depend on mysqli_sql_exception.
    $wrapper = new class('127.0.0.1', getenv('MAIL_TEST_MYSQL_USER') ?: 'root', getenv('MAIL_TEST_MYSQL_PASSWORD') ?: '', $schema, (int)$port) extends mysqli {
        public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool { throw new LogicException('wrapper error'); }
    };
    email_routes_configure($wrapper, ['env'=>'dev', 'table_prefix'=>'wrap_mail_']+$base);
    check($db->query("SHOW TABLES LIKE 'wrap\\_mail\\_receipt'")->num_rows === 1, 'tables created through a throwing mysqli wrapper');
    echo "Dispatch integration OK\n";
} finally {
    foreach (glob($dir.'/*.eml') as $file) {
        unlink($file);
    }
    rmdir($dir);
    $db->query("DROP DATABASE `$schema`");
}
