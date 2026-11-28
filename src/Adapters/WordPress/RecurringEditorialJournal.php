<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use InvalidArgumentException;
use Throwable;

/**
 * Append-only local write-ahead journal. No route or migration is registered.
 * A reservation is never resumed after a crash. A started phase without its
 * verified receipt is evidence requiring reconciliation, not permission to retry.
 */
final class RecurringEditorialJournal
{
    private const PHASES=['create_draft','upload_image','apply_alt','assign_featured','publish','public_readback'];
    private const HASH_FIELDS=['post_fingerprint','attachment_fingerprint'];
    private const ID_FIELDS=['post_id','attachment_id','attachment_parent_id','featured_image_id','candidate_post_id','candidate_attachment_id'];
    private const BOOL_FIELDS=['verified','alt_verified','canonical_exact','indexable','schema_present','description_present','featured_image_present'];

    public function __construct(private readonly object $db,private readonly string $table)
    {
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$table)) { throw new InvalidArgumentException('Invalid journal table.'); }
    }

    public function schema(): string
    {
        return "CREATE TABLE {$this->table} (
            reservation_id bigint unsigned NOT NULL,
            sequence_no tinyint unsigned NOT NULL,
            event_json text NOT NULL,
            PRIMARY KEY (reservation_id, sequence_no)
        ) ENGINE=InnoDB";
    }

    /** @return ?array<int,array> null is unavailable or corrupt, not empty. */
    public function read(int $id): ?array
    {
        if ($id<1) { return null; }
        try {
            $sql=$this->db->prepare("SELECT sequence_no,event_json FROM {$this->table} WHERE reservation_id = %d ORDER BY sequence_no ASC LIMIT 13",$id);
            $rows=$this->db->get_results($sql,'ARRAY_A');
            if (!is_array($rows) || ($this->db->last_error??'')!=='' || count($rows)>12) { return null; }
            $events=[];
            foreach ($rows as $i=>$row) {
                if ((string)($row['sequence_no']??'')!==(string)($i+1)) { return null; }
                $e=json_decode((string)($row['event_json']??''),true,8,JSON_THROW_ON_ERROR);
                $phase=self::PHASES[intdiv($i,2)];
                $kind=$i%2===0?'begin':'finish';
                if (!is_array($e) || ($e['phase']??null)!==$phase || ($e['kind']??null)!==$kind
                    || !is_int($e['epoch']??null) || $e['epoch']<1) { return null; }
                if ($kind==='begin') {
                    if (count($e)!==3 || ($i>0 && ($events[$i-1]['receipt']['verified']??null)!==true)) { return null; }
                } else {
                    if (count($e)!==4 || !is_array($e['receipt']??null) || !$this->validReceipt($phase,$e['receipt'])) { return null; }
                }
                $events[]=$e;
            }
            return $events;
        } catch (Throwable) { return null; }
    }

    public function begin(int $id,string $phase): bool
    {
        $index=array_search($phase,self::PHASES,true);
        if ($index===false) { return false; }
        $events=$this->read($id);
        $seq=$index*2+1;
        if ($events===null || count($events)!==$seq-1
            || ($index>0 && ($events[$seq-2]['receipt']['verified']??null)!==true)) { return false; }
        return $this->append($id,$seq,['phase'=>$phase,'kind'=>'begin','epoch'=>time()]);
    }

    public function finish(int $id,string $phase,array $receipt): bool
    {
        $index=array_search($phase,self::PHASES,true);
        if ($index===false || !$this->validReceipt($phase,$receipt)) { return false; }
        $events=$this->read($id);
        $seq=$index*2+2;
        if ($events===null || count($events)!==$seq-1) { return false; }
        return $this->append($id,$seq,['phase'=>$phase,'kind'=>'finish','epoch'=>time(),'receipt'=>$receipt]);
    }

    private function append(int $id,int $seq,array $event): bool
    {
        try {
            $json=json_encode($event,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            if (strlen($json)>4096) { return false; }
            // Unique primary key arbitrates concurrent calls. No upsert.
            if ($this->db->insert($this->table,['reservation_id'=>$id,'sequence_no'=>$seq,'event_json'=>$json],['%d','%d','%s'])!==1) { return false; }
            $events=$this->read($id);
            return $events!==null && ($events[$seq-1]??null)===$event;
        } catch (Throwable) { return false; }
    }

    private function validReceipt(string $phase,array $r): bool
    {
        if (!is_bool($r['verified']??null) || !is_string($r['status']??null)) { return false; }
        $public=$phase==='public_readback';
        if ($r['verified'] ? $r['status']!=='verified' : !in_array($r['status'],$public?['public_verification_incomplete']:['not_executed','requires_reconciliation'],true)) { return false; }
        $allowed=$public
            ? ['verified','status','http_status','canonical_exact','indexable','schema_present','description_present','featured_image_present']
            : ($r['verified'] ? array_merge(['verified','status','plan_id','post_type','post_status'],self::ID_FIELDS,self::HASH_FIELDS,['mime','alt_verified'])
                : ['verified','status','candidate_post_id','candidate_attachment_id']);
        if (array_diff(array_keys($r),$allowed)) { return false; }
        foreach ($r as $key=>$value) {
            if (in_array($key,self::ID_FIELDS,true) && (!is_int($value)||$value<1)) { return false; }
            if (in_array($key,self::HASH_FIELDS,true) && (!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))) { return false; }
            if (in_array($key,self::BOOL_FIELDS,true) && !is_bool($value)) { return false; }
        }
        if ($public) {
            foreach (['canonical_exact','indexable','schema_present','description_present','featured_image_present'] as $key) {
                if (!is_bool($r[$key]??null) || ($r['verified'] && !$r[$key])) { return false; }
            }
            if (!array_key_exists('http_status',$r) || ($r['http_status']!==null && (!is_int($r['http_status'])||$r['http_status']<100||$r['http_status']>599))) { return false; }
            return !$r['verified'] || $r['http_status']===200;
        }
        if (!$r['verified']) { return true; }
        if (!is_string($r['plan_id']??null)||!preg_match('/^sm-plan-[a-f0-9]{24}$/D',$r['plan_id'])
            || ($r['post_type']??null)!=='post'||($r['post_status']??null)!==($phase==='publish'?'publish':'draft')
            || !isset($r['post_id'],$r['post_fingerprint'])) { return false; }
        if ($phase!=='create_draft' && (!isset($r['attachment_id'],$r['attachment_fingerprint'])||$r['attachment_id']===$r['post_id']
            ||($r['attachment_parent_id']??null)!==$r['post_id']||($r['mime']??null)!=='image/webp')) { return false; }
        if (in_array($phase,['apply_alt','assign_featured','publish'],true) && ($r['alt_verified']??null)!==true) { return false; }
        if (in_array($phase,['assign_featured','publish'],true) && ($r['featured_image_id']??null)!==$r['attachment_id']) { return false; }
        return true;
    }
}
