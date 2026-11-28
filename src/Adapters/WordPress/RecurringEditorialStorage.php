<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use InvalidArgumentException;
use Throwable;

/**
 * Version-one local storage installation. Never runs on ordinary plugin
 * activation or a remote request. No grant/scope is created here.
 * Existing incompatible tables are blocked, never dropped or repaired.
 */
final class RecurringEditorialStorage
{
    public const INSTALL_NONCE='site_manager_editorial_storage_install';
    private array $tables;

    public function __construct(private readonly object $db)
    {
        $prefix=$db->prefix??null;
        if (!is_string($prefix)||!preg_match('/^[a-zA-Z0-9_]{1,39}$/D',$prefix)) {
            throw new InvalidArgumentException('Unsupported local WordPress table prefix.');
        }
        $this->tables=[
            'grants'=>$prefix.'sm_editorial_grants',
            'reservations'=>$prefix.'sm_editorial_reservations',
            'journal'=>$prefix.'sm_editorial_journal',
        ];
    }

    public function grants(): RecurringEditorialGrantStore { return new RecurringEditorialGrantStore($this->db,$this->tables['grants']); }
    public function reservations(): RecurringEditorialReservationStore { return new RecurringEditorialReservationStore($this->db,$this->tables['reservations']); }
    public function journal(): RecurringEditorialJournal { return new RecurringEditorialJournal($this->db,$this->tables['journal']); }

    /** @return array<string,string> */
    public function readiness(): array
    {
        $out=[];
        foreach ($this->tables as $kind=>$table) {
            try { $out[$kind]=$this->inspect($kind,$table); }
            catch (Throwable) { $out[$kind]='unavailable'; }
        }
        return $out;
    }

    public function ready(): bool
    {
        return $this->readiness()===['grants'=>'verified','reservations'=>'verified','journal'=>'verified'];
    }

    public function install(string $nonce,bool $confirmed): string
    {
        if (!$confirmed||!current_user_can('manage_options')||get_current_user_id()<1
            ||$nonce===''||!wp_verify_nonce($nonce,self::INSTALL_NONCE)) { return 'authorization_denied'; }
        try {
            $states=$this->readiness();
            foreach ($states as $state) {
                if (!in_array($state,['missing','verified'],true)) { return 'incompatible_or_unavailable'; }
            }
            $stores=['grants'=>$this->grants(),'reservations'=>$this->reservations(),'journal'=>$this->journal()];
            foreach ($stores as $kind=>$store) {
                if ($states[$kind]==='missing') {
                    // Names and DDL are fixed locally; never take SQL from callers.
                    $sql=preg_replace('/^CREATE TABLE /','CREATE TABLE IF NOT EXISTS ',$store->schema(),1);
                    if (!is_string($sql)||$this->db->query($sql)===false) { return 'installation_unverified'; }
                }
            }
            return $this->ready()?'verified':'installation_unverified';
        } catch (Throwable) { return 'installation_unverified'; }
    }

    private function inspect(string $kind,string $table): string
    {
        $status=$this->db->get_row($this->db->prepare('SHOW TABLE STATUS WHERE Name = %s',$table),'ARRAY_A');
        if (($this->db->last_error??'')!=='') { return 'unavailable'; }
        if ($status===null) { return 'missing'; }
        if (!is_array($status)||strcasecmp((string)($status['Engine']??''),'InnoDB')!==0) { return 'incompatible'; }

        $columns=$this->db->get_results("SHOW FULL COLUMNS FROM \`{$table}\`",'ARRAY_A');
        if (!is_array($columns)||($this->db->last_error??'')!=='') { return 'unavailable'; }
        $expected=match($kind) {
            'grants'=>['site_key'=>'char(64)','revision'=>'bigint unsigned','grant_json'=>'text'],
            'reservations'=>['id'=>'bigint unsigned','site_key'=>'char(64)','local_day'=>'date','run_key'=>'char(64)',
                'article_key'=>'char(64)','plan_digest'=>'char(64)','grant_key'=>'char(64)','grant_revision'=>'bigint unsigned','created_epoch'=>'bigint unsigned'],
            'journal'=>['reservation_id'=>'bigint unsigned','sequence_no'=>'tinyint unsigned','event_json'=>'text'],
        };
        $actual=[];
        foreach ($columns as $c) {
            $field=$c['Field']??null;
            if (!is_string($field)||isset($actual[$field])||($c['Null']??null)!=='NO') { return 'incompatible'; }
            $type=preg_replace('/^(bigint|tinyint)\(\d+\)/','$1',strtolower((string)($c['Type']??'')));
            if ($type==='char(64)'&&($c['Collation']??null)!=='ascii_bin') { return 'incompatible'; }
            $extra=strtolower((string)($c['Extra']??''));
            if ($extra!==($kind==='reservations'&&$field==='id'?'auto_increment':'')) { return 'incompatible'; }
            $actual[$field]=$type;
        }
        if ($actual!==$expected) { return 'incompatible'; }

        $indexes=$this->db->get_results("SHOW INDEX FROM \`{$table}\`",'ARRAY_A');
        if (!is_array($indexes)||($this->db->last_error??'')!=='') { return 'unavailable'; }
        $keys=[];
        foreach ($indexes as $idx) {
            $name=$idx['Key_name']??null;
            $seq=(int)($idx['Seq_in_index']??0);
            $field=$idx['Column_name']??null;
            if (!is_string($name)||$seq<1||!is_string($field)||isset($keys[$name][$seq])
                ||(string)($idx['Non_unique']??'')!=='0'||($idx['Sub_part']??null)!==null
                ||strtoupper((string)($idx['Index_type']??''))!=='BTREE'
                ||strtoupper((string)($idx['Visible']??'YES'))==='NO'
                ||strtoupper((string)($idx['Ignored']??'NO'))==='YES') { return 'incompatible'; }
            $keys[$name][$seq]=$field;
        }
        foreach ($keys as &$key) { ksort($key); $key=array_values($key); }
        unset($key);
        $required=match($kind) {
            'grants'=>['PRIMARY'=>['site_key']],
            'reservations'=>['PRIMARY'=>['id'],'site_day'=>['site_key','local_day'],'site_run'=>['site_key','run_key'],'site_article'=>['site_key','article_key']],
            'journal'=>['PRIMARY'=>['reservation_id','sequence_no']],
        };
        ksort($keys);ksort($required);
        return $keys===$required?'verified':'incompatible';
    }
}
