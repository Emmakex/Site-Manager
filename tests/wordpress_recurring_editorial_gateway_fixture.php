<?php
declare(strict_types=1);
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RecurringEditorialStorage;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantManager;
use SiteManager\Adapters\WordPress\RecurringEditorialPolicy;
use SiteManager\Adapters\WordPress\RemoteConnectionStore;

function check(bool $ok,string $label): void {
    if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); }
}
check(wp_get_environment_type()==='staging' && (string)get_option('blog_public')==='0'
    && home_url('/')==='http://127.0.0.1:8088/'
    && defined('SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED') && SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED===true,
    'only isolated loopback acceptance fixture');
global $wpdb;
$storage=new RecurringEditorialStorage($wpdb);
$admin=get_user_by('login','testadmin');
check($admin instanceof WP_User,'fixture administrator');
wp_set_current_user($admin->ID);
$manager=new RecurringEditorialGrantManager($storage->grants());
$mode=$argv[1]??'';
if ($mode==='prepare') {
    check(!$storage->ready(),'fresh isolated database');
    check($storage->install(wp_create_nonce(RecurringEditorialStorage::INSTALL_NONCE),true)==='verified','prepare verified storage');
    $category=wp_insert_term('Gateway editorial fixture','category');
    check(is_array($category)&&is_int($category['term_id']),'fixture category');
    $connection=(new RemoteConnectionStore())->issue(['site.read',RecurringEditorialPolicy::SCOPE],$admin->ID);
    check($manager->activate(wp_create_nonce(RecurringEditorialGrantManager::ACTIVATE_NONCE),
        0,1,$admin->ID,$category['term_id'],'es',true)==='verified','explicit local fixture grant');
    check(function_exists('imagewebp'),'native WebP support');
    $image=imagecreatetruecolor(320,200);
    imagefill($image,0,0,imagecolorallocate($image,20,110,130));
    ob_start(); imagewebp($image,null,85); $bytes=(string)ob_get_clean(); imagedestroy($image);
    check(strlen($bytes)>0,'fixture encoded');
    $manifest=['run_id'=>'gateway-fixture-001','language'=>'es','title'=>'Gateway editorial fixture only',
        'slug'=>'sm-gateway-editorial-fixture-001','content'=>'<h2>Contexto</h2><p>Prueba de transporte aislada.</p>',
        'excerpt'=>'Resumen de prueba Gateway','alt'=>'Imagen sintética Gateway',
        'image'=>['filename'=>'gateway-editorial-fixture.webp','mime'=>'image/webp','sha256'=>hash('sha256',$bytes),
            'bytes'=>strlen($bytes),'width'=>320,'height'=>200]];
    // This synthetic credential and bytes go only to a private ephemeral runner file.
    echo wp_json_encode(['token'=>$connection['token'],'connection_id'=>$connection['connection']['connection_id'],
        'generation'=>$connection['connection']['generation'],'payload'=>['manifest'=>$manifest,'image_base64'=>base64_encode($bytes)]])."\n";
    exit;
}
check($storage->ready(),'verified storage required');
if ($mode==='revoke') {
    check($manager->revoke(wp_create_nonce(RecurringEditorialGrantManager::REVOKE_NONCE),1,true)==='verified','local revocation');
    echo "GATEWAY_FIXTURE_REVOKED=PASSED\n";
    exit;
}
if ($mode==='verify') {
    $id=(int)($argv[2]??0); $image=(int)($argv[3]??0); $reservation=(int)($argv[4]??0);
    check($id>0&&$image>0&&$reservation>0,'bounded fixture IDs');
    $post=get_post($id);
    check($post instanceof WP_Post&&$post->post_type==='post'&&$post->post_status==='publish'
        &&$post->post_name==='sm-gateway-editorial-fixture-001'
        &&$post->post_content==='<h2>Contexto</h2><p>Prueba de transporte aislada.</p>'
        &&$post->post_excerpt==='Resumen de prueba Gateway'&&(int)$post->post_author===$admin->ID,'exact native article');
    $category=get_term_by('name','Gateway editorial fixture','category');
    check($category instanceof WP_Term&&wp_get_post_categories($id)===[$category->term_id],'exact category');
    check((int)get_post_thumbnail_id($id)===$image&&get_post_mime_type($image)==='image/webp'
        &&(int)get_post($image)->post_parent===$id&&get_post_meta($image,'_wp_attachment_image_alt',true)==='Imagen sintética Gateway','native featured image and ALT');
    $posts=get_posts(['post_type'=>'post','post_status'=>['draft','publish','private','pending','trash'],
        'numberposts'=>-1,'fields'=>'ids','s'=>'Gateway editorial fixture']);
    check(count($posts)===1&&(int)$posts[0]===$id,'no duplicate article');
    $table=$wpdb->prefix.'sm_editorial_reservations';
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$table}")===1,'one durable reservation');
    $events=$storage->journal()->read($reservation);
    check(is_array($events)&&count($events)===12&&($events[9]['receipt']['verified']??false)===true
        &&($events[11]['receipt']['verified']??true)===false,'native verified and public incomplete evidence');
    echo "GATEWAY_FIXTURE_NATIVE_READBACK=PASSED\n";
    exit;
}
check(false,'unsupported fixture mode');
