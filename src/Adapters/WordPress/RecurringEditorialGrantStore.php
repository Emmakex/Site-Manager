<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use InvalidArgumentException;
use Throwable;

/**
 * Local, uncached grant state. No REST route or automatic installation.
 * The trusted administrator adapter must derive the site key locally and
 * authorize lifecycle changes; this store is not an authorization boundary.
 */
final class RecurringEditorialGrantStore
{
    public function __construct(private readonly object $db, private readonly string $table)
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $table)) {
            throw new InvalidArgumentException('Invalid local grant table name.');
        }
    }

    public function schema(): string
    {
        return "CREATE TABLE {$this->table} (
            site_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision bigint unsigned NOT NULL,
            grant_json text NOT NULL,
            PRIMARY KEY (site_key)
        ) ENGINE=InnoDB";
    }

    /** @return array{status:string,revision:int,grant:?array} */
    public function read(string $siteKey): array
    {
        $unavailable = ['status'=>'unavailable','revision'=>0,'grant'=>null];
        if (!preg_match('/^[a-f0-9]{64}$/D', $siteKey)) { return $unavailable; }
        try {
            $sql = $this->db->prepare("SELECT revision, grant_json FROM {$this->table} WHERE site_key = %s LIMIT 1", $siteKey);
            $row = $this->db->get_row($sql, 'ARRAY_A');
            if (($this->db->last_error ?? '') !== '') { return $unavailable; }
            if (null === $row) { return ['status'=>'missing','revision'=>0,'grant'=>null]; }
            if (!is_array($row) || !isset($row['revision'], $row['grant_json'])) { return $unavailable; }
            $revision = filter_var($row['revision'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $grant = json_decode((string)$row['grant_json'], true, 16, JSON_THROW_ON_ERROR);
            if ($revision === false || !is_array($grant) || ($grant['revision'] ?? null) !== $revision
                || !is_bool($grant['enabled'] ?? null)
                || ($grant['site_identity'] ?? null) !== $siteKey) {
                return $unavailable;
            }
            return ['status'=>'found','revision'=>$revision,'grant'=>$grant];
        } catch (Throwable) { return $unavailable; }
    }

    /**
     * Compare-and-swap. A stale browser screen cannot overwrite a revocation
     * or a newer grant. Never delete the row or reset its revision.
     * Failure/uncertain readback is not proof of no mutation.
     */
    public function replace(string $siteKey, int $expectedRevision, array $next): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $siteKey) || $expectedRevision < 0
            || $expectedRevision >= PHP_INT_MAX
            || ($next['site_identity'] ?? null) !== $siteKey
            || ($next['revision'] ?? null) !== $expectedRevision+1
            || !is_bool($next['enabled'] ?? null)) { return 'invalid_transition'; }
        try {
            $json = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($json)>8192) { return 'invalid_transition'; }
            $row = ['revision'=>$expectedRevision+1,'grant_json'=>$json];
            $changed = $expectedRevision === 0
                ? $this->db->insert($this->table, ['site_key'=>$siteKey]+$row, ['%s','%d','%s'])
                : $this->db->update($this->table, $row, ['site_key'=>$siteKey,'revision'=>$expectedRevision], ['%d','%s'], ['%s','%d']);
            if ($changed !== 1) { return 'conflict_or_uncertain'; }
            $actual = $this->read($siteKey);
            if ($actual['status'] !== 'found' || $actual['grant'] !== $next) {
                return 'conflict_or_uncertain';
            }
            return 'verified';
        } catch (Throwable) { return 'conflict_or_uncertain'; }
    }
}
