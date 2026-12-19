<?php

namespace Steinhaug\EmailRoutesHq;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Postmark\Models\PostmarkException;

final class Transport
{
    /** @internal Called only after the pending log row is committed. */
    public static function send(string $transport, array $config, array $message, ?string $stream, ?callable $httpHandler = null): array
    {
        try {
            $result = self::build($transport, $config, $message, $stream, $httpHandler);
        } catch (\Throwable $e) {
            $result = ['failed', 'INTERNAL_ERROR', null, $e->getMessage() ?: 'Invalid message, attachment or transport configuration.'];
        }
        $result[3] = self::clean($result[3], $config);
        return $result;
    }

    /** Strips credentials, control and non-ASCII bytes so the detail is safe to log and display. */
    private static function clean(?string $detail, array $config): ?string
    {
        if ($detail === null) {
            return null;
        }
        $secrets = array_filter([$config['smtp']['password'] ?? null, $config['postmark']['server_token'] ?? null],
            static fn ($s) => is_string($s) && $s !== '');
        $detail = trim(preg_replace('/[^\x20-\x7E]+/', ' ', str_replace($secrets, '***', $detail)));
        return substr($detail, 0, 500);
    }

    private static function build(string $transport, array $config, array $message, ?string $stream, ?callable $httpHandler): array
    {
        $env = $config['env'] ?? 'production';
        if ($transport === 'eml' ? $env !== 'dev' : $env !== 'production') {
            throw new \InvalidArgumentException("Transport $transport er ikke tillatt med env=$env");
        }
        foreach (['from', 'to', 'reply_to'] as $key) {
            $address = $message[$key] ?? null;
            if ($key === 'reply_to' && $address === null) {
                continue;
            }
            if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL) ||
                strpbrk($address, "\r\n\0") !== false) {
                return ['blocked', 'INVALID_RECIPIENT', null, null];
            }
        }
        foreach (['subject', 'from_name', 'to_name'] as $key) {
            if (strpbrk($message[$key] ?? '', "\r\n\0") !== false) {
                return ['blocked', 'INVALID_RECIPIENT', null, null];
            }
        }
        $headers = self::headers($message['headers'] ?? []);
        $parts = self::attachments($message['attachments'] ?? []);
        if ($transport === 'postmark') {
            return self::postmark($config['postmark'], $message, $stream, $headers, $parts, $httpHandler);
        }
        if (!in_array($transport, ['eml', 'smtp'], true)) {
            throw new \InvalidArgumentException("Ukjent transport $transport");
        }
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($message['from'], $message['from_name'] ?? '');
        $mail->addAddress($message['to'], $message['to_name'] ?? '');
        if (isset($message['reply_to'])) {
            $mail->addReplyTo($message['reply_to']);
        }
        $mail->Subject = $message['subject'];
        $mail->Body = $message['body'];
        $mail->isHTML($message['is_html']);
        if ($message['is_html']) {
            $mail->AltBody = $message['altBody'] ?? '';
        }
        foreach ($headers as $header) {
            $mail->addCustomHeader($header['Name'], $header['Value']);
        }
        foreach ($parts as [$name, $bytes, $type, $cid]) {
            if ($cid === null) {
                $mail->addStringAttachment($bytes, $name, 'base64', $type);
            } else {
                $mail->addStringEmbeddedImage($bytes, $cid, $name, 'base64', $type);
            }
        }
        $domain = substr(strrchr($message['from'], '@'), 1);
        $mail->MessageID = '<' . bin2hex(random_bytes(16)) . '@' . (strlen($domain) <= 29 ? $domain : 'mail.invalid') . '>';
        $mail->preSend();
        if ($transport === 'eml') {
            return self::store($config, $mail->getSentMIMEMessage());
        }
        return self::smtp($config['smtp'], $mail);
    }

    private static function headers(array|string $input): array
    {
        if (is_string($input)) {
            $input = preg_split('/\r?\n/', trim($input), -1, PREG_SPLIT_NO_EMPTY);
        }
        $headers = [];
        foreach ($input as $name => $value) {
            if (is_int($name)) {
                [$name, $value] = array_pad(explode(':', $value, 2), 2, null);
            }
            if (!is_string($value) || strpbrk($value, "\r\n\0") !== false ||
                !preg_match('/^(?:X-[a-z0-9-]+|List-ID|Precedence|Auto-Submitted)$/iD', $name) ||
                preg_match('/^X-(?:PM-|SMTPAPI|Original-To|Envelope-To)/i', $name)) {
                throw new \InvalidArgumentException('Ugyldig eller ikke tillatt header: ' . (is_string($name) ? $name : '?'));
            }
            $headers[] = ['Name' => $name, 'Value' => trim($value)];
        }
        return $headers;
    }

    private static function attachments(array $items): array
    {
        $parts = [];
        foreach ($items as $item) {
            $cid = null;
            switch ($item['mode'] ?? '') {
                case 'string':
                    $bytes = $item['data'] ?? null;
                    $name = $item['name'] ?? '';
                    break;
                case 'inline':
                case 'file':
                    $inline = $item['mode'] === 'inline';
                    $path = $item[$inline ? 'filename' : 'path'] ?? '';
                    if ($path === '' || str_contains($path, '://') || !is_file($path)) {
                        throw new \InvalidArgumentException('Vedleggsfil finnes ikke: ' . basename((string)$path));
                    }
                    $bytes = @file_get_contents($path);
                    $name = $item['name'] ?? basename($path);
                    if ($inline) {
                        $cid = $item['cid'] ?? '';
                        if (!preg_match('/^[A-Za-z0-9._@+-]+$/D', $cid)) {
                            throw new \InvalidArgumentException('Ugyldig cid for inline-vedlegg: ' . $name);
                        }
                    }
                    break;
                default:
                    throw new \InvalidArgumentException("Ukjent vedleggsmodus (bruk 'string', 'file' eller 'inline')");
            }
            // Easy Webshop passes 'mime'; 'type' is kept for existing callers.
            $type = $item['type'] ?? $item['mime'] ?? PHPMailer::filenameToType($name);
            if (!is_string($bytes) || $name === '' || strpbrk($name, "\r\n\0") !== false ||
                !preg_match('~^[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+$~iD', $type)) {
                throw new \InvalidArgumentException('Vedlegg mangler innhold, navn eller gyldig type: ' . $name);
            }
            $parts[] = [$name, $bytes, $type, $cid];
        }
        return $parts;
    }

    private static function store(array $config, string $mime): array
    {
        $path = $config['dev_dir'] ?? '';
        $dir = $path === '' ? false : realpath($path);
        if ($dir === false || !is_dir($dir)) {
            throw new \InvalidArgumentException('dev_dir finnes ikke');
        }
        foreach ([$_SERVER['DOCUMENT_ROOT'] ?? '', dirname(__DIR__) . '/public_html', $config['webroot'] ?? ''] as $root) {
            if ($root === '' || ($root = realpath($root)) === false) {
                continue;
            }
            $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $directory = $dir . DIRECTORY_SEPARATOR;
            if (PHP_OS_FAMILY === 'Windows' ? stripos($directory, $prefix) === 0 : str_starts_with($directory, $prefix)) {
                throw new \InvalidArgumentException('dev_dir ligger i webroot');
            }
        }
        $tmp = @tempnam($dir, 'mail-');
        if ($tmp === false) {
            throw new \RuntimeException('Kan ikke skrive til dev_dir');
        }
        try {
            $target = $dir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.eml';
            if (dirname($tmp) !== $dir || @file_put_contents($tmp, $mime) !== strlen($mime) || !@rename($tmp, $target)) {
                throw new \RuntimeException('Kan ikke skrive EML-fil til dev_dir');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        return ['stored', null, null, null];
    }

    private static function smtp(array $config, PHPMailer $mail): array
    {
        $host = $config['host'];
        if (!preg_match('/^(?:[A-Za-z0-9._-]+|\[[0-9a-f:]+\])$/iD', $host) ||
            !in_array($config['encryption'], ['tls', 'ssl'], true) ||
            !filter_var($config['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
            throw new \InvalidArgumentException('Ugyldig SMTP host, port eller encryption');
        }
        // PHPMailer may issue QUIT after AUTH fails. Keep the first failing command and the server's reply.
        $smtp = new class extends SMTP {
            public string $stage = '';
            public int $reply = 0;
            public string $enhanced = '';
            public string $text = '';

            protected function sendCommand($command, $commandstring, $expect)
            {
                $ok = parent::sendCommand($command, $commandstring, $expect);
                if (!$ok && !in_array($command, ['QUIT', 'RSET'], true)) {
                    $this->stage = $command;
                    $this->reply = (int)$this->getError()['smtp_code'];
                    $this->enhanced = (string)$this->getError()['smtp_code_ex'];
                    $this->text = (string)$this->getError()['detail'];
                }
                return $ok;
            }
        };
        $mail->setSMTPInstance($smtp);
        $mail->SMTPDebug = SMTP::DEBUG_OFF;
        $mail->Debugoutput = static function () {};
        $mail->Host = $host;
        $mail->Port = (int)$config['port'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->SMTPSecure = $config['encryption'];
        $mail->Timeout = $smtp->Timelimit = self::timeout($config);
        try {
            $mail->postSend();
            return ['accepted', null, $mail->getLastMessageID(), null];
        } catch (\PHPMailer\PHPMailer\Exception) {
            $code = match (true) {
                $smtp->reply === 535 => 'AUTH_FAILED',
                $smtp->stage === 'RCPT TO' && str_starts_with($smtp->enhanced, '5.1.') => 'INVALID_RECIPIENT',
                $smtp->stage === 'DATA END' && $smtp->reply < 400 => 'SEND_UNKNOWN',
                $smtp->stage === 'STARTTLS' || $smtp->reply < 400 => 'TRANSPORT_UNAVAILABLE',
                default => 'SEND_FAILED',
            };
            $detail = $smtp->reply > 0 ? trim("SMTP {$smtp->reply} {$smtp->enhanced} {$smtp->text}")
                : ($code === 'SEND_UNKNOWN' ? 'SMTP: ingen bekreftelse etter DATA' : 'SMTP: ingen bekreftet forbindelse');
            return [$code === 'SEND_UNKNOWN' ? 'unknown' : 'failed', $code, null, $detail];
        }
    }

    private static function timeout(array $config): int
    {
        $seconds = filter_var($config['timeout'] ?? 10, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($seconds === false) {
            throw new \InvalidArgumentException('Ugyldig timeout');
        }
        return $seconds;
    }

    private static function mailbox(string $address, string $name): string
    {
        return $name === '' ? $address : '"' . addcslashes($name, '\\"') . '" <' . $address . '>';
    }

    private static function postmark(array $config, array $m, ?string $stream, array $headers, array $parts, ?callable $httpHandler): array
    {
        $data = [
            'From' => self::mailbox($m['from'], $m['from_name'] ?? ''),
            'To' => self::mailbox($m['to'], $m['to_name'] ?? ''),
            'Subject' => $m['subject'],
            'MessageStream' => $stream,
            'Headers' => $headers,
        ];
        if ($m['is_html']) {
            $data['HtmlBody'] = $m['body'];
            if (!empty($m['altBody'])) {
                $data['TextBody'] = $m['altBody'];
            }
        } else {
            $data['TextBody'] = $m['body'];
        }
        if (isset($m['reply_to'])) {
            $data['ReplyTo'] = $m['reply_to'];
        }
        foreach ($parts as [$name, $bytes, $type, $cid]) {
            $part = ['Name' => $name, 'Content' => base64_encode($bytes), 'ContentType' => $type];
            if ($cid !== null) {
                $part['ContentID'] = 'cid:' . $cid;
            }
            $data['Attachments'][] = $part;
        }
        $token = $config['server_token'];
        if (strpbrk($token, "\r\n\0") !== false || empty($stream)) {
            throw new \InvalidArgumentException('Ugyldig Postmark-token eller manglende stream');
        }
        $timeout = self::timeout($config);
        $client = new PostmarkMailer($token, $timeout);
        // Guzzle 7 CurlFactory replays a rewind failure unless its retry budget is exhausted.
        $options = ['timeout' => $timeout, 'allow_redirects' => false, '_curl_retries' => 2];
        if ($httpHandler !== null) {
            $options['handler'] = $httpHandler;
        }
        $client->setClient(new Client($options));
        try {
            return self::postmarkResult(200, $client->sendMessage($data));
        } catch (PostmarkException $e) {
            return self::postmarkResult((int)$e->getHttpStatusCode(),
                ['ErrorCode' => $e->getPostmarkApiErrorCode(), 'Message' => $e->getMessage()]);
        } catch (ConnectException | RequestException $e) {
            $ctx = $e->getHandlerContext();
            $errno = $ctx['errno'] ?? null;
            $unknown = !in_array($errno, [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY], true)
                && ($errno === null || $errno === 0 || $errno === 65 || ($ctx['request_size'] ?? 0) > 0
                    || ($errno === CURLE_OPERATION_TIMEDOUT && ($ctx['connect_time'] ?? 0) > 0));
            return [$unknown ? 'unknown' : 'failed', $unknown ? 'SEND_UNKNOWN' : 'TRANSPORT_UNAVAILABLE', null,
                $errno === null ? 'HTTP transport error' : 'cURL '.(int)$errno];
        }
    }

    private static function postmarkResult(int $http, mixed $response): array
    {
        $error = $response['ErrorCode'] ?? null;
        $id = $response['MessageID'] ?? null;
        if ($http === 200 && $error === 0 && is_string($id) && preg_match('/^[a-z0-9_-]{1,64}$/iD', $id)) {
            return ['accepted', null, $id, null];
        }
        $code = match (true) {
            $http === 401 || $error === 10 => 'AUTH_FAILED',
            $http === 429 => 'PROVIDER_RATE_LIMITED',
            $http >= 500 || $error === 100 => 'TRANSPORT_UNAVAILABLE',
            $error === 406 => 'RECIPIENT_SUPPRESSED',
            $http === 200 && (!is_int($error) || $error === 0) => 'SEND_UNKNOWN',
            default => 'SEND_FAILED',
        };
        $message = $response['Message'] ?? null;
        $detail = "Postmark HTTP $http" . (is_int($error) ? ", ErrorCode $error" : '') . (is_string($message) ? ": $message" : '');
        return [$code === 'SEND_UNKNOWN' ? 'unknown' : 'failed', $code, null, $detail];
    }
}
