<?php
declare(strict_types=1);

// Real plugin-provider smoke/authorization acceptance in disposable CI only.
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RemoteConnectionStore;
use SiteManager\Adapters\WordPress\DirectoryEditorialPrincipal;
use SiteManager\Adapters\WordPress\WordPressAdapter;

function seoCheck(bool $ok, string $message): void
{
    if (!$ok) { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
}
seoCheck(wp_get_environment_type()==='staging' && (string)get_option('blog_public')==='0','disposable fixture required');
$provider = $argv[1] ?? '';
seoCheck(in_array($provider,['yoast-seo','rank-math','aioseo'],true),'known provider');
$admin = get_user_by('login','testadmin');
$editor = get_user_by('login','sm-directory-editor');
seoCheck($admin instanceof WP_User && $editor instanceof WP_User,'fixture accounts exist');
$eligible=DirectoryEditorialPrincipal::eligible($editor->ID);
seoCheck($eligible || $provider==='aioseo','unexpected restricted principal rejection');
wp_set_current_user($admin->ID);
$id=wp_insert_post(['post_type'=>'post','post_status'=>'draft','post_title'=>'Disposable SEO acceptance','post_author'=>$editor->ID],true);
seoCheck(is_int($id) && $id>0,'draft fixture created');
$store=new RemoteConnectionStore();
$token=$store->issue(['site.read','seo.write'],$editor->ID)['token'];
function seoCall(string $stage,array $params,string $token): WP_REST_Response
{
    wp_set_current_user(0);
    $request=new WP_REST_Request('POST','/site-manager/v1/write/seo/'.$stage);
    $request->set_header('content-type','application/json');
    if ($token!=='') { $request->set_header('authorization','Bearer '.$token); }
    $request->set_body(wp_json_encode($params));
    $result=rest_do_request($request);
    seoCheck(get_current_user_id()===0,'REST callback restores unauthenticated principal');
    return $result;
}
$payload=['post_id'=>$id,'fields'=>['description'=>'Disposable reviewed SEO description']];
if (!$eligible) {
    // A provider can extend role capabilities. Never grant them implicitly.
    seoCheck($store->writePrincipalUserId()===0,'changed role cannot be bound');
    // WordPress uses 401 for a denied permission_callback when the
    // ambient request user is anonymous, and 403 for a logged-in user.
    // Require the specific REST permission denial, not any failure.
    $denied=seoCall('plan',$payload,$token);
    $denial=$denied->get_data();
    seoCheck(in_array($denied->get_status(),[401,403],true)
        && ($denial['code']??'')==='rest_forbidden',
        'SEO permission denied: HTTP '.$denied->get_status().' code '.($denial['code']??'unknown'));
    $contentToken=$store->issue(['site.read','content.write'],$editor->ID)['token'];
    $request=new WP_REST_Request('POST','/site-manager/v1/write/content/create/plan');
    $request->set_header('authorization','Bearer '.$contentToken);
    $request->set_header('content-type','application/json');
    $request->set_body(wp_json_encode(['post_type'=>'post','fields'=>['title'=>'Must not be created']]));
    $denied=rest_do_request($request);
    $denial=$denied->get_data();
    seoCheck(in_array($denied->get_status(),[401,403],true)
        && ($denial['code']??'')==='rest_forbidden',
        'content permission denied: HTTP '.$denied->get_status().' code '.($denial['code']??'unknown'));
    seoCheck(get_post($id)->post_title==='Disposable SEO acceptance','existing fixture unchanged');
    seoCheck(get_current_user_id()===0,'no principal escalation');
    wp_set_current_user($admin->ID);
    wp_delete_post($id,true);
    $store->revoke();
    echo "DIRECTORY_SEO_AIOSEO_ROLE_INCOMPATIBLE_FAIL_CLOSED\n";
    exit(0);
}

seoCheck(seoCall('plan',$payload,'')->get_status()>=400,'unauthenticated SEO request refused');
$bad=$store->issue(['site.read','content.write'],$editor->ID)['token'];
seoCheck(seoCall('plan',$payload,$bad)->get_status()>=400,'missing SEO grant refused');
$token=$store->issue(['site.read','seo.write'],$editor->ID)['token'];
$adapter=new WordPressAdapter();
$graph=$adapter->capabilities($adapter->discover());
$cap=$graph->get('seo.write');
$plan=seoCall('plan',$payload,$token);
if ($plan->get_status()!==200) {
    // AIOSEO's writable REST metadata may not be provided by the free
    // installation. Do not invent a successful write or bypass its checks.
    seoCheck($provider==='aioseo' && in_array($plan->get_status(),[400,409],true),'unexpected provider plan failure: '.$provider.' '.$plan->get_status());
    echo "DIRECTORY_SEO_AIOSEO_UNAVAILABLE_FAIL_CLOSED\n";
} else {
    $data=$plan->get_data()['data'];
    $planId=$data['plan']['plan_id']??'';
    seoCheck(is_string($planId)&&$planId!=='','plan identity');
    seoCheck(seoCall('apply',['plan_id'=>$planId,'confirmed'=>false],$token)->get_status()===409,'confirmation required');
    $applied=seoCall('apply',['plan_id'=>$planId,'confirmed'=>true],$token);
    seoCheck($applied->get_status()===200,'apply verified for '.$provider.' HTTP '.$applied->get_status());
    seoCheck(($applied->get_data()['data']['verification']['verified']??false)===true,'native verification');
    seoCheck(seoCall('rollback',['plan_id'=>$planId,'confirmed'=>true],$token)->get_status()===200,'provider rollback');
    echo "DIRECTORY_SEO_PROVIDER_VERIFIED=".$provider."\n";
}
wp_set_current_user($admin->ID);
wp_delete_post($id,true);
$store->revoke();
echo "DIRECTORY_SEO_AUTHORIZATION_PASSED=".$provider."\n";
