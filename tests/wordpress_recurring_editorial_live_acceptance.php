<?php
declare(strict_types=1);
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RecurringEditorialCoordinator;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantManager;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantStore;
use SiteManager\Adapters\WordPress\RecurringEditorialJournal;
use SiteManager\Adapters\WordPress\RecurringEditorialNativePreflight;
use SiteManager\Adapters\WordPress\RecurringEditorialNativeRuntime;
use SiteManager\Adapters\WordPress\RecurringEditorialPolicy;
use SiteManager\Adapters\WordPress\RecurringEditorialReservationStore;
use SiteManager\Adapters\WordPress\RemoteConnectionStore;

function check(bool $ok,string $label): void {
    if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); }
}
check(wp_get_environment_type()==='staging' && (string)get_option('blog_public')==='0'
    && home_url('/')==='http://localhost:8088/','only isolated nonindexable WordPress fixture');
check(function_exists('imagewebp'),'native WebP support required');
$admin=get_user_by('login','testadmin');
check($admin instanceof WP_User,'fixture administrator');
wp_set_current_user($admin->ID);
add_theme_support('post-thumbnails');
global $wpdb;
$g=new RecurringEditorialGrantStore($wpdb,$wpdb->prefix.'sm_ed_fixture_grants');
$r=new RecurringEditorialReservationStore($wpdb,$wpdb->prefix.'sm_ed_fixture_reservations');
$j=new RecurringEditorialJournal($wpdb,$wpdb->prefix.'sm_ed_fixture_journal');
foreach ([$g,$r,$j] as $store) {
    check($wpdb->query($store->schema())!==false,'create fixed isolated schema');
}
$category=wp_insert_term('Editorial test fixture','category');
check(is_array($category)&&is_int($category['term_id']),'fixture category');
$manager=new RecurringEditorialGrantManager($g);
$key=RecurringEditorialGrantManager::siteKey();
(new RemoteConnectionStore())->issue(['site.read',RecurringEditorialPolicy::SCOPE],$admin->ID);
$image=imagecreatetruecolor(320,200);
imagefill($image,0,0,imagecolorallocate($image,34,90,120));
ob_start(); imagewebp($image,null,85); $bytes=(string)ob_get_clean(); imagedestroy($image);
check(strlen($bytes)>0,'fixture encoded');
$manifest=['run_id'=>'native-fixture-001','language'=>'es','title'=>'Editorial fixture only','slug'=>'sm-recurring-fixture-001',
    'content'=>'<h2>Contexto</h2><p>Prueba editorial aislada.</p>',
    'excerpt'=>'Resumen de prueba','alt'=>'Imagen sintética de prueba',
    'image'=>['filename'=>'editorial-fixture.webp','mime'=>'image/webp','sha256'=>hash('sha256',$bytes),
        'bytes'=>strlen($bytes),'width'=>320,'height'=>200]];
$make=static fn()=>new RecurringEditorialCoordinator(new RecurringEditorialNativeRuntime(
    new RecurringEditorialNativePreflight($g),$r,$j,base64_encode($bytes)));
// Check the precise native metadata transition allowlist, including negative cases.
$runtime=new RecurringEditorialNativeRuntime(new RecurringEditorialNativePreflight($g),$r,$j,base64_encode($bytes));
$compare=new ReflectionMethod($runtime,'publicationMetadataMatches');
$meta=['_site_manager_creation_plan'=>['sm-plan-fixture']];
check($compare->invoke($runtime,$meta,$meta+['_pingme'=>['1'],'_encloseme'=>['1']]),'only native queue additions accepted');
check(!$compare->invoke($runtime,$meta,$meta+['_pingme'=>['2']]),'unexpected native marker value rejected');
check(!$compare->invoke($runtime,$meta,$meta+['_arbitrary'=>['1']]),'arbitrary metadata rejected');
check(!$compare->invoke($runtime,$meta,['_pingme'=>['1']]),'existing metadata removal rejected');
check(!$compare->invoke($runtime,$meta+['_pingme'=>['2']],$meta+['_pingme'=>['1']]),'existing marker modification rejected');
$count=static fn()=>count(get_posts(['post_type'=>'post','post_status'=>['draft','publish','pending','private','trash'],'numberposts'=>-1,'fields'=>'ids']));
$initial=$count();
check($make()->run($manifest)['status']==='preflight_denied' && $count()===$initial,'no grant no native writes');
$nonce=wp_create_nonce(RecurringEditorialGrantManager::ACTIVATE_NONCE);
check($manager->activate($nonce,0,1,$admin->ID,$category['term_id'],'es',true)==='verified','local administrator grant');
// Capture the exact native transition in this disposable fixture only.
$transitionBefore=null;
$transitionAfter=null;
$nativeState=static function(int $id): array {
    wp_cache_delete($id,'posts');
    wp_cache_delete($id,'post_meta');
    $state=(new \SiteManager\Adapters\WordPress\NativeDraftCreationRuntime())->read($id);
    return ['state'=>$state,'meta'=>get_post_meta($id),'permalink'=>get_permalink($id),'thumbnail_id'=>(int)get_post_thumbnail_id($id)];
};
add_action('pre_post_update',static function(int $id,array $data)use(&$transitionBefore,$nativeState):void {
    if (($data['post_status']??null)==='publish' && get_post_field('post_name',$id)==='sm-recurring-fixture-001') {
        $transitionBefore=$nativeState($id);
    }
},10,2);
$result=$make()->run($manifest);
if (!$result['native_published'] && is_int($result['post_id'])) {
    $transitionAfter=$nativeState($result['post_id']);
    echo 'EDITORIAL_NATIVE_TRANSITION='.wp_json_encode(['before'=>$transitionBefore,'after'=>$transitionAfter])."\n";
    echo 'EDITORIAL_NATIVE_JOURNAL='.wp_json_encode($j->read($result['reservation_id']))."\n";
}
echo 'EDITORIAL_NATIVE_RESULT='.wp_json_encode($result)."\n";
check($result['native_published']===true && $result['public_verified']===false
    && $result['status']==='published_public_verification_incomplete','native verified, public fixture not indexable');
$post=$result['post_id'];$attachment=$result['attachment_id'];
check(is_int($post)&&is_int($attachment)&&$count()===$initial+1,'exactly one new post');
check(get_post_status($post)==='publish' && (int)get_post_thumbnail_id($post)===$attachment,'native publication and thumbnail');
check(get_post_meta($attachment,'_wp_attachment_image_alt',true)===$manifest['alt'],'exact ALT');
check((int)get_post($attachment)->post_parent===$post && get_post_mime_type($attachment)==='image/webp','owned native media');
check(get_post_field('post_content',$post)===$manifest['content'] && wp_get_post_categories($post)===[$category['term_id']],'native copy and category');
check(count($j->read($result['reservation_id']))===12,'all phase events retained');
$repeat=$make()->run($manifest);
check(!$repeat['native_published']&&$count()===$initial+1,'same input never creates duplicate');
$second=array_replace($manifest,['run_id'=>'native-fixture-002','slug'=>'sm-recurring-fixture-002']);
check($make()->run($second)['status']==='reservation_denied_or_uncertain'&&$count()===$initial+1,'second new article same day blocked');
$revoke=wp_create_nonce(RecurringEditorialGrantManager::REVOKE_NONCE);
check($manager->revoke($revoke,1,true)==='verified','grant revoked');
check($make()->run($second)['status']==='preflight_denied'&&$count()===$initial+1,'revocation blocks later run');
check($g->read($key)['grant']['enabled']===false,'revoked state retained');
echo "DISPOSABLE_WP_RECURRING_NATIVE_PUBLICATION=PASSED\n";
