<?php

$file = __DIR__.'/credentials.php';
if (!is_file($file)) {
    throw new RuntimeException('error missing credentials');
}
$config = require $file;
$c = $config['database'];
$db = new mysqli($c['host'], $c['user'], $c['password'], $c['database'], $c['port']);
$db->set_charset('utf8mb4');

return ['db' => $db, 'mail' => $config['mail'] ?? []];
