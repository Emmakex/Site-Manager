<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use DateTimeImmutable;
use SiteManager\Core\Support\CanonicalJson;
use Throwable;

/**
 * Read-only native validation. The image envelope must come from the trusted
 * immutable ingress adapter, not an arbitrary remote URL. Provenance validation
 * and transport wiring are separate prerequisites; this class grants no writes.
 */
final class RecurringEditorialNativePreflight
{
    public function __construct(private readonly RecurringEditorialGrantStore $grants) {}

    /** @return ?array Internal normalized preview, not a public receipt. */
    public function prepare(array $manifest,string $base64,bool $readbackOnly=false): ?array
    {
        try {
            $fields=$this->normalize($manifest);
            if ($fields===null) { return null; }
            $site=RecurringEditorialGrantManager::siteKey();
            $state=$this->grants->read($site);
            if ($state['status']!=='found') { return null; }
            $grant=$state['grant'];
            $now=new DateTimeImmutable('now',wp_timezone());
            $context=$this->context($grant,$fields,$now);
            if ($context===null) { return null; }
            $decision=(new RecurringEditorialPolicy())->decide($grant,$context,$now);
            if (!$decision['allowed']) { return null; }

            $draft=new NativeDraftCreationRuntime();
            if (!$draft->canCreate('post') || (!$readbackOnly && !$draft->slugAvailable($fields['slug']))
                || !post_type_supports('post','thumbnail') || !current_theme_supports('post-thumbnails','post')
                || !term_exists($grant['category_id'],'category')) { return null; }
            $guard=new ImageIngressGuard();
            $guard->decode($fields['image'],$base64);

            $preview=['post_type'=>'post','post_status'=>'draft','author_id'=>$grant['author_id'],
                'category_id'=>$grant['category_id'],'language'=>$fields['language'],
                'title'=>$fields['title'],'slug'=>$fields['slug'],'content'=>$fields['content'],
                'excerpt'=>$fields['excerpt'],'alt'=>$fields['alt'],'image'=>$fields['image']];
            $digest=hash('sha256',CanonicalJson::encode($preview));
            return [
                'preview'=>$preview,'grant_id'=>$grant['grant_id'],'grant_revision'=>$grant['revision'],
                'reservation'=>[
                    'site_key'=>$site,'local_day'=>$decision['local_day'],
                    'run_key'=>hash('sha256',$fields['run_id']),
                    'article_key'=>hash('sha256',$fields['slug']),
                    'plan_digest'=>$digest,'grant_key'=>hash('sha256',$grant['grant_id']),
                    'grant_revision'=>$grant['revision'],'created_epoch'=>$now->getTimestamp(),
                ],
            ];
        } catch (Throwable) { return null; }
    }

    /** Re-evaluate only local authority for an existing internal preview. */
    public function stillAuthorized(array $prepared): bool
    {
        try {
            $p=$prepared['preview']??null;
            $r=$prepared['reservation']??null;
            if (!is_array($p)||!is_array($r)||($r['site_key']??null)!==RecurringEditorialGrantManager::siteKey()
                ||!is_string($r['plan_digest']??null)||!hash_equals($r['plan_digest'],hash('sha256',CanonicalJson::encode($p)))) { return false; }
            $state=$this->grants->read($r['site_key']);
            if ($state['status']!=='found') { return false; }
            $grant=$state['grant'];
            if (($prepared['grant_id']??null)!==$grant['grant_id']
                ||($prepared['grant_revision']??null)!==$grant['revision']
                ||($r['grant_revision']??null)!==$grant['revision']
                ||($r['grant_key']??null)!==hash('sha256',$grant['grant_id'])
                ||($p['author_id']??null)!==$grant['author_id']||($p['category_id']??null)!==$grant['category_id']
                ||($p['post_type']??null)!=='post'||($p['post_status']??null)!=='draft'
                ||!is_string($r['local_day']??null)) { return false; }
            $now=new DateTimeImmutable('now',wp_timezone());
            $context=$this->context($grant,$p,$now);
            if ($context===null) { return false; }
            $context['reserved_day']=$r['local_day'];
            return (new RecurringEditorialPolicy())->decide($grant,$context,$now)['allowed']
                && (bool)term_exists($grant['category_id'],'category')
                && post_type_supports('post','thumbnail') && current_theme_supports('post-thumbnails','post');
        } catch (Throwable) { return false; }
    }

    private function context(array $grant,array $fields,DateTimeImmutable $now): ?array
    {
        $connection=new RemoteConnectionStore();
        $s=$connection->publicState();
        $id=$connection->writePrincipalUserId();
        if ($id<1 || get_current_user_id()!==$id
            || !current_user_can('manage_options') || !current_user_can('edit_posts')
            || !current_user_can('publish_posts') || !current_user_can('upload_files')
            || !user_can((int)($grant['owner_id']??0),'manage_options')) { return null; }
        return [
            'connection_enabled'=>$s['enabled'],'native_permissions_verified'=>true,
            'scopes'=>$connection->grantedScopes(),'site_identity'=>RecurringEditorialGrantManager::siteKey(),
            'connection_id'=>$s['connection_id'],'generation'=>$s['generation'],'principal_id'=>$id,
            'timezone'=>$now->getTimezone()->getName(),'grant_id'=>$grant['grant_id'],'revision'=>$grant['revision'],
            'operation'=>'editorial.daily','post_type'=>'post','language'=>$fields['language']??null,
            'author_id'=>$grant['author_id'],'category_id'=>$grant['category_id'],'new_article_only'=>true,
        ];
    }

    private function normalize(array $m): ?array
    {
        $keys=['run_id','language','title','slug','content','excerpt','alt','image'];
        if (count($m)!==count($keys)||array_diff($keys,array_keys($m))||!is_array($m['image'])) { return null; }
        foreach (['run_id'=>80,'language'=>5,'title'=>512,'slug'=>160,'content'=>100000,'excerpt'=>4000,'alt'=>800] as $k=>$max) {
            if (!is_string($m[$k])||trim($m[$k])===''||strlen($m[$k])>$max||preg_match('//u',$m[$k])!==1) { return null; }
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{7,79}$/D',$m['run_id'])
            ||!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D',$m['language'])
            ||!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$m['slug'])) { return null; }
        $native=new NativeContentRuntime();
        foreach (['title'=>'post_title','slug'=>'post_name','content'=>'post_content','excerpt'=>'post_excerpt'] as $k=>$field) {
            if ($native->sanitize($field,$m[$k])!==$m[$k]) { return null; }
        }
        if (sanitize_text_field($m['alt'])!==$m['alt']||sanitize_text_field($m['excerpt'])!==$m['excerpt']) { return null; }
        // Plain article HTML only. No executable blocks, shortcodes, embeds,
        // inline media, forms or arbitrary scripts. Links must be HTTPS.
        $allowed=['p'=>[],'h2'=>[],'h3'=>[],'ul'=>[],'ol'=>[],'li'=>[],'strong'=>[],'em'=>[],
            'blockquote'=>[],'a'=>['href'=>true,'title'=>true]];
        if (str_contains($m['content'],'<!--')||preg_match('/[\[\]]/u',$m['content'])
            ||wp_kses($m['content'],$allowed,['https'])!==$m['content']
            ||!preg_match('/<h2>/i',$m['content'])||!preg_match('/<p>/i',$m['content'])) { return null; }
        // wp_kses allows relative URLs; only explicit HTTPS is needed for this slice.
        if (preg_match_all('/<a\b[^>]*>/i',$m['content'],$matches)===false) { return null; }
        foreach ($matches[0] as $tag) {
            if (!preg_match('/\bhref="https:\/\/[^"\s]+"(?:\s|>)/i',$tag)) { return null; }
        }
        $image=(new ImageIngressGuard())->manifest($m['image']);
        if ($image['mime']!=='image/webp'||$image['bytes']>200000||max($image['width'],$image['height'])>1536) { return null; }
        $m['image']=$image;
        return $m;
    }
}
