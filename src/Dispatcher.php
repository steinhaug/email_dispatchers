<?php
namespace Steinhaug\EmailRoutesHq;

use Closure;
use Throwable;

final class Dispatcher
{
    public function __construct(
        private MailLog $log,
        private array $config,
        private ?Closure $deliver = null,
    ) {}

    private static function configured(array $config, array $fields): bool
    {
        foreach ($fields as $field) {
            if (!is_scalar($config[$field] ?? null) || trim((string)$config[$field]) === '') {
                return false;
            }
        }
        return true;
    }

    public static function route(string $function, array $config): ?string
    {
        if (!in_array($function, ['dispatch', 'transactional', 'broadcast'], true)) {
            return null;
        }
        if (($config['env'] ?? 'production') === 'dev') {
            return 'eml';
        }
        if (($config['env'] ?? 'production') !== 'production') {
            return null;
        }
        $smtp = self::configured($config['smtp'] ?? [], ['host', 'port', 'encryption', 'username', 'password']);
        $pm = $config['postmark'] ?? [];
        if ($function === 'dispatch' || !self::configured($pm, ['server_token'])) {
            return $smtp ? 'smtp' : null;
        }
        if ($function === 'broadcast') {
            return self::configured($pm, ['stream_broadcast'])
                && !in_array($pm['stream_broadcast'], [$pm['stream_transactional'] ?? null, $pm['stream_internal'] ?? null], true)
                ? 'postmark' : null;
        }
        return self::configured($pm, ['stream_transactional']) ? 'postmark' : null;
    }

    private static function address($value): array
    {
        if (is_string($value)) {
            return [$value, ''];
        }
        if (is_array($value) && array_is_list($value) && count($value) <= 2
            && is_string($value[0] ?? null) && is_string($value[1] ?? '')
            && !filter_var($value[1] ?? '', FILTER_VALIDATE_EMAIL)) {
            return [$value[0], $value[1] ?? ''];
        }
        return ['', ''];
    }

    public function send($function, $from, $to, $subject, $body, $is_html = true, $attachments = [], $altBody = null, $headers = [], $opt = []): MailResult
    {
        $id = $transport = null;
        try {
            $config = $this->config;
            // Postmark only accepts verified Sender Signatures, so each stream may have its own default sender.
            $pm = $config['postmark'] ?? [];
            $sender = self::route($function, $config) !== 'postmark' ? null
                : ($function === 'broadcast' ? $pm['stream_broadcast_sender'] ?? null : $pm['stream_transactional_sender'] ?? null);
            [$from, $from_name] = self::address($from ?? [$sender ?: ($config['from_email'] ?? ''), $config['from_name'] ?? '']);
            [$to, $to_name] = self::address($to);
            $reply_to = $opt['reply_to'] ?? null;
            $attachments = $opt['attachments'] ?? $attachments;
            $headers = $opt['headers'] ?? $headers;
            $code = null;
            if (!filter_var($to, FILTER_VALIDATE_EMAIL) || strlen($to) > 254
                || ($reply_to !== null && (!is_string($reply_to) || !filter_var($reply_to, FILTER_VALIDATE_EMAIL)))
                || !is_string($subject) || preg_match('/[\r\n\x00]/', $subject.$from.$from_name.$to.$to_name.$reply_to)) {
                $code = 'INVALID_RECIPIENT';
            } else {
                $transport = self::route($function, $config);
                if (!$transport || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
                    $code = 'CONFIG_MISSING';
                }
            }
            $opt += ['template' => $function];
            $meta = [];
            foreach (['template' => 64, 'ref_type' => 32, 'ref_id' => 64] as $key => $limit) {
                $value = $opt[$key] ?? null;
                if ($key === 'ref_id' && is_int($value)) {
                    $value = (string)$value;
                }
                if ($value !== null && (!is_string($value) || strlen($value) > $limit || preg_match('/[[:cntrl:]]/', $value))) {
                    $code ??= 'INTERNAL_ERROR';
                    $value = null;
                }
                $meta[$key] = $value;
            }
            if (trim($meta['template'] ?? '') === '' || ($meta['ref_type'] === null) !== ($meta['ref_id'] === null)
                || $meta['ref_type'] === '' || $meta['ref_id'] === ''
                || (isset($opt['dedupe_key']) && (!is_string($opt['dedupe_key']) || trim($opt['dedupe_key']) === ''))) {
                $code ??= 'INTERNAL_ERROR';
            }
            $meta['template'] ??= '';
            $category = $opt['category'] ?? 'transactional';
            if ($category !== 'transactional' && !($category === 'internal' && $function === 'transactional')) {
                $code ??= 'INTERNAL_ERROR';
                $category = 'transactional';
            }
            $stream = null;
            if ($function === 'broadcast') {
                $category = 'broadcast';
            }
            if ($transport === 'postmark') {
                $pm = $config['postmark'];
                $stream = match (true) {
                    $function === 'broadcast' => $pm['stream_broadcast'],
                    $category === 'internal' => ($pm['stream_internal'] ?? null) ?: $pm['stream_transactional'],
                    default => $pm['stream_transactional'],
                };
                if (!is_string($stream) || trim($stream) === '' || strlen($stream) > 64) {
                    $code ??= 'CONFIG_MISSING';
                    $stream = null;
                }
            }
            $recipient_hash = hash('sha256', strtolower(trim($to)));
            // Without a business ref, only identical content counts as a duplicate; ref-bound keys stay content-free.
            $dedupe_key = hash('sha256', serialize(match (true) {
                isset($opt['dedupe_key']) => ['custom', $opt['dedupe_key']],
                $meta['ref_type'] === null => [$meta, $recipient_hash, hash('sha256', serialize([$subject, $body]))],
                default => [$meta, $recipient_hash],
            }));
            $origin = PHP_SAPI === 'cli' ? 'cli' : 'web';
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $origin_ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
            $user_triggered = ($opt['user_triggered'] ?? false) === true;
            if ($user_triggered && $origin_ip === null) {
                $code ??= 'INTERNAL_ERROR';
            }
            $row = $meta + compact('function','category','stream','recipient_hash','dedupe_key','origin','origin_ip','user_triggered') + [
                'transport' => $transport ?? 'none',
                'origin_script' => $origin === 'cli' ? basename($_SERVER['SCRIPT_FILENAME'] ?? '') : null,
                'recipient' => filter_var($to, FILTER_VALIDATE_EMAIL) && strlen($to) <= 254 ? $to : null,
                'resend_of' => $opt['resend_of'] ?? null,
                'config_hash' => hash('sha256', serialize(array_intersect_key($config, array_flip(['env','from_email','from_name','smtp','postmark'])))),
            ];
            [$id, $code] = $this->log->reserve($row, $config['limits'] ?? [], $code, ($opt['force_resend'] ?? false) === true);
            if ($code !== null) {
                return new MailResult('blocked', $code, $id, $transport);
            }
            $message = compact('from','from_name','to','to_name','subject','body','is_html','attachments','altBody','headers','reply_to');
            $start = hrtime(true);
            try {
                [$status,$code,$provider,$detail] = ($this->deliver ?? Transport::send(...))($transport, $config, $message, $stream);
            } catch (Throwable) {
                [$status,$code,$provider,$detail] = ['unknown','SEND_UNKNOWN',null,null];
            }
            $this->log->finish($id, $status, $code, $provider, $detail, (int)((hrtime(true)-$start)/1e6));
            return new MailResult($status, $code, $id, $transport, $provider, $detail);
        } catch (Throwable) {
            return $id === null ? new MailResult('failed', 'INTERNAL_ERROR')
                : new MailResult('unknown', 'SEND_UNKNOWN', $id, $transport);
        }
    }
}
