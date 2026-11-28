<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use DateTimeImmutable;
use Throwable;

/**
 * Local administrator lifecycle. Not registered as a remote or admin route.
 * The future admin page must display the reviewed policy and submit its nonce
 * and exact revision. The dedicated scope is intentionally not registered yet.
 */
final class RecurringEditorialGrantManager
{
    public const ACTIVATE_NONCE = 'site_manager_editorial_grant_activate';
    public const REVOKE_NONCE = 'site_manager_editorial_grant_revoke';

    public function __construct(private readonly RecurringEditorialGrantStore $store) {}

    /** Fixed local identity, independent of bearer rotation or grant revision. */
    public static function siteKey(): string
    {
        return hash('sha256', home_url('/')."\n".site_url('/')."\n".(string)get_current_blog_id());
    }

    private function adminAuthorized(string $nonce, string $action): bool
    {
        return get_current_user_id()>0 && current_user_can('manage_options')
            && $nonce!=='' && (bool)wp_verify_nonce($nonce,$action);
    }

    public function activate(string $nonce, int $expectedRevision, int $days, int $authorId, int $categoryId, string $language, bool $confirmed): string
    {
        if (!$confirmed || !$this->adminAuthorized($nonce,self::ACTIVATE_NONCE)) { return 'authorization_denied'; }
        if ($expectedRevision<0 || $expectedRevision>=PHP_INT_MAX || $days<1 || $days>RecurringEditorialPolicy::MAX_DAYS
            || $authorId<1 || $categoryId<1 || !preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D',$language)) {
            return 'invalid_policy';
        }
        try {
            $key=self::siteKey();
            $existing=$this->store->read($key);
            if ($existing['status']==='unavailable' || $existing['revision']!==$expectedRevision) { return 'conflict_or_unavailable'; }
            $now=new DateTimeImmutable('now',wp_timezone());
            if (($existing['grant']['enabled']??false)===true && ($existing['grant']['expires_epoch']??PHP_INT_MAX)>$now->getTimestamp()) {
                return 'revoke_active_grant_first';
            }
            $connection=new RemoteConnectionStore();
            $state=$connection->publicState();
            $principal=$connection->writePrincipalUserId();
            // The currently bound principal is the only supported author in this
            // initial slice. Other author delegation needs separate acceptance.
            if (($state['enabled']??false)!==true || $principal<1 || $authorId!==$principal
                || !in_array(RecurringEditorialPolicy::SCOPE,$connection->grantedScopes(),true)
                || !user_can($principal,'manage_options') || !user_can($principal,'edit_posts')
                || !user_can($principal,'publish_posts') || !user_can($principal,'upload_files')
                || !term_exists($categoryId,'category')) { return 'scope_or_permission_denied'; }
            $grant=[
                'enabled'=>true,'grant_id'=>'smeg_'.bin2hex(random_bytes(16)),
                'site_identity'=>$key,'revision'=>$expectedRevision+1,
                'connection_id'=>$state['connection_id'],'generation'=>$state['generation'],
                'principal_id'=>$principal,'owner_id'=>(int)get_current_user_id(),
                'author_id'=>$authorId,'category_id'=>$categoryId,'language'=>$language,
                'timezone'=>$now->getTimezone()->getName(),
                'activated_epoch'=>$now->getTimestamp(),'expires_epoch'=>$now->modify('+'.$days.' days')->getTimestamp(),
                'max_posts_per_day'=>1,'media_required'=>true,
            ];
            $ctx=[
                'site_identity'=>$key,'connection_id'=>$state['connection_id'],'generation'=>$state['generation'],
                'principal_id'=>$principal,'timezone'=>$grant['timezone'],'connection_enabled'=>true,
                'native_permissions_verified'=>true,'scopes'=>$connection->grantedScopes(),
                'grant_id'=>$grant['grant_id'],'revision'=>$grant['revision'],'operation'=>'editorial.daily',
                'post_type'=>'post','language'=>$language,'author_id'=>$authorId,'category_id'=>$categoryId,'new_article_only'=>true,
            ];
            if (!(new RecurringEditorialPolicy())->decide($grant,$ctx,$now)['allowed']) { return 'invalid_policy'; }
            return $this->store->replace($key,$expectedRevision,$grant);
        } catch (Throwable) { return 'conflict_or_unavailable'; }
    }

    /** Revocation does not depend on the old connection still being usable. */
    public function revoke(string $nonce,int $expectedRevision,bool $confirmed): string
    {
        if (!$confirmed || !$this->adminAuthorized($nonce,self::REVOKE_NONCE)) { return 'authorization_denied'; }
        if ($expectedRevision<1 || $expectedRevision>=PHP_INT_MAX) { return 'invalid_policy'; }
        try {
            $key=self::siteKey();
            $existing=$this->store->read($key);
            if ($existing['status']!=='found' || $existing['revision']!==$expectedRevision) { return 'conflict_or_unavailable'; }
            $next=$existing['grant'];
            if ($next['enabled']!==true) { return 'already_revoked'; }
            $next['enabled']=false;
            $next['revision']=$expectedRevision+1;
            $next['revoked_epoch']=time();
            $next['revoked_by']=(int)get_current_user_id();
            return $this->store->replace($key,$expectedRevision,$next);
        } catch (Throwable) { return 'conflict_or_unavailable'; }
    }
}
