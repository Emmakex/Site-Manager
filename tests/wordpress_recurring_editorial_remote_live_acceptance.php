<?php
declare(strict_types=1);

$mode=$argv[1]??'disabled';
if ($mode==='enabled') { define('SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED',true); }
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RecurringEditorialRemoteAcceptance;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantManager;
use SiteManager\Adapters\WordPress\RecurringEditorialStorage;
use SiteManager\Adapters\WordPress\RecurringEditorialPolicy;
use SiteManager\Adapters\WordPress\RemoteConnectionStore;

function check(bool $ok,string $label): void {
    if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); }
}
check(wp_get_environment_type()==='staging' && (string)get_option('blog_public')==='0'
    && home_url('/')==='http://localhost:8088/','only isolated WordPress fixture');
$route='/site-manager/v1'.RecurringEditorialRemoteAcceptance::ROUTE;
if ($mode==='disabled') {
    check(!isset(rest_get_server()->get_routes()[$route]),'acceptance route absent by default');
    echo "DISPOSABLE_WP_EDITORIAL_ROUTE_DEFAULT_DISABLED=PASSED\n";
    exit;
}
check($mode==='enabled','fixture mode');
check(isset(rest_get_server()->get_routes()[$route]),'explicit acceptance route available');
global $wpdb;
$storage=new RecurringEditorialStorage($wpdb);
check($storage->ready(),'verified storage required');
$admin=get_user_by('login','testadmin');
check($admin instanceof WP_User,'fixture administrator');
wp_set_current_user($admin->ID);
add_theme_support('post-thumbnails');
$category=wp_insert_term('Remote editorial fixture','category');
check(is_array($category)&&is_int($category['term_id']),'fixture category');
check(function_exists('imagewebp'),'WebP required');
$image=imagecreatetruecolor(320,200);
imagefill($image,0,0,imagecolorallocate($image,20,110,130));
ob_start(); imagewebp($image,null,85); $bytes=(string)ob_get_clean(); imagedestroy($image);
check(strlen($bytes)>0,'fixture encoded');
$manifest=['run_id'=>'remote-fixture-001','language'=>'es','title'=>'Remote editorial fixture only',
    'slug'=>'sm-remote-editorial-fixture-001','content'=>'<h2>Contexto</h2><p>Prueba remota aislada.</p>',
    'excerpt'=>'Resumen de prueba remota','alt'=>'Imagen sintética de aceptación',
    'image'=>['filename'=>'remote-editorial-fixture.webp','mime'=>'image/webp','sha256'=>hash('sha256',$bytes),
        'bytes'=>strlen($bytes),'width'=>320,'height'=>200]];
$store=new RemoteConnectionStore();
$ordinary=$store->issue(['site.read','content.write'],$admin->ID);
$envelope=['site_url'=>home_url('/'),'connection_id'=>$ordinary['connection']['connection_id'],
    'generation'=>$ordinary['connection']['generation'],'manifest'=>$manifest,'image_base64'=>base64_encode($bytes)];
$send=static function(array $payload,string $token='')use($route):WP_REST_Response {
    $request=new WP_REST_Request('POST',$route);
    $request->set_header('content-type','application/json');
    if($token!=='') { $request->set_header('authorization','Bearer '.$token); }
    $request->set_body(wp_json_encode($payload));
    return rest_do_request($request);
};
$count=static fn()=>count(get_posts(['post_type'=>'post','post_status'=>['draft','publish','private','pending','trash'],'numberposts'=>-1,'fields'=>'ids']));
$initial=$count();
check($send($envelope)->get_status()>=400,'administrator cookie alone does not grant remote authority');
check($send($envelope,$ordinary['token'])->get_status()>=400,'ordinary content scope denied');
$connection=$store->issue(['site.read',RecurringEditorialPolicy::SCOPE],$admin->ID);
$token=$connection['token'];
$envelope['connection_id']=$connection['connection']['connection_id'];
$envelope['generation']=$connection['connection']['generation'];
check($send($envelope,$token)->get_status()===409,'no grant denied');
$manager=new RecurringEditorialGrantManager($storage->grants());
check($manager->activate(wp_create_nonce(RecurringEditorialGrantManager::ACTIVATE_NONCE),
    0,1,$admin->ID,$category['term_id'],'es',true)==='verified','explicit local fixture grant');
wp_set_current_user(0);
foreach ([
    ['site_url'=>'https://another.example/'],
    ['generation'=>$envelope['generation']+1],
    ['connection_id'=>'smc_'.str_repeat('f',32)],
    ['confirmed'=>true],
    ['post_id'=>1],
] as $patch) {
    check($send(array_replace($envelope,$patch),$token)->get_status()===400,'wrong target or extra field denied');
}
check($send($envelope,str_repeat('0',64))->get_status()>=400,'wrong bearer denied');
check($count()===$initial,'all denied requests left posts unchanged');
$response=$send($envelope,$token);
$data=$response->get_data()['data']??[];
echo 'EDITORIAL_REMOTE_ACCEPTANCE_RESULT='.wp_json_encode($data)."\n";
check($response->get_status()===200 && ($data['native_published']??false)===true
    && ($data['public_verified']??true)===false && ($data['acceptance_only']??false)===true,
    'native publication through isolated REST dispatch');
check(get_current_user_id()===0,'request principal restored');
$post=$data['post_id'];$attachment=$data['attachment_id'];
check($count()===$initial+1 && get_post_status($post)==='publish' && (int)get_post_thumbnail_id($post)===$attachment,
    'exactly one article and featured image');
check(get_post_meta($attachment,'_wp_attachment_image_alt',true)===$manifest['alt'],'exact ALT');
check(!str_contains(wp_json_encode($data),$token)&&!str_contains(wp_json_encode($data),$envelope['image_base64']),
    'credentials and media bytes excluded from receipt');
$replay=$send($envelope,$token);
$readback=$replay->get_data()['data']??[];
check($replay->get_status()===200&&($readback['status']??null)==='readback_only'
    &&($readback['post_id']??null)===$post&&($readback['attachment_id']??null)===$attachment
    &&($readback['reservation_id']??null)===$data['reservation_id']&&$count()===$initial+1,'same run returns exact receipt without mutation');
$changed=$envelope;
$changed['manifest']['title']='Different article title';
check($send($changed,$token)->get_status()===409&&$count()===$initial+1,'same run changed manifest denied');
wp_set_current_user($admin->ID);
check(wp_update_post(['ID'=>$post,'post_title'=>'Human changed title'],true)===$post
    && get_post_field('post_title',$post)==='Human changed title','fixture native human change verified');
wp_set_current_user(0);
check($send($envelope,$token)->get_status()===409&&$count()===$initial+1,'stale native publication receipt denied');
$second=$envelope;
$second['manifest']['run_id']='remote-fixture-002';
$second['manifest']['slug']='sm-remote-editorial-fixture-002';
check($send($second,$token)->get_status()===409&&$count()===$initial+1,'daily quota enforced remotely');
wp_set_current_user($admin->ID);
check($manager->revoke(wp_create_nonce(RecurringEditorialGrantManager::REVOKE_NONCE),1,true)==='verified','local revocation');
wp_set_current_user(0);
check($send($second,$token)->get_status()===409&&$count()===$initial+1,'revocation blocks later request');
$store->issue(['site.read'],$admin->ID);
check($send($second,$token)->get_status()>=400,'rotated bearer rejected');
echo "DISPOSABLE_WP_EDITORIAL_REMOTE_ACCEPTANCE=PASSED\n";
