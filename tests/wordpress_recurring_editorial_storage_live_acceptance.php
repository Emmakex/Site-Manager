<?php
declare(strict_types=1);
require '/var/www/html/wp-load.php';

use SiteManager\Adapters\WordPress\RecurringEditorialStorage;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantManager;

function check(bool $ok,string $label): void {
    if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); }
}
check(wp_get_environment_type()==='staging' && (string)get_option('blog_public')==='0'
    && home_url('/')==='http://localhost:8088/','only isolated WordPress fixture');
global $wpdb;
$storage=new RecurringEditorialStorage($wpdb);
$key=RecurringEditorialGrantManager::siteKey();
$mode=$argv[1]??'';
if ($mode==='install') {
    $admin=get_user_by('login','testadmin');
    check($admin instanceof WP_User,'disposable administrator');
    wp_set_current_user($admin->ID);
    check(!$storage->ready(),'schema initially missing');
    require_once ABSPATH.'wp-admin/includes/admin.php';
    $_SERVER['REQUEST_METHOD']='GET';
    ob_start();
    \SiteManager\Adapters\WordPress\RecurringEditorialAdminPage::render();
    $html=(string)ob_get_clean();
    check(str_contains($html,'Prepare editorial storage') && !str_contains($html,'value="activate"'),'readiness screen offers preparation but not activation');
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=['editorial_action'=>'activate','editorial_confirm'=>'1'];
    ob_start();
    \SiteManager\Adapters\WordPress\RecurringEditorialAdminPage::render();
    $html=(string)ob_get_clean();
    check(str_contains($html,'unsupported_action')&&!$storage->ready(),'forged activation denied without mutation');
    $_SERVER['REQUEST_METHOD']='GET';
    $_POST=[];
    $nonce=wp_create_nonce(RecurringEditorialStorage::INSTALL_NONCE);
    check($storage->install($nonce,false)==='authorization_denied','explicit local confirmation required');
    check($storage->install('bad',true)==='authorization_denied','nonce required');
    check($storage->install($nonce,true)==='verified'&&$storage->ready(),'actual InnoDB schema verified');
    check($storage->install($nonce,true)==='verified','non-destructive idempotent installation');
    check($storage->grants()->read($key)['status']==='missing','installation grants no authority');
    echo "DISPOSABLE_WP_EDITORIAL_STORAGE=PASSED\n";
    exit;
}
check($storage->ready(),'verified actual schema required');
if ($mode==='reserve') {
    $worker=$argv[2]??'';
    $start=(float)($argv[3]??0);
    check(in_array($worker,['a','b'],true)&&$start>0,'fixed fixture worker');
    while(microtime(true)<$start) { usleep(1000); }
    $r=$storage->reservations()->reserve([
        'site_key'=>$key,'local_day'=>'2026-01-01','run_key'=>hash('sha256','race-'.$worker),
        'article_key'=>hash('sha256','article-'.$worker),'plan_digest'=>hash('sha256','plan-'.$worker),
        'grant_key'=>hash('sha256','fixture-grant'),'grant_revision'=>1,'created_epoch'=>time(),
    ]);
    echo wp_json_encode($r)."\n";
    exit;
}
if ($mode==='inspect') {
    $table=$wpdb->prefix.'sm_editorial_reservations';
    $rows=$wpdb->get_results("SELECT id,run_key,local_day FROM `{$table}` WHERE local_day = '2026-01-01'",'ARRAY_A');
    check(is_array($rows)&&count($rows)===1,'exactly one durable reservation');
    check($rows[0]['local_day']==='2026-01-01','expected fixture day');
    $winner=(int)$rows[0]['id'];
    check($winner>0,'winner ID valid');
    $j=$storage->journal();
    check($j->begin($winner,'create_draft'),'first journal begin');
    check(!$j->begin($winner,'create_draft'),'second begin denied');
    check(count($j->read($winner))===1,'exactly one journal start');
    // Prove a damaged uniqueness constraint cannot be treated as ready.
    check($wpdb->query("ALTER TABLE `{$table}` DROP INDEX site_day")!==false,'fixture-only schema damage');
    check($storage->readiness()['reservations']==='incompatible'&&!$storage->ready(),'missing unique constraint blocks readiness');
    $admin=get_user_by('login','testadmin');
    wp_set_current_user($admin->ID);
    check($storage->install(wp_create_nonce(RecurringEditorialStorage::INSTALL_NONCE),true)==='incompatible_or_unavailable','installer does not silently repair existing table');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM `{$table}` WHERE local_day = '2026-01-01'")===1,'existing reservation retained');
    echo "DISPOSABLE_WP_EDITORIAL_CONCURRENT_RESERVATION=PASSED\n";
    exit;
}
check(false,'unsupported fixture mode');
