<?php
use Steinhaug\EmailRoutesHq\{MailAdmin, MailLog};

require dirname(__DIR__).'/vendor/autoload.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$port = getenv('MAIL_TEST_MYSQL_PORT') ?: throw new RuntimeException('Set MAIL_TEST_MYSQL_PORT');
$db = new mysqli('127.0.0.1', getenv('MAIL_TEST_MYSQL_USER') ?: 'root', getenv('MAIL_TEST_MYSQL_PASSWORD') ?: '', '', (int)$port);

function reserveRow(mysqli $db, string $key, int $hour = 300): array
{
    $row = [
        'function'=>'transactional', 'category'=>'transactional', 'transport'=>'smtp', 'stream'=>null,
        'template'=>'order', 'ref_type'=>'order', 'ref_id'=>$key, 'recipient'=>'shop@example.org',
        'recipient_hash'=>hash('sha256','shop@example.org'), 'dedupe_key'=>hash('sha256',$key),
        'origin'=>'cli', 'origin_ip'=>null, 'origin_script'=>'concurrency.php', 'user_triggered'=>false,
        'config_hash'=>hash('sha256','test'),
    ];
    return (new MailLog($db))->reserve($row, ['installation_hour'=>$hour], null, false);
}

function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? '') === 'worker') {
    $db->select_db($argv[2]);
    $db->query('INSERT INTO ready VALUES ()');
    reserveRow($db, 'shared');
    reserveRow($db, 'unique-'.$argv[3], 4);
    // A worker disappearing here leaves both committed reservations visible.
    exit(0);
}

$schema = 'mail_parallel_'.bin2hex(random_bytes(8));
$db->query("CREATE DATABASE `$schema`");
$children = [];
try {
    $db->select_db($schema);
    $db->multi_query(file_get_contents(dirname(__DIR__).'/schema.sql'));
    while ($db->more_results()) {
        $db->next_result();
    }
    $db->query('CREATE TABLE ready (id INT AUTO_INCREMENT PRIMARY KEY)');
    $db->begin_transaction();
    $db->query('SELECT id FROM mail_state WHERE id=1 FOR UPDATE');
    for ($i=0; $i<8; ++$i) {
        $children[] = proc_open([PHP_BINARY, __FILE__, 'worker', $schema, (string)$i], [], $pipes);
    }
    $until = microtime(true)+20;
    // A separate session sees arrival commits while the gate holds a row lock.
    $watch = new mysqli('127.0.0.1', getenv('MAIL_TEST_MYSQL_USER') ?: 'root', getenv('MAIL_TEST_MYSQL_PASSWORD') ?: '', $schema, (int)$port);
    do {
        $ready = (int)$watch->query('SELECT COUNT(*) FROM ready')->fetch_row()[0];
        usleep(20000);
    } while ($ready < count($children) && microtime(true)<$until);
    $db->commit();
    expect($ready === 8, 'Workers did not reach start barrier');
    foreach ($children as $child) {
        expect(proc_close($child) === 0, 'Worker failed');
    }
    $children = [];
    $count = fn(string $where): int => (int)$db->query("SELECT COUNT(*) FROM mail_log WHERE $where")->fetch_row()[0];
    expect($count("status='pending' AND ref_id='shared'") === 1, 'Duplicate reservation admitted');
    expect($count("status='pending'") === 4, 'Breaker admitted wrong volume');
    expect($count("status='blocked'") === 12, 'Missing blocked log');
    expect($db->query('SELECT halted_at FROM mail_state')->fetch_row()[0] !== null, 'Breaker did not latch');
    $db->query("UPDATE mail_log SET created_at=NOW(3)-INTERVAL 11 MINUTE WHERE status='pending'");
    $unknown = (new MailAdmin($db))->history(['status'=>'unknown']);
    expect(count($unknown) === 4 && $unknown[0]['error_code'] === 'SEND_UNKNOWN', 'Orphan pending display');

    $id = (int)$db->query("SELECT id FROM mail_log WHERE ref_id='shared' AND status='pending'")->fetch_row()[0];
    (new MailLog($db))->finish($id,'accepted',null,'test-id',null,1);
    $db->query("DELETE FROM mail_log WHERE id=$id");
    $db->query('UPDATE mail_state SET halted_at=NULL,resumed_after_id=(SELECT MAX(id) FROM mail_log)');
    expect(reserveRow($db,'shared')[1] === 'DUPLICATE', 'Retention lost order dedupe');

    // Abusive blocked requests must not make quota lookups scan the entire history.
    for ($i=0; $i<15; ++$i) {
        $db->query("INSERT INTO mail_log (`function`,category,transport,template,recipient_hash,dedupe_key,status,
                        origin,user_triggered,config_hash)
                    SELECT `function`,category,transport,template,recipient_hash,dedupe_key,'blocked',
                        origin,user_triggered,config_hash FROM mail_log LIMIT 8192");
    }
    $db->query('ANALYZE TABLE mail_log');
    $hash = hash('sha256','shop@example.org');
    foreach ([
        "attempted=1 AND created_at>=NOW(3)-INTERVAL 1 DAY AND id>0 LIMIT 1999,1",
        "attempted=1 AND recipient_hash='$hash' AND created_at>=NOW(3)-INTERVAL 1 HOUR LIMIT 19,1",
        "attempted=1 AND origin_ip=INET6_ATON('192.0.2.1') AND user_triggered=1 AND created_at>=NOW(3)-INTERVAL 1 HOUR LIMIT 4,1",
    ] as $where) {
        $sql = "SELECT id FROM mail_log WHERE $where";
        $plan = $db->query('EXPLAIN '.$sql)->fetch_assoc();
        expect($plan['key'] !== null && in_array($plan['type'], ['ref','range','const'],true), 'Quota lookup requires scan');
        $samples = [];
        for ($i=0; $i<11; ++$i) {
            $start = hrtime(true);
            $db->query($sql);
            $samples[] = (hrtime(true)-$start)/1e6;
        }
        sort($samples);
        printf("Quota index %s median %.3f ms\n",$plan['key'],$samples[5]);
        expect($samples[5]<5, 'Quota lookup median exceeds 5 ms');
    }
    echo "Concurrent reservations, persistent dedupe and crash visibility passed.\n";
} finally {
    $db->rollback();
    foreach ($children as $child) {
        if (is_resource($child)) {
            proc_close($child);
        }
    }
    $db->query("DROP DATABASE `$schema`");
}
