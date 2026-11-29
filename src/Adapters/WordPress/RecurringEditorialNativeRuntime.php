<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use SiteManager\Core\Support\CanonicalJson;
use Throwable;

/**
 * Disposable WordPress integration only. Not a REST handler. The caller must
 * supply the already verified image envelope. No route or production grant
 * can invoke this class; the staging guard remains until separate acceptance.
 */
final class RecurringEditorialNativeRuntime implements RecurringEditorialRuntime
{
    private ?array $prepared=null;
    private ?int $reservationId=null;
    private ?string $armedPhase=null;
    private array $receipts=[];

    public function __construct(
        private readonly RecurringEditorialNativePreflight $validator,
        private readonly RecurringEditorialReservationStore $reservations,
        private readonly RecurringEditorialJournal $journal,
        private readonly string $imageBase64,
    ) {}

    private function staging(): bool
    {
        return wp_get_environment_type()==='staging' && (string)get_option('blog_public')==='0';
    }

    private function hash(array $state): string
    {
        return hash('sha256',CanonicalJson::encode($state));
    }

    private function freshGrant(array $p): bool
    {
        // Refresh option caches before checking the locally stored connection.
        foreach ([RemoteConnectionStore::OPTION,'alloptions','notoptions'] as $key) {
            wp_cache_delete($key,'options');
        }
        return $this->staging() && $this->validator->stillAuthorized($p);
    }

    public function preflight(array $manifest): ?array
    {
        if (!$this->staging() || $this->prepared!==null) { return null; }
        $this->prepared=$this->validator->prepare($manifest,$this->imageBase64);
        return $this->prepared;
    }

    public function reserve(array $prepared): array
    {
        if ($this->prepared!==$prepared || $this->reservationId!==null || !$this->freshGrant($prepared)) {
            return ['status'=>'reservation_denied_or_uncertain','reservation_id'=>null];
        }
        $r=$this->reservations->reserve($prepared['reservation']);
        if (($r['status']??null)==='reserved') { $this->reservationId=$r['reservation_id']; }
        return $r;
    }

    private function sameRun(array $prepared,int $id): bool
    {
        return $id>0 && $this->reservationId===$id && $this->prepared===$prepared;
    }

    public function authorizePhase(string $phase,array $prepared,int $reservationId,array $evidence): bool
    {
        try {
            if (!$this->sameRun($prepared,$reservationId) || !$this->freshGrant($prepared) || $evidence!==$this->receipts) { return false; }
            $events=$this->journal->read($reservationId);
            if ($events===null) { return false; }
            $prior=[];
            foreach ($events as $event) {
                if ($event['kind']==='finish') { $prior[$event['phase']]=$event['receipt']; }
            }
            if ($prior!==$this->receipts) { return false; }
            if ($phase==='create_draft') { return $prior===[] && (new NativeDraftCreationRuntime())->slugAvailable($prepared['preview']['slug']); }
            $last=end($prior);
            if (!is_array($last) || ($last['verified']??null)!==true) { return false; }
            $post=$this->postState($last['post_id']);
            if ($post===null || !$this->matchesPreview($post,$prepared,'draft') || $this->hash($post)!==$last['post_fingerprint']) { return false; }
            if (isset($last['attachment_id'])) {
                $image=$this->imageState($last['attachment_id'],$last['post_id']);
                if ($image===null || $this->hash($image)!==$last['attachment_fingerprint']) { return false; }
            }
            return true;
        } catch (Throwable) { return false; }
    }

    public function beginPhase(int $reservationId,string $phase): bool
    {
        if ($this->reservationId!==$reservationId || $this->armedPhase!==null || !$this->staging()) { return false; }
        if (!$this->journal->begin($reservationId,$phase)) { return false; }
        $this->armedPhase=$phase;
        return true;
    }

    public function finishPhase(int $reservationId,string $phase,array $receipt): bool
    {
        if ($this->reservationId!==$reservationId) { return false; }
        $this->armedPhase=null;
        if (!$this->journal->finish($reservationId,$phase,$receipt)) { return false; }
        if (($receipt['verified']??null)===true) { $this->receipts[$phase]=$receipt; }
        return true;
    }

    private function consume(string $phase,array $p,int $id): bool
    {
        if ($this->armedPhase!==$phase || !$this->authorizePhase($phase,$p,$id,$this->receipts)) { return false; }
        $events=$this->journal->read($id);
        $last=is_array($events)?end($events):false;
        $this->armedPhase=null;
        return is_array($last) && $last['kind']==='begin' && $last['phase']===$phase;
    }

    private function planId(array $p,int $id,string $phase): string
    {
        return 'sm-plan-'.substr(hash('sha256',$p['reservation']['plan_digest'].'|'.$id.'|'.$phase),0,24);
    }

    private function postState(int $id): ?array
    {
        wp_cache_delete($id,'posts');
        wp_cache_delete($id,'post_meta');
        wp_cache_delete($id,'category_relationships');
        $s=(new NativeDraftCreationRuntime())->read($id);
        if ($s===null || !current_user_can('edit_post',$id)) { return null; }
        $terms=wp_get_post_categories($id);
        if (!is_array($terms)) { return null; }
        sort($terms,SORT_NUMERIC);
        $s['categories']=array_map('intval',$terms);
        $s['thumbnail_id']=(int)get_post_thumbnail_id($id);
        $meta=get_post_meta($id);
        unset($meta['_thumbnail_id']);
        $s['meta_fingerprint']=$this->hash($meta);
        return $s;
    }

    private function matchesPreview(array $s,array $p,string $status): bool
    {
        $v=$p['preview'];
        foreach (['post_title'=>'title','post_name'=>'slug','post_content'=>'content','post_excerpt'=>'excerpt','post_author'=>'author_id'] as $native=>$field) {
            if (($s[$native]??null)!==$v[$field]) { return false; }
        }
        return $s['post_type']==='post' && $s['post_status']===$status && $s['post_password']===''
            && $s['post_parent']===0 && $s['categories']===[$v['category_id']]
            && $s['creation_plan']===$this->planId($p,$this->reservationId,'create_draft');
    }

    private function imageState(int $id,int $parent): ?array
    {
        wp_cache_delete($id,'posts');
        wp_cache_delete($id,'post_meta');
        $post=get_post($id);
        if (!$post || $post->post_type!=='attachment' || $post->post_status!=='inherit'
            || $post->post_mime_type!=='image/webp' || (int)$post->post_parent!==$parent
            || !current_user_can('edit_post',$id) || !wp_attachment_is_image($id)) { return null; }
        $file=get_attached_file($id,true);
        $meta=wp_get_attachment_metadata($id);
        $alt=get_post_meta($id,'_wp_attachment_image_alt',false);
        if (!is_string($file)||!is_file($file)||!is_array($meta)||!is_array($alt)||count($alt)>1
            ||(isset($alt[0])&&!is_string($alt[0]))) { return null; }
        $digest=hash_file('sha256',$file);
        if (!is_string($digest)) { return null; }
        $all=get_post_meta($id);
        unset($all['_wp_attachment_image_alt']);
        return ['ID'=>$id,'parent'=>$parent,'mime'=>'image/webp','modified'=>(string)$post->post_modified_gmt,
            'file_digest'=>$digest,'metadata'=>$this->hash($meta),'other_meta'=>$this->hash($all),
            'marker'=>(string)get_post_meta($id,'_site_manager_image_ingress_plan',true),'alt'=>$alt[0]??null];
    }

    private function fail(int $post=0,int $image=0): array
    {
        $r=['verified'=>false,'status'=>'requires_reconciliation'];
        if ($post>0) { $r['post_id']=$post; }
        if ($image>0) { $r['attachment_id']=$image; }
        return $r;
    }

    private function receipt(string $phase,array $p,int $postId,?int $attachmentId=null): array
    {
        $post=$this->postState($postId);
        if ($post===null || !$this->matchesPreview($post,$p,$phase==='publish'?'publish':'draft')) {
            return $this->fail($postId,$attachmentId??0);
        }
        $r=['verified'=>true,'status'=>'verified','post_type'=>'post','post_status'=>$post['post_status'],
            'post_id'=>$postId,'post_fingerprint'=>$this->hash($post),'plan_id'=>$this->planId($p,$this->reservationId,$phase)];
        if ($attachmentId!==null) {
            $image=$this->imageState($attachmentId,$postId);
            if ($image===null||$image['marker']!==$this->planId($p,$this->reservationId,'upload_image')) { return $this->fail($postId,$attachmentId); }
            $r+=['attachment_id'=>$attachmentId,'attachment_parent_id'=>$postId,'attachment_fingerprint'=>$this->hash($image),'mime'=>'image/webp'];
            if (in_array($phase,['apply_alt','assign_featured','publish'],true)) {
                if ($image['alt']!==$p['preview']['alt']) { return $this->fail($postId,$attachmentId); }
                $r['alt_verified']=true;
            }
            if (in_array($phase,['assign_featured','publish'],true)) {
                if ($post['thumbnail_id']!==$attachmentId) { return $this->fail($postId,$attachmentId); }
                $r['featured_image_id']=$attachmentId;
            }
        }
        return $r;
    }

    public function createDraft(array $p,int $id): array
    {
        if (!$this->consume('create_draft',$p,$id)) { return $this->fail(); }
        $v=$p['preview'];
        $lock='site_manager_create_lock_'.hash('sha256',$v['slug']);
        if (!add_option($lock,'locked','',false)) { return $this->fail(); }
        try {
            if (!$this->freshGrant($p)||!(new NativeDraftCreationRuntime())->slugAvailable($v['slug'])) { return $this->fail(); }
            $post=wp_insert_post(wp_slash([
                'post_type'=>'post','post_status'=>'draft','post_title'=>$v['title'],'post_name'=>$v['slug'],
                'post_content'=>$v['content'],'post_excerpt'=>$v['excerpt'],'post_author'=>$v['author_id'],
                'post_category'=>[$v['category_id']],'post_parent'=>0,'post_password'=>'',
                'meta_input'=>['_site_manager_creation_plan'=>$this->planId($p,$id,'create_draft')],
            ]),true);
            if (is_wp_error($post)||!is_int($post)||$post<1) { return $this->fail(); }
            return $this->receipt('create_draft',$p,$post);
        } finally { delete_option($lock); }
    }

    public function uploadImage(array $p,int $id,int $postId): array
    {
        if (($this->receipts['create_draft']['post_id']??null)!==$postId||!$this->consume('upload_image',$p,$id)) { return $this->fail($postId); }
        // The confirmation flag is internal only, following the locally validated
        // grant, reservation and journal. Manual REST approval remains unchanged.
        $out=(new NativeImageIngressRuntime())->create($postId,$p['preview']['image'],$this->imageBase64,$this->planId($p,$id,'upload_image'),true);
        $image=(int)($out['attachment_id']??0);
        if (($out['verified']??null)!==true||$image<1) { return $this->fail($postId,$image); }
        $r=$this->receipt('upload_image',$p,$postId,$image);
        if (($r['post_fingerprint']??null)!==$this->receipts['create_draft']['post_fingerprint']) { return $this->fail($postId,$image); }
        return $r;
    }

    public function applyAlt(array $p,int $id,int $postId,int $attachmentId): array
    {
        $prior=$this->receipts['upload_image']??[];
        if (($prior['post_id']??null)!==$postId||($prior['attachment_id']??null)!==$attachmentId
            ||!$this->consume('apply_alt',$p,$id)) { return $this->fail($postId,$attachmentId); }
        $before=$this->imageState($attachmentId,$postId);
        if ($before===null||$this->hash($before)!==$prior['attachment_fingerprint']||$before['alt']!==null) { return $this->fail($postId,$attachmentId); }
        update_post_meta($attachmentId,'_wp_attachment_image_alt',wp_slash($p['preview']['alt']));
        $after=$this->imageState($attachmentId,$postId);
        $before['alt']=$p['preview']['alt'];
        $r=$this->receipt('apply_alt',$p,$postId,$attachmentId);
        return $after===$before&&($r['post_fingerprint']??null)===$prior['post_fingerprint']?$r:$this->fail($postId,$attachmentId);
    }

    public function assignFeatured(array $p,int $id,int $postId,int $attachmentId): array
    {
        $prior=$this->receipts['apply_alt']??[];
        if (($prior['post_id']??null)!==$postId||($prior['attachment_id']??null)!==$attachmentId
            ||!$this->consume('assign_featured',$p,$id)) { return $this->fail($postId,$attachmentId); }
        $before=$this->postState($postId);
        if ($before===null||$this->hash($before)!==$prior['post_fingerprint']||$before['thumbnail_id']!==0) { return $this->fail($postId,$attachmentId); }
        set_post_thumbnail($postId,$attachmentId);
        $after=$this->postState($postId);
        $before['thumbnail_id']=$attachmentId;
        $r=$this->receipt('assign_featured',$p,$postId,$attachmentId);
        return $after===$before&&($r['attachment_fingerprint']??null)===$prior['attachment_fingerprint']?$r:$this->fail($postId,$attachmentId);
    }

    public function publish(array $p,int $id,int $postId,int $attachmentId): array
    {
        $prior=$this->receipts['assign_featured']??[];
        if (($prior['post_id']??null)!==$postId||($prior['attachment_id']??null)!==$attachmentId
            ||!$this->consume('publish',$p,$id)) { return $this->fail($postId,$attachmentId); }
        $before=$this->postState($postId);
        if ($before===null||$this->hash($before)!==$prior['post_fingerprint']||$before['thumbnail_id']!==$attachmentId
            ||!current_user_can('publish_posts')) { return $this->fail($postId,$attachmentId); }
        $beforeMeta=get_post_meta($postId);
        unset($beforeMeta['_thumbnail_id']);
        if ($this->hash($beforeMeta)!==$before['meta_fingerprint']) { return $this->fail($postId,$attachmentId); }
        $updated=(new NativeContentRuntime())->update($postId,['post_status'=>'publish']);
        if (!$updated['success']||$updated['post_id']!==$postId) { return $this->fail($postId,$attachmentId); }
        $after=$this->postState($postId);
        $r=$this->receipt('publish',$p,$postId,$attachmentId);
        $before['post_status']='publish';
        if ($after===null) { return $this->fail($postId,$attachmentId); }
        $afterMeta=get_post_meta($postId);
        unset($afterMeta['_thumbnail_id']);
        if ($this->hash($afterMeta)!==$after['meta_fingerprint']
            || !$this->publicationMetadataMatches($beforeMeta,$afterMeta)) { return $this->fail($postId,$attachmentId); }
        $before['post_modified_gmt']=$after['post_modified_gmt'];
        $before['meta_fingerprint']=$after['meta_fingerprint'];
        $url=get_permalink($postId);
        // No public proof is claimed on a deliberately nonindexable fixture.
        return $after===$before&&is_string($url)&&str_starts_with($url,home_url('/'))
            &&($r['attachment_fingerprint']??null)===$prior['attachment_fingerprint']?$r:$this->fail($postId,$attachmentId);
    }

    /** WordPress _publish_post_hook may add these exact native queue markers. */
    private function publicationMetadataMatches(array $before,array $after): bool
    {
        foreach (['_pingme','_encloseme'] as $key) {
            if (!array_key_exists($key,$before) && ($after[$key]??null)===['1']) {
                unset($after[$key]);
            }
        }
        // Never allow modification/removal of preexisting values, or any other key.
        return $this->hash($before)===$this->hash($after);
    }

    /**
     * Read-only replay. Does not arm a phase, reserve a day or append events.
     * Historical evidence is accepted only if the published objects still
     * match the exact durable publication fingerprints.
     */
    public function readPublishedReceipt(array $p,array $record): ?array
    {
        try {
            if (!$this->staging()) { return null; }
            $r=$p['reservation'];
            foreach (['site_key','run_key','article_key','plan_digest','grant_key','grant_revision'] as $key) {
                if (($r[$key]??null)!==($record[$key]??null)) { return null; }
            }
            $id=$record['id']??null;
            if (!is_int($id)||$id<1) { return null; }
            $events=$this->journal->read($id);
            if ($events===null||count($events)!==12) { return null; }
            $published=$events[9]['receipt']??[];
            if (($published['verified']??null)!==true||($events[11]['receipt']['verified']??null)!==false) { return null; }
            $postId=$published['post_id'];
            $imageId=$published['attachment_id'];
            $post=$this->postState($postId);
            $image=$this->imageState($imageId,$postId);
            if ($post===null||$image===null||$post['post_status']!=='publish'
                ||$this->hash($post)!==$published['post_fingerprint']
                ||$this->hash($image)!==$published['attachment_fingerprint']) { return null; }
            return ['status'=>'readback_only','reservation_id'=>$id,'post_id'=>$postId,'attachment_id'=>$imageId,
                'native_published'=>true,'public_verified'=>false,'phase'=>'public_readback',
                'completed_phases'=>['create_draft','upload_image','apply_alt','assign_featured','publish']];
        } catch (Throwable) { return null; }
    }

    public function publicReadback(array $p,int $postId,int $attachmentId): array
    {
        // This isolated integration intentionally cannot certify indexability.
        // Production will need the independent public GET verifier.
        return ['verified'=>false,'http_status'=>null,'canonical_exact'=>false,'indexable'=>false,
            'schema_present'=>false,'description_present'=>false,'featured_image_present'=>false];
    }
}
