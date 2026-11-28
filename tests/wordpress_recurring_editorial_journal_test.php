<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use SiteManager\Adapters\WordPress\RecurringEditorialJournal;

$assert=static function(bool $ok,string $label): void { if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); } };
$db=new class {
    public array $rows=[];
    public string $last_error='';
    public bool $failRead=false;
    public bool $failInsert=false;
    public bool $failReadAfterInsert=false;
    public function prepare(string $sql,int $id): int { return $id; }
    public function get_results(int $id,string $format): ?array {
        $this->last_error=$this->failRead?'unavailable':'';
        if ($this->failRead) { return null; }
        $rows=$this->rows[$id]??[]; ksort($rows); return array_values($rows);
    }
    public function insert(string $table,array $row,array $formats): int|false {
        $id=$row['reservation_id'];$seq=$row['sequence_no'];
        if ($this->failInsert || isset($this->rows[$id][$seq])) { return false; }
        $this->rows[$id][$seq]=$row;
        if ($this->failReadAfterInsert) { $this->failRead=true; }
        return 1;
    }
};
$j=new RecurringEditorialJournal($db,'wp_sm_editorial_journal');
$phases=['create_draft','upload_image','apply_alt','assign_featured','publish','public_readback'];
$receipt=static function(string $p):array {
    if ($p==='public_readback') { return ['verified'=>true,'status'=>'verified','http_status'=>200,'canonical_exact'=>true,'indexable'=>true,'schema_present'=>true,'description_present'=>true,'featured_image_present'=>true]; }
    $r=['verified'=>true,'status'=>'verified','plan_id'=>'sm-plan-'.substr(hash('sha256',$p),0,24),'post_id'=>42,'post_type'=>'post','post_status'=>$p==='publish'?'publish':'draft','post_fingerprint'=>str_repeat('a',64)];
    if ($p!=='create_draft') { $r+=['attachment_id'=>43,'attachment_parent_id'=>42,'attachment_fingerprint'=>str_repeat('b',64),'mime'=>'image/webp']; }
    if (in_array($p,['apply_alt','assign_featured','publish'],true)) { $r['alt_verified']=true; }
    if (in_array($p,['assign_featured','publish'],true)) { $r['featured_image_id']=43; }
    return $r;
};
$assert(str_contains($j->schema(),'PRIMARY KEY (reservation_id, sequence_no)'),'unique append-only identity');
$assert($j->read(1)===[],'empty journal distinct from unavailable');
$assert(!$j->begin(1,'publish'),'out of order denied');
$assert(!$j->finish(1,'create_draft',$receipt('create_draft')),'finish without start denied');
foreach ($phases as $phase) {
    $assert($j->begin(1,$phase),'begin '.$phase);
    $assert(!$j->begin(1,$phase),'duplicate begin '.$phase);
    $assert(!$j->finish(1,$phase,$receipt($phase)+['private_body'=>'secret']),'private data not persisted');
    $assert($j->finish(1,$phase,$receipt($phase)),'finish '.$phase);
    $assert(!$j->finish(1,$phase,$receipt($phase)),'duplicate finish '.$phase);
}
$assert(count($j->read(1))===12,'bounded evidence per reservation');
$assert($j->begin(2,'create_draft'),'new reservation');
$assert($j->finish(2,'create_draft',['verified'=>false,'status'=>'requires_reconciliation','candidate_post_id'=>99]),'failed receipt retained');
$assert(!$j->begin(2,'upload_image'),'unverified phase blocks next');
$assert($j->begin(3,'create_draft'),'start crash example');
$assert(!$j->begin(3,'create_draft')&&!$j->begin(3,'upload_image'),'ambiguous start cannot resume');
$db->failRead=true;
$assert($j->read(4)===null&&!$j->begin(4,'create_draft'),'database read failure closed');
$db->failRead=false;
$db->failInsert=true;
$assert(!$j->begin(4,'create_draft'),'database insert failure closed');
$db->failInsert=false;
$db->failReadAfterInsert=true;
$assert(!$j->begin(5,'create_draft'),'uncertain insert readback fails closed');
$db->failReadAfterInsert=false;$db->failRead=false;
$assert(count($j->read(5))===1&&!$j->begin(5,'create_draft'),'ambiguous committed start retained');
$db->rows[6][2]=['sequence_no'=>2,'event_json'=>'{}'];
$assert($j->read(6)===null,'corrupt sequence rejected');
$db->rows[1][12]['event_json']='{"bad":true}';
$assert($j->read(1)===null,'corrupt receipt rejected');
echo "PASS: recurring editorial write-ahead journal (database contract double)\n";
