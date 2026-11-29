<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use InvalidArgumentException;
use Throwable;

/**
 * Local storage primitive for the recurring-editorial coordinator.
 * No route calls this class yet. A migration must create and verify the
 * unique keys before enabling it. One atomic INSERT arbitrates competing
 * workers; neither an option read/modify/write nor a transient is a lock.
 */
final class RecurringEditorialReservationStore
{
    private readonly string $table;

    public function __construct(private readonly object $db, string $table)
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $table)) {
            throw new InvalidArgumentException('Invalid local ledger table name.');
        }
        $this->table = $table;
    }

    /** Fixed internal schema; installation and migration are separate steps. */
    public function schema(): string
    {
        return "CREATE TABLE {$this->table} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            site_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            local_day date NOT NULL,
            run_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            article_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            plan_digest char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            grant_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            grant_revision bigint unsigned NOT NULL,
            created_epoch bigint unsigned NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY site_day (site_key, local_day),
            UNIQUE KEY site_run (site_key, run_key),
            UNIQUE KEY site_article (site_key, article_key)
        ) ENGINE=InnoDB";
    }

    /**
     * Trusted adapter inputs only; all keys are SHA-256 digests of canonical
     * identities. The site key is stable across grant/credential rotations.
     * A reservation is consumed even if a later phase fails. A duplicate
     * returns readback-only, NEVER authority to resume a prior mutation.
     *
     * @return array{status:string,reservation_id:?int}
     */
    public function lookup(string $siteKey,string $runKey): array
    {
        $unavailable=['status'=>'unavailable','record'=>null];
        if (!preg_match('/^[a-f0-9]{64}$/D',$siteKey)||!preg_match('/^[a-f0-9]{64}$/D',$runKey)) { return $unavailable; }
        try {
            $sql=$this->db->prepare("SELECT * FROM {$this->table} WHERE site_key = %s AND run_key = %s LIMIT 1",$siteKey,$runKey);
            $row=$this->db->get_row($sql,'ARRAY_A');
            if (($this->db->last_error??'')!=='') { return $unavailable; }
            if ($row===null) { return ['status'=>'missing','record'=>null]; }
            if (!is_array($row)||($row['site_key']??null)!==$siteKey||($row['run_key']??null)!==$runKey) { return $unavailable; }
            foreach (['article_key','plan_digest','grant_key'] as $k) {
                if (!is_string($row[$k]??null)||!preg_match('/^[a-f0-9]{64}$/D',$row[$k])) { return $unavailable; }
            }
            foreach (['id','grant_revision','created_epoch'] as $k) {
                $n=filter_var($row[$k]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if ($n===false) { return $unavailable; }
                $row[$k]=$n;
            }
            if (!is_string($row['local_day']??null)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$row['local_day'])) { return $unavailable; }
            return ['status'=>'found','record'=>$row];
        } catch (Throwable) { return $unavailable; }
    }

    public function reserve(array $record): array
    {
        $blocked = static fn(string $status): array => ['status'=>$status,'reservation_id'=>null];
        $keys = ['site_key','local_day','run_key','article_key','plan_digest','grant_key','grant_revision','created_epoch'];
        if (count($record) !== count($keys) || array_diff($keys, array_keys($record))) {
            return $blocked('invalid_reservation');
        }
        foreach (['site_key','run_key','article_key','plan_digest','grant_key'] as $key) {
            if (!is_string($record[$key]) || !preg_match('/^[a-f0-9]{64}$/D', $record[$key])) {
                return $blocked('invalid_reservation');
            }
        }
        if (!is_int($record['grant_revision']) || $record['grant_revision'] < 1
            || !is_int($record['created_epoch']) || $record['created_epoch'] < 1
            || !is_string($record['local_day'])
            || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $record['local_day'], $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return $blocked('invalid_reservation');
        }
        $ordered = array_intersect_key(array_flip($keys), $record);
        foreach ($keys as $key) { $ordered[$key] = $record[$key]; }

        try {
            // Fixed schema and formats. No caller-chosen table/SQL at the API boundary.
            $insert = $this->db->insert($this->table, $ordered, ['%s','%s','%s','%s','%s','%s','%d','%d']);
            $insertId = (int)($this->db->insert_id ?? 0);
            $sql = $this->db->prepare("SELECT * FROM {$this->table} WHERE site_key = %s AND run_key = %s LIMIT 1", $record['site_key'], $record['run_key']);
            $row = $this->db->get_row($sql, 'ARRAY_A');
            if (!is_array($row)) {
                return $blocked('reservation_denied_or_uncertain');
            }
            foreach ($keys as $key) {
                if (!array_key_exists($key, $row)) { return $blocked('reservation_denied_or_uncertain'); }
                // created_epoch belongs to the first successful reservation, not the replay.
                if ($key !== 'created_epoch' && (string)$row[$key] !== (string)$record[$key]) {
                    return $blocked('reservation_conflict');
                }
            }
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) { return $blocked('reservation_denied_or_uncertain'); }
            if ($insert === 1 && $insertId === $id && (int)$row['created_epoch'] === $record['created_epoch']) {
                return ['status'=>'reserved','reservation_id'=>$id];
            }
            return ['status'=>'readback_only','reservation_id'=>$id];
        } catch (Throwable) {
            return $blocked('reservation_denied_or_uncertain');
        }
    }
}
