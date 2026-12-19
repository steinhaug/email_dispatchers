<?php
// Standalone process: exercise the real message builder against a captured HTTP exchange.
namespace Steinhaug\EmailRoutesHq;

require dirname(__DIR__) . '/vendor/autoload.php';

function check($condition, $label) {
    if (!$condition) {
        throw new \RuntimeException($label);
    }
}

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mail-test-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$cfg = ['env' => 'dev', 'dev_dir' => $dir, 'postmark' => ['server_token' => 'test-token']];
$message = [
    'from' => 'sender@example.test', 'to' => 'receiver@example.test', 'subject' => 'MIME test',
    'body' => '<p>Example</p>', 'altBody' => 'Example', 'is_html' => true,
    'headers' => ['X-Mail-Origin' => 'test'], 'reply_to' => 'reply@example.test',
    'attachments' => [['mode' => 'string', 'name' => 'test.txt', 'data' => '123']],
];
try {
    $eml = static fn($config, $m) => Transport::send('eml', $config, $m, null);
    check($eml($cfg, $message)[0] === 'stored', 'MIME storage');
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.eml');
    check(count($files) === 1, 'one MIME file');
    $mime = file_get_contents($files[0]);
    foreach (['multipart/alternative', 'test.txt', 'X-Mail-Origin: test', 'Reply-To: reply@example.test'] as $part) {
        check(str_contains($mime, $part), "MIME $part");
    }
    check($eml(['env' => 'production'] + $cfg, $message)[0] === 'failed', 'production EML refused');
    check($eml(['webroot' => $dir] + $cfg, $message)[0] === 'failed', 'public EML refused');
    check($eml($cfg, ['headers' => ['bcc' => 'other@example.test']] + $message)[0] === 'failed', 'Bcc refused');
    check($eml($cfg, ['subject' => "Foo\r\nBcc: bar"] + $message)[1] === 'INVALID_RECIPIENT', 'CRLF refused');
    $cfg['env'] = 'production';
    $mock = new \GuzzleHttp\Handler\MockHandler();
    $history = [];
    $stack = \GuzzleHttp\HandlerStack::create($mock);
    $stack->push(\GuzzleHttp\Middleware::history($history));
    $pm = static fn($stream = 'outbound') => Transport::send('postmark', $cfg, $message, $stream, $stack);
    $cases = [
        [200, ['ErrorCode' => 0, 'MessageID' => 'test-id'], null],
        [200, ['ErrorCode' => 300, 'MessageID' => 'test-id'], 'SEND_FAILED'],
        [200, ['MessageID' => 'test-id'], 'SEND_UNKNOWN'],
        [200, ['ErrorCode' => 0], 'SEND_UNKNOWN'],
        [401, [], 'AUTH_FAILED'], [422, ['ErrorCode' => 406], 'RECIPIENT_SUPPRESSED'],
        [429, [], 'PROVIDER_RATE_LIMITED'], [503, [], 'TRANSPORT_UNAVAILABLE'],
    ];
    foreach ($cases as [$http, $json, $expected]) {
        $mock->append(new \GuzzleHttp\Psr7\Response($http, [], json_encode($json + ['Message' => "Invalid 'From' test-token\r\nx"])));
        $result = $pm();
        check($result[1] === $expected, "HTTP $http code");
        check(!str_contains(json_encode($result), 'test-token') && !str_contains((string)$result[3], "\n"), 'token and CRLF washed');
        // The SDK replaces 401/500/503 bodies with its own text; other failures keep Postmark's Message.
        check($expected === null || in_array($http, [401, 500, 503], true) || str_contains($result[3], "Invalid 'From' ***"), "HTTP $http provider message kept");
    }
    $request = $mock->getLastRequest();
    check((string)$request->getUri() === 'https://api.postmarkapp.com/email' && $request->getMethod() === 'POST', 'SDK endpoint');
    check(str_starts_with($request->getHeaderLine('User-Agent'), 'Postmark-PHP') && $request->getHeaderLine('X-Postmark-Server-Token') === 'test-token', 'SDK authentication');
    $payload = json_decode((string)$request->getBody(), true);
    check($payload['To'] === $message['to'] && $payload['MessageStream'] === 'outbound', 'recipient and stream');
    check($payload['Attachments'][0]['Content'] === base64_encode('123'), 'JSON attachment');
    foreach ([0 => 'TRANSPORT_UNAVAILABLE', 1 => 'SEND_UNKNOWN'] as $connectTime => $code) {
        $mock->append(new \GuzzleHttp\Exception\ConnectException('Timeout', $request, null,
            ['errno' => CURLE_OPERATION_TIMEDOUT, 'connect_time' => $connectTime]));
        check($pm()[1] === $code, 'timeout mapping');
    }
    $mock->append(new \GuzzleHttp\Psr7\Response(200, [], '{"ErrorCode":0,"MessageID":"news-id"}'));
    check($pm('newsletter')[0] === 'accepted', 'broadcast accepted');
    check(json_decode((string)$mock->getLastRequest()->getBody(), true)['MessageStream'] === 'newsletter', 'broadcast stream');
    check(count($history) === count($cases) + 3, 'one HTTP attempt per call');
    // Easy Webshop attachment shapes: 'mime' key, extensionless name, inline cid.
    $png = $dir . DIRECTORY_SEPARATOR . 'qr.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
    $shop = ['attachments' => [
        ['mode' => 'string', 'data' => '%PDF-1.4', 'name' => 'Faktura 1042', 'mime' => 'application/pdf'],
        ['mode' => 'inline', 'filename' => $png, 'cid' => 'vipps-qr', 'name' => 'vipps-qr.png'],
    ], 'body' => '<img src="cid:vipps-qr">'] + $message;
    $mock->append(new \GuzzleHttp\Psr7\Response(200, [], '{"ErrorCode":0,"MessageID":"pdf-id"}'));
    check(Transport::send('postmark', $cfg, $shop, 'outbound', $stack)[0] === 'accepted', 'shop attachments accepted');
    $sent = json_decode((string)$mock->getLastRequest()->getBody(), true)['Attachments'];
    check($sent[0]['ContentType'] === 'application/pdf' && $sent[1]['ContentID'] === 'cid:vipps-qr', 'Postmark mime alias and cid');
    unlink($png);
    foreach ([0, 65] as $errno) { // Guzzle handles empty responses and CURLE_SEND_FAIL_REWIND here.
        $replays = 0;
        $handler = static function ($request, $options) use ($errno, &$replays) {
            $factory = new \GuzzleHttp\Handler\CurlFactory(0);
            $easy = $factory->create($request, $options);
            $easy->errno = $errno;
            return $factory::finish(static function () use (&$replays) {
                ++$replays;
                throw new \RuntimeException('Unexpected replay');
            }, $easy, $factory);
        };
        $result = Transport::send('postmark', $cfg, $message, 'outbound', $handler);
        check($result[1] === 'SEND_UNKNOWN' && $replays === 0, 'cURL handler does not repeat uncertain POST');
    }
} finally {
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
echo "Transport tests passed.\n";
