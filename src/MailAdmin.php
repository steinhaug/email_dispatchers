<?php

namespace Steinhaug\EmailRoutesHq;

use mysqli;
use RuntimeException;

/** Call from an authenticated installation administrator's controller. */
final class MailAdmin
{
    private const STALE = "status = 'pending' AND created_at < CURRENT_TIMESTAMP(3) - INTERVAL 10 MINUTE";
    private const ADMIN_TEXT = [
        'CONFIG_MISSING' => 'E-post er ikke satt opp. Kontroller transportinnstillingene.',
        'AUTH_FAILED' => 'Innloggingen til e-posttjenesten ble avvist. Kontroller brukernavn, passord eller API-nøkkel.',
        'MAIL_HALTED' => 'Utsendelse er stoppet på grunn av uvanlig høyt volum. Kontroller historikken før du aktiverer igjen.',
        'SEND_UNKNOWN' => 'Vi fikk ikke bekreftet om e-posten ble sendt. Sjekk med mottaker før du sender på nytt.',
        'BROADCAST_UNAVAILABLE' => 'Nyhetsbrev er ikke tilgjengelig.',
        'NOT_SUBSCRIBED' => 'Aktivt nyhetsbrevabonnement er ikke bekreftet.',
        'TRANSPORT_UNAVAILABLE' => 'E-posttjenesten kunne ikke nås.',
        'SEND_FAILED' => 'E-posttjenesten avviste meldingen.',
        'PROVIDER_RATE_LIMITED' => 'E-posttjenesten har begrenset utsendelsen.',
        'INVALID_RECIPIENT' => 'Adressen eller et meldingsfelt er ugyldig.',
        'RECIPIENT_SUPPRESSED' => 'Mottakeradressen er sperret etter tidligere avvisning eller avmelding.',
        'RATE_LIMITED' => 'For mange sendeforsøk innenfor tidsgrensen.',
        'DUPLICATE' => 'Meldingen er allerede registrert.',
        'INTERNAL_ERROR' => 'Det oppstod en intern feil i e-postmodulen.',
    ];

    public function __construct(private mysqli $db, private string $prefix = 'mail_')
    {
        new MailLog($db, $prefix); // validates the prefix
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare(MailLog::tables($sql, $this->prefix));
        if (!$stmt || !$stmt->execute($params) || !($result = $stmt->get_result())) {
            throw new RuntimeException('Kunne ikke hente e-posthistorikk.');
        }
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    public static function reason(?string $code): string
    {
        return self::ADMIN_TEXT[$code ?? ''] ?? '';
    }

    public static function userMessage(string $context, ?string $code): string
    {
        if (in_array($context, ['gdpr', 'forgot_password'], true)) {
            return 'Hvis adressen er registrert, får du en e-post med lenke.';
        }
        if ($context === 'checkout' && $code !== null && $code !== 'DUPLICATE') {
            return 'Bestillingen er registrert. Vi kunne dessverre ikke sende ordrebekreftelsen på e-post.';
        }
        return $code === 'RATE_LIMITED' ? 'For mange forsøk. Prøv igjen senere.' : '';
    }

    /** Newest first. Pass the last id as before_id for the next page. */
    public function history(array $filter = []): array
    {
        $where = [];
        $params = [];
        foreach (['template', 'ref_type', 'ref_id', 'id'] as $field) {
            if (isset($filter[$field]) && is_scalar($filter[$field]) && $filter[$field] !== '') {
                $where[] = "$field = ?";
                $params[] = $filter[$field];
            }
        }
        $stale = self::STALE;
        if (($filter['view'] ?? '') === 'issues') {
            $where[] = "((updated_at >= NOW(3) - INTERVAL 1 DAY AND
                (status IN ('failed','unknown') OR (status='blocked' AND error_code NOT IN ('DUPLICATE','NOT_SUBSCRIBED'))))
                OR ($stale AND created_at >= NOW(3) - INTERVAL 1450 MINUTE))";
        }
        if (in_array($filter['transport'] ?? '', ['postmark','smtp','eml','none'], true)) {
            $where[] = 'transport = ?';
            $params[] = $filter['transport'];
        }
        if (in_array($filter['function'] ?? '', ['transactional', 'broadcast', 'dispatch'], true)) {
            $where[] = '`function` = ?';
            $params[] = $filter['function'];
        }
        $code = $filter['error_code'] ?? '';
        if (is_string($code) && isset(self::ADMIN_TEXT[$code])) {
            $where[] = $code === 'SEND_UNKNOWN' ? "(error_code = ? OR ($stale))" : 'error_code = ?';
            $params[] = $code;
        }
        $status = $filter['status'] ?? '';
        if (in_array($status, ['pending','accepted','failed','unknown','blocked','stored'], true)) {
            $where[] = match ($status) {
                'unknown' => "(status = 'unknown' OR ($stale))",
                'pending' => "status = 'pending' AND NOT ($stale)",
                default => 'status = ?',
            };
            if ($status !== 'unknown' && $status !== 'pending') {
                $params[] = $status;
            }
        }
        if (isset($filter['before_id']) && filter_var($filter['before_id'], FILTER_VALIDATE_INT)) {
            $where[] = 'id < ?';
            $params[] = $filter['before_id'];
        }
        $sql = "SELECT id, created_at, `function`, category, template, ref_type, ref_id, recipient,
                       IF($stale, 'unknown', status) AS status, IF($stale, 'SEND_UNKNOWN', error_code) AS error_code,
                       error_detail, transport, stream, origin, origin_script, INET6_NTOA(origin_ip) AS origin_ip,
                       provider_message_id, duration_ms, resend_of
                  FROM mail_log";
        return $this->rows($sql . ($where ? ' WHERE '.implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 50', $params);
    }

    public function alerts(): array
    {
        $alerts = $this->rows('SELECT error_code, `function`, last_log_id FROM mail_alert ORDER BY last_log_id DESC');
        if ($this->rows('SELECT 1 FROM mail_state WHERE id=1 AND halted_at IS NOT NULL')) {
            array_unshift($alerts, ['error_code' => 'MAIL_HALTED']);
        }
        // A stale reservation becomes unknown ten minutes after it was created.
        $stale = self::STALE;
        $hourly = $this->rows("SELECT error_code, COUNT(*) AS total FROM (
            SELECT error_code FROM mail_log WHERE updated_at >= CURRENT_TIMESTAMP(3) - INTERVAL 1 HOUR
                AND error_code IN ('TRANSPORT_UNAVAILABLE','SEND_FAILED','SEND_UNKNOWN','PROVIDER_RATE_LIMITED','RATE_LIMITED','INTERNAL_ERROR')
            UNION ALL
            SELECT 'SEND_UNKNOWN' FROM mail_log WHERE $stale AND created_at >= CURRENT_TIMESTAMP(3) - INTERVAL 70 MINUTE
        ) AS recent GROUP BY error_code HAVING error_code <> 'RATE_LIMITED' OR COUNT(*) > 10");
        return array_merge($alerts, $hourly);
    }

    /** Both callbacks return the MailResult from their dispatch operation. */
    public function handle(array $post, string $csrfToken, callable $sendTest, callable $resend): string
    {
        if ($csrfToken === '' || !is_string($post['mail_csrf'] ?? null) || !hash_equals($csrfToken, $post['mail_csrf'])) {
            throw new RuntimeException('Ugyldig skjemanøkkel.');
        }
        $action = $post['mail_action'] ?? '';
        if ($action === 'reactivate') {
            $updated = $this->db->real_query(MailLog::tables('UPDATE mail_state SET halted_at=NULL, resumed_at=CURRENT_TIMESTAMP(3),
                resumed_after_id=(SELECT COALESCE(MAX(id),0) FROM mail_log) WHERE id=1 AND halted_at IS NOT NULL', $this->prefix));
            if (!$updated) {
                throw new RuntimeException('Kunne ikke aktivere e-postutsendelse.');
            }
            return 'E-postutsendelse er aktiv.';
        }
        if ($action === 'resend') {
            $id = filter_var($post['mail_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $row = $id ? ($this->history(['id' => $id])[0] ?? null) : null;
            if (!$row || !$row['recipient'] || !in_array($row['status'], ['failed', 'unknown'], true)) {
                throw new RuntimeException('Denne meldingen kan ikke sendes på nytt.');
            }
            $result = $resend($row, ['force_resend' => true, 'resend_of' => $id]);
        } elseif ($action === 'test') {
            $result = $sendTest();
        } else {
            throw new RuntimeException('Ukjent e-posthandling.');
        }
        return $result->ok
            ? ($result->status === 'stored' ? 'Testmelding lagret lokalt. ' : 'Meldingen ble akseptert. ') . $result->ref
            : self::reason($result->code) . ' ' . $result->ref;
    }

    /** $canResend shows "Send på nytt"; enable it only when handle() gets a $resend that can rebuild the message. */
    public function render(array $config, array $filter, string $csrfToken = '', bool $canResend = false): void
    {
        $historyFilters = array_intersect_key($filter, array_flip(['function','template','ref_type','ref_id','status','error_code','id','transport','before_id']));
        $issues = ($filter['view'] ?? ($historyFilters ? 'all' : 'issues')) === 'issues';
        $filter['view'] = $issues ? 'issues' : 'all';
        $history = $this->history($filter);
        $alerts = $this->alerts();
        $transactional = Dispatcher::route('transactional', $config);
        $dispatch = Dispatcher::route('dispatch', $config);
        $broadcast = Dispatcher::route('broadcast', $config);
        require __DIR__.'/admin-view.php';
    }

    public function maintain(int $anonymizeDays = 90, int $deleteMonths = 24): array
    {
        if ($anonymizeDays < 1 || $deleteMonths < 1) {
            throw new \InvalidArgumentException('Retensjon må være et positivt antall dager og måneder.');
        }
        $counts = [];
        foreach ([
            // Provider error text can quote the recipient address, so it goes with the address.
            'anonymized' => "UPDATE mail_log SET recipient=NULL, origin_ip=NULL, error_detail=NULL, updated_at=updated_at
                WHERE created_at < CURRENT_TIMESTAMP(3) - INTERVAL $anonymizeDays DAY
                AND (recipient IS NOT NULL OR origin_ip IS NOT NULL OR error_detail IS NOT NULL)",
            'deleted' => "DELETE FROM mail_log WHERE created_at < CURRENT_TIMESTAMP(3) - INTERVAL $deleteMonths MONTH",
        ] as $key => $sql) {
            $counts[$key] = 0;
            do {
                if (!$this->db->real_query(MailLog::tables("$sql ORDER BY created_at LIMIT 1000", $this->prefix))) {
                    throw new RuntimeException('Kunne ikke fullføre vedlikehold av e-postloggen.');
                }
                $affected = $this->db->affected_rows;
                $counts[$key] += $affected;
            } while ($affected === 1000);
        }
        return $counts;
    }
}
