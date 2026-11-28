<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use SiteManager\Adapters\WordPress\RecurringEditorialCoordinator;
use SiteManager\Adapters\WordPress\RecurringEditorialRuntime;

final class EditorialRuntimeDouble implements RecurringEditorialRuntime
{
    public array $writes=[];
    public array $journal=[];
    public string $failure='';
    public bool $reserved=false;
    public int $authorizationCalls=0;
    public function preflight(array $manifest): ?array { return $this->failure==='preflight'?null:$manifest; }
    public function reserve(array $prepared): array {
        if ($this->failure==='reservation') { return ['status'=>'reservation_denied_or_uncertain']; }
        if ($this->reserved) { return ['status'=>'readback_only','reservation_id'=>1]; }
        $this->reserved=true;
        return ['status'=>'reserved','reservation_id'=>1];
    }
    public function authorizePhase(string $phase,array $prepared,int $reservationId,array $evidence): bool {
        ++$this->authorizationCalls;
        return $this->failure!=='deny_'.$phase && !($this->failure==='revoke_after_begin' && $phase==='create_draft' && $this->authorizationCalls===2);
    }
    public function beginPhase(int $reservationId,string $phase): bool {
        $this->journal[]=['begin',$phase];
        return $this->failure!=='begin_'.$phase;
    }
    public function finishPhase(int $reservationId,string $phase,array $receipt): bool {
        $this->journal[]=['finish',$phase,$receipt];
        return $this->failure!=='finish_'.$phase;
    }
    private function mutate(string $phase,int $postId=42,int $imageId=43): array {
        $this->writes[]=$phase;
        if ($this->failure==='throw_'.$phase) { throw new RuntimeException('unknown outcome'); }
        $r=['verified'=>true,'status'=>'verified','post_type'=>'post','post_status'=>$phase==='publish'?'publish':'draft',
            'post_id'=>$postId,'post_fingerprint'=>str_repeat('a',64),'plan_id'=>'sm-plan-'.substr(hash('sha256',$phase),0,24),
            'private_body'=>'must not persist'];
        if ($phase!=='create_draft') {
            $r+=['attachment_id'=>$imageId,'attachment_parent_id'=>$postId,'attachment_fingerprint'=>str_repeat('b',64),
                'mime'=>'image/webp','alt_verified'=>true,'featured_image_id'=>$imageId];
        }
        if ($this->failure==='unverified_'.$phase) { $r['verified']=false; }
        if ($this->failure==='wrong_parent' && $phase==='upload_image') { $r['attachment_parent_id']=99; }
        if ($this->failure==='wrong_post' && $phase==='apply_alt') { $r['post_id']=99; }
        if ($this->failure==='wrong_image' && $phase==='assign_featured') { $r['featured_image_id']=99; }
        if ($this->failure==='missing_alt' && $phase==='apply_alt') { $r['alt_verified']=false; }
        if ($this->failure==='premature_publish' && $phase==='create_draft') { $r['post_status']='publish'; }
        if ($this->failure==='wrong_mime' && $phase==='upload_image') { $r['mime']='image/png'; }
        return $r;
    }
    public function createDraft(array $p,int $r): array { return $this->mutate('create_draft'); }
    public function uploadImage(array $p,int $r,int $id): array { return $this->mutate('upload_image',$id); }
    public function applyAlt(array $p,int $r,int $id,int $img): array { return $this->mutate('apply_alt',$id,$img); }
    public function assignFeatured(array $p,int $r,int $id,int $img): array { return $this->mutate('assign_featured',$id,$img); }
    public function publish(array $p,int $r,int $id,int $img): array { return $this->mutate('publish',$id,$img); }
    public function publicReadback(array $p,int $id,int $img): array {
        if ($this->failure==='public_throw') { throw new RuntimeException('public network unavailable'); }
        return ['verified'=>true,'http_status'=>200,'canonical_exact'=>$this->failure!=='public_wrong_canonical',
            'indexable'=>true,'schema_present'=>true,'description_present'=>true,'featured_image_present'=>true,
            'raw_html'=>'must not persist'];
    }
}
$assert=static function(bool $ok,string $label): void { if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); } };
$phases=['create_draft','upload_image','apply_alt','assign_featured','publish'];
$run=static function(string $fault=''): array {
    $runtime=new EditorialRuntimeDouble(); $runtime->failure=$fault;
    $coordinator=new RecurringEditorialCoordinator($runtime);
    return [$coordinator->run(['synthetic'=>true]),$runtime,$coordinator];
};
[$r,$rt,$c]=$run();
$assert($r['status']==='verified' && $r['native_published'] && $r['public_verified'],'full verified sequence');
$assert($rt->writes===$phases && $rt->authorizationCalls===10,'ordered mutations and fresh authorization checks');
$assert($r['post_id']===42 && $r['attachment_id']===43,'native receipt IDs');
$assert(count($rt->journal)===12,'begin and finish for every phase including readback');
$assert(!str_contains(json_encode($rt->journal),'must not persist'),'bounded receipt evidence');
$assert($c->run(['synthetic'=>true])['status']==='readback_only' && $rt->writes===$phases,'replay never mutates');
foreach (['preflight','reservation','deny_create_draft','begin_create_draft','revoke_after_begin'] as $fault) {
    [$r,$rt]=$run($fault);
    $assert($rt->writes===[] && !$r['native_published'] && !$r['public_verified'],'no writes on '.$fault);
}
foreach (['throw_create_draft','unverified_upload_image','wrong_parent','wrong_mime','wrong_post','missing_alt','wrong_image','premature_publish','finish_apply_alt','deny_publish','begin_publish'] as $fault) {
    [$r,$rt,$c]=$run($fault);
    $assert(!in_array('publish',$rt->writes,true) && !$r['native_published'] && !$r['public_verified'],'blocks publication on '.$fault);
    $before=$rt->writes;
    $assert($c->run(['synthetic'=>true])['status']==='readback_only' && $rt->writes===$before,'no auto retry '.$fault);
}
[$r,$rt]=$run('throw_publish');
$assert($r['status']==='requires_reconciliation' && !$r['native_published'] && in_array('publish',$rt->writes,true),'ambiguous publish not falsely reported');
[$r,$rt]=$run('finish_publish');
$assert($r['status']==='requires_reconciliation' && $r['native_published'] && !$r['public_verified'],'verified native state retained on journal failure');
foreach (['public_throw','public_wrong_canonical','begin_public_readback','finish_public_readback'] as $fault) {
    [$r,$rt]=$run($fault);
    $assert($r['status']==='published_public_verification_incomplete' && $r['native_published'] && !$r['public_verified'],'native and public results separated '.$fault);
}
echo "PASS: recurring editorial coordinator sequencing (synthetic runtime only)\n";
