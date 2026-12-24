<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use Throwable;

/**
 * Explicitly enabled disposable acceptance route, NOT a production capability.
 * Binary envelope is carried in the authenticated request only. The future
 * Gateway must prove immutable source provenance before any production route.
 */
final class RecurringEditorialRemoteAcceptance
{
    public const ROUTE='/acceptance/editorial/daily';

    public static function boot(): void
    {
        add_action('rest_api_init',[self::class,'registerRest'],35);
    }

    private static function enabled(): bool
    {
        return defined('SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED')
            && SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED===true
            && wp_get_environment_type()==='staging'
            && (string)get_option('blog_public')==='0';
    }

    public static function registerRest(): void
    {
        if (!self::enabled()) { return; }
        register_rest_route('site-manager/v1',self::ROUTE,[
            'methods'=>\WP_REST_Server::CREATABLE,
            'permission_callback'=>static fn(\WP_REST_Request $request): bool=>self::identity($request)!==null,
            'callback'=>[self::class,'run'],
        ]);
    }

    /** Fresh single connection snapshot; no last-used option write or user switch. */
    private static function identity(\WP_REST_Request $request): ?array
    {
        if (!self::enabled()) { return null; }
        foreach ([RemoteConnectionStore::OPTION,'alloptions','notoptions'] as $key) {
            wp_cache_delete($key,'options');
        }
        $token=RemoteConnectionStore::bearerFromHeader((string)$request->get_header('authorization'));
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) { return null; }
        $state=(new RemoteConnectionStore())->state();
        $hash=$state['token_hash']??null;
        $principal=(int)($state['write_principal_user_id']??0);
        if (($state['enabled']??null)!==true || !is_string($hash)
            || !hash_equals($hash,hash('sha256',$token))
            || !is_array($state['scopes']??null)
            || !in_array(RecurringEditorialPolicy::SCOPE,$state['scopes'],true)
            || $principal<1 || !user_can($principal,'manage_options')
            || !is_string($state['connection_id']??null)
            || !preg_match('/^smc_[a-f0-9]{32}$/D',$state['connection_id'])
            || !is_int($state['generation']??null) || $state['generation']<1) { return null; }
        return ['connection_id'=>$state['connection_id'],'generation'=>$state['generation'],'principal_id'=>$principal];
    }

    private static function error(int $status,string $code): \WP_REST_Response
    {
        return new \WP_REST_Response(['error'=>['code'=>$code]],$status);
    }

    public static function run(\WP_REST_Request $request): \WP_REST_Response
    {
        $identity=self::identity($request);
        if ($identity===null) { return self::error(403,'editorial_scope_denied'); }
        $prior=get_current_user_id();
        try {
            if (!$request->is_json_content_type()||strlen($request->get_body())>400000) {
                return self::error(400,'invalid_editorial_envelope');
            }
            $params=$request->get_json_params();
            $keys=['site_url','connection_id','generation','manifest','image_base64'];
            if (!is_array($params)||count($params)!==count($keys)||array_diff($keys,array_keys($params))
                ||($params['site_url']??null)!==home_url('/')
                ||($params['connection_id']??null)!==$identity['connection_id']
                ||($params['generation']??null)!==$identity['generation']
                ||!is_array($params['manifest']??null)||!is_string($params['image_base64']??null)
                ||strlen($params['image_base64'])>266668) {
                return self::error(400,'invalid_editorial_envelope');
            }
            global $wpdb;
            $storage=new RecurringEditorialStorage($wpdb);
            if (!$storage->ready()) { return self::error(503,'editorial_storage_not_ready'); }
            wp_set_current_user($identity['principal_id']);
            if (self::identity($request)!==$identity) { return self::error(403,'editorial_scope_denied'); }
            $validator=new RecurringEditorialNativePreflight($storage->grants());
            $reservations=$storage->reservations();
            $runtime=new RecurringEditorialNativeRuntime($validator,
                $reservations,$storage->journal(),$params['image_base64']);
            $run=$params['manifest']['run_id']??null;
            if (!is_string($run)||!preg_match('/^[a-z0-9][a-z0-9_-]{7,79}$/D',$run)) {
                return self::error(400,'invalid_editorial_envelope');
            }
            $existing=$reservations->lookup(RecurringEditorialGrantManager::siteKey(),hash('sha256',$run));
            if ($existing['status']==='unavailable') { return self::error(503,'editorial_receipt_unavailable'); }
            if ($existing['status']==='found') {
                $prepared=$validator->prepare($params['manifest'],$params['image_base64'],true);
                $result=$prepared===null?null:$runtime->readPublishedReceipt($prepared,$existing['record']);
                if ($result===null) { return self::error(409,'editorial_receipt_conflict_or_uncertain'); }
                if (self::identity($request)!==$identity||!$validator->stillAuthorized($prepared)) {
                    return self::error(403,'editorial_scope_denied');
                }
            } else {
                $result=(new RecurringEditorialCoordinator($runtime))->run($params['manifest']);
            }
            $code=$result['native_published']===true?200:409;
            // Do not return input body, credentials, grant contents or image bytes.
            return new \WP_REST_Response(['data'=>$result+[
                'acceptance_only'=>true,'connection_id'=>$identity['connection_id'],
                'generation'=>$identity['generation'],'site_url'=>home_url('/'),
            ]],$code);
        } catch (Throwable) { return self::error(500,'editorial_acceptance_uncertain'); }
        finally { wp_set_current_user($prior); }
    }
}
