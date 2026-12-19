<?php

namespace Steinhaug\EmailRoutesHq;

use mysqli;
use mysqli_stmt;
use RuntimeException;
use Throwable;

final class MailLog
{
    public function __construct(private mysqli $db, private string $prefix = 'mail_')
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,40}$/D', $prefix)) {
            throw new \InvalidArgumentException('table_prefix may only contain A-Z, 0-9 and _');
        }
    }

    /** Rewrites the default mail_* table names in $sql to the configured prefix. */
    public static function tables(string $sql, string $prefix): string
    {
        return $prefix === 'mail_' ? $sql : preg_replace('/\bmail_(log|state|alert|receipt)\b/', $prefix.'${1}', $sql);
    }

    /** Creates the tables from schema.sql. Safe to repeat: every statement is IF NOT EXISTS / upsert. */
    public function install(): void
    {
        $sql = file_get_contents(dirname(__DIR__).'/schema.sql');
        if ($sql === false || !$this->db->multi_query(self::tables($sql, $this->prefix))) {
            throw new RuntimeException('Could not install mail schema');
        }
        while ($this->db->more_results()) {
            if (!$this->db->next_result()) {
                throw new RuntimeException('Could not install mail schema');
            }
        }
    }

    /** Installs the schema unless it already exists; costs one cheap query once installed. */
    public function ensureSchema(): void
    {
        // mail_receipt is created last, so finding it means the whole schema is in place.
        // SHOW TABLES never errors, so wrappers that throw their own exceptions (Mysqli2) or log every SQL error stay quiet.
        $table = addcslashes($this->prefix, '_').'receipt';
        $stmt = $this->db->prepare("SHOW TABLES LIKE '$table'");
        if ($stmt && $stmt->execute() && $stmt->get_result()->num_rows) {
            return;
        }
        $this->install();
    }

    private function execute(string $sql, array $params = []): mysqli_stmt
    {
        $stmt = $this->db->prepare(self::tables($sql, $this->prefix));
        if (!$stmt || !$stmt->execute($params)) {
            throw new RuntimeException('Mail database statement failed.');
        }
        return $stmt;
    }

    private function first(string $sql, array $params = []): ?array
    {
        $result = $this->execute($sql, $params)->get_result();
        if (!$result) {
            throw new RuntimeException('Mail database result unavailable.');
        }
        return $result->fetch_assoc();
    }

    private function begin(): void
    {
        // SET TRANSACTION (without SESSION) fails inside an existing transaction.
        if (!$this->first('SELECT @@session.autocommit AS enabled')['enabled']
            || !$this->db->real_query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')
            || !$this->db->begin_transaction()) {
            throw new RuntimeException('Mail requires an idle autocommit connection.');
        }
    }

    private function state(): array
    {
        return $this->first('SELECT halted_at,resumed_after_id FROM mail_state WHERE id=1 FOR UPDATE')
            ?? throw new RuntimeException('Mail state missing.');
    }

    private function commit(): void
    {
        if (!$this->db->commit()) {
            throw new RuntimeException('Mail database commit failed.');
        }
    }

    private function atLimit(string $conditions, array $params, int $max): bool
    {
        // Stop after the threshold instead of counting all matching rows.
        $offset = $max - 1;
        return $this->first("SELECT id FROM mail_log WHERE attempted=1 AND $conditions LIMIT $offset,1", $params) !== null;
    }

    public function reserve(array $row, array $limits, ?string $blocked, bool $force): array
    {
        $defaults = ['dedupe_minutes'=>5, 'recipient_hour'=>20, 'ip_hour'=>5, 'installation_hour'=>300, 'installation_day'=>2000];
        $defaults += ['broadcast_hour'=>300, 'broadcast_day'=>2000];
        $limits += $defaults;
        foreach ($defaults as $key => $_) {
            $limits[$key] = filter_var($limits[$key], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if ($limits[$key] === false) {
                $blocked ??= 'INTERNAL_ERROR';
                break;
            }
        }
        $this->begin();
        try {
            $state = $this->state();
            $parent = null;
            if ($blocked === null) {
                [$blocked, $parent] = $this->check($row, $limits, $state, $force);
            }
            $stmt = $this->execute(
                'INSERT INTO mail_log (`function`,category,transport,stream,template,ref_type,ref_id,recipient,
                    recipient_hash,dedupe_key,origin,origin_ip,origin_script,user_triggered,status,error_code,resend_of,config_hash)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,INET6_ATON(?),?,?,?,?,?,?)',
                [$row['function'], $row['category'], $row['transport'] ?? 'none', $row['stream'], $row['template'],
                 $row['ref_type'], $row['ref_id'], $row['recipient'], $row['recipient_hash'], $row['dedupe_key'],
                 $row['origin'], $row['origin_ip'], $row['origin_script'], (int)$row['user_triggered'],
                 $blocked === null ? 'pending' : 'blocked', $blocked, $parent, $row['config_hash']]
            );
            $id = (int)$stmt->insert_id;
            if ($blocked === 'CONFIG_MISSING') {
                $this->alert($id, $row['function'], $blocked, $row['config_hash']);
            }
            $this->commit();
            return [$id, $blocked];
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function check(array $r, array $limits, array $state, bool $force): array
    {
        if ($state['halted_at'] !== null) {
            return ['MAIL_HALTED', null];
        }
        $broadcast = $r['function'] === 'broadcast';
        $scope = $broadcast ? "`function`='broadcast'" : "`function`<>'broadcast'";
        $quota = $broadcast ? 'broadcast' : 'installation';
        foreach (['hour'=>'1 HOUR', 'day'=>'1 DAY'] as $unit => $window) {
            if ($this->atLimit("$scope AND created_at >= NOW(3) - INTERVAL $window AND id > ?", [$broadcast ? 0 : $state['resumed_after_id']], $limits[$quota.'_'.$unit])) {
                if ($broadcast) {
                    return ['RATE_LIMITED', null];
                }
                $this->execute('UPDATE mail_state SET halted_at=NOW(3) WHERE id=1');
                return ['MAIL_HALTED', null];
            }
        }
        $parent = null;
        if ($force) {
            $sql = 'SELECT id FROM mail_log WHERE dedupe_key=? AND recipient_hash=? AND attempted=1';
            $params = [$r['dedupe_key'], $r['recipient_hash']];
            if (isset($r['resend_of'])) {
                $sql .= ' AND id=?';
                $params[] = $r['resend_of'];
            }
            $parent = $this->first($sql.' ORDER BY id DESC LIMIT 1', $params)['id'] ?? null;
            if ($parent === null && $r['ref_type'] !== null && $r['ref_id'] !== null) {
                $receipt = $this->first('SELECT last_log_id FROM mail_receipt WHERE dedupe_key=? AND recipient_hash=?',
                                        [$r['dedupe_key'], $r['recipient_hash']]);
                if ($receipt && (!isset($r['resend_of']) || (string)$receipt['last_log_id'] === (string)$r['resend_of'])) {
                    $parent = $receipt['last_log_id'];
                }
            }
            if ($parent === null) {
                return ['INTERNAL_ERROR', null];
            }
        } else {
            $sql = "SELECT id FROM mail_log WHERE dedupe_key=? AND status IN ('pending','accepted','unknown','stored')";
            $params = [$r['dedupe_key']];
            if ($r['ref_type'] === null || $r['ref_id'] === null) {
                $sql .= ' AND created_at >= NOW(3) - INTERVAL ? MINUTE';
                $params[] = $limits['dedupe_minutes'];
            } elseif ($this->first('SELECT last_log_id FROM mail_receipt WHERE dedupe_key=?', $params)) {
                return ['DUPLICATE', null];
            }
            if ($this->first($sql.' LIMIT 1', $params) !== null) {
                return ['DUPLICATE', null];
            }
        }
        $hour = 'created_at >= NOW(3) - INTERVAL 1 HOUR';
        if ($this->atLimit("$scope AND recipient_hash=? AND $hour", [$r['recipient_hash']], $limits['recipient_hour'])) {
            return ['RATE_LIMITED', $parent];
        }
        if ($r['user_triggered'] && ($r['origin_ip'] === null
            || $this->atLimit("origin_ip=INET6_ATON(?) AND user_triggered=1 AND $hour", [$r['origin_ip']], $limits['ip_hour']))) {
            return ['RATE_LIMITED', $parent];
        }
        return [null, $parent];
    }

    private function alert(int $id, string $function, string $code, string $hash): void
    {
        $this->execute('INSERT INTO mail_alert (`function`,error_code,last_log_id,config_hash) VALUES (?,?,?,?)
                        ON DUPLICATE KEY UPDATE config_hash=IF(last_log_id<?,?,config_hash),last_log_id=GREATEST(last_log_id,?)',
                       [$function, $code, $id, $hash, $id, $hash, $id]);
    }

    public function finish(int $id, string $status, ?string $code, ?string $providerId, ?string $detail, int $ms): void
    {
        $this->begin();
        try {
            $this->state();
            $record = $this->first('SELECT `function`,config_hash FROM mail_log WHERE id=?', [$id]);
            $stmt = $this->execute(
                "UPDATE mail_log SET status=?,error_code=?,provider_message_id=?,error_detail=?,duration_ms=?
                 WHERE id=? AND (status='pending' OR (status='unknown' AND error_code='SEND_UNKNOWN'))",
                [$status, $code, $providerId, $detail, $ms, $id]
            );
            if (!$record || $stmt->affected_rows !== 1) {
                throw new RuntimeException('Mail log finalization failed.');
            }
            $args = [$record['function'], $id, $record['config_hash']];
            if ($status === 'accepted' || $status === 'stored') {
                $this->execute('INSERT INTO mail_receipt (dedupe_key,recipient_hash,last_log_id)
                    SELECT dedupe_key,recipient_hash,id FROM mail_log WHERE id=? AND ref_type IS NOT NULL AND ref_id IS NOT NULL
                    ON DUPLICATE KEY UPDATE recipient_hash=IF(last_log_id<?,VALUES(recipient_hash),mail_receipt.recipient_hash),
                        last_log_id=GREATEST(last_log_id,?)', [$id,$id,$id]);
            }
            if ($status === 'accepted') {
                $this->execute('DELETE FROM mail_alert WHERE `function`=? AND last_log_id<? AND config_hash<>?', $args);
            } elseif ($code === 'AUTH_FAILED' && !$this->first(
                "SELECT id FROM mail_log WHERE `function`=? AND id>? AND config_hash<>? AND status='accepted' LIMIT 1", $args
            )) {
                $this->alert($id, $record['function'], $code, $record['config_hash']);
            }
            $this->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }
}
