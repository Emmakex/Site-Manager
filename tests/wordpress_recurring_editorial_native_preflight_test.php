<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use SiteManager\Adapters\WordPress\RecurringEditorialNativePreflight;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantStore;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantManager;
use SiteManager\Adapters\WordPress\RecurringEditorialPolicy;
use SiteManager\Adapters\WordPress\RemoteConnectionStore;

$GLOBALS['pf_options']=[];
$GLOBALS['pf_allowed']=true;
$GLOBALS['pf_available']=true;
function get_current_user_id(): int { return 7; }
function current_user_can(string $cap): bool { return $GLOBALS['pf_allowed']; }
function user_can(int $id,string $cap): bool { return $id===7 && $GLOBALS['pf_allowed']; }
function home_url(string $path): string { return 'https://example.test/'; }
function site_url(string $path): string { return 'https://example.test/'; }
function get_current_blog_id(): int { return 1; }
function wp_timezone(): DateTimeZone { return new DateTimeZone('Europe/Madrid'); }
function term_exists(int $id,string $type): int|false { return $id===11 && $type==='category'?11:false; }
function get_option(string $name,mixed $default=false): mixed { return $GLOBALS['pf_options'][$name]??$default; }
function get_post_type_object(string $type): object { return (object)['cap'=>(object)['create_posts'=>'edit_posts']]; }
define('OBJECT','OBJECT');
function get_page_by_path(string $slug,string $output,array $types): ?object { return $GLOBALS['pf_available']?null:(object)['ID'=>99]; }
function post_type_supports(string $type,string $feature): bool { return true; }
function current_theme_supports(string $feature,string $type): bool { return true; }
function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
function sanitize_title(string $s): string { return strtolower($s); }
function wp_kses_post(string $s): string { return $s; }
function wp_kses(string $s,array $tags,array $protocols): string {
    return preg_replace('/<script\b[^>]*>.*?<\/script>/is','',$s);
}
$assert=static function(bool $ok,string $label): void { if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); } };
$db=new class {
    public string $last_error='';
    public ?array $row=null;
    public function prepare(string $sql,string $key): string { return $key; }
    public function get_row(string $key,string $format): ?array { return $this->row; }
};
$store=new RecurringEditorialGrantStore($db,'wp_sm_editorial_grants');
$pf=new RecurringEditorialNativePreflight($store);
$now=new DateTimeImmutable('now',wp_timezone());
$g=['enabled'=>true,'grant_id'=>'grant','revision'=>1,'site_identity'=>RecurringEditorialGrantManager::siteKey(),
    'connection_id'=>'smc_'.str_repeat('a',32),'generation'=>4,'principal_id'=>7,'owner_id'=>7,
    'author_id'=>7,'category_id'=>11,'timezone'=>'Europe/Madrid','language'=>'es',
    'activated_epoch'=>$now->getTimestamp()-60,'expires_epoch'=>$now->modify('+1 day')->getTimestamp(),
    'max_posts_per_day'=>1,'media_required'=>true];
$set=static function(array $grant)use($db):void{$db->row=['revision'=>$grant['revision'],'grant_json'=>json_encode($grant)];};
$GLOBALS['pf_options'][RemoteConnectionStore::OPTION]=['enabled'=>true,'connection_id'=>$g['connection_id'],'generation'=>4,
    'token_hash'=>str_repeat('b',64),'write_principal_user_id'=>7,'scopes'=>[RecurringEditorialPolicy::SCOPE]];
$bytes='';
if(function_exists('imagecreatetruecolor')&&function_exists('imagewebp')){
    $im=imagecreatetruecolor(8,6);ob_start();imagewebp($im);$bytes=(string)ob_get_clean();imagedestroy($im);
}
$m=['run_id'=>'test-run-01','language'=>'es','title'=>'Estrategia','slug'=>'estrategia',
    'content'=>'<h2>Contexto</h2><p>Texto con <a href="https://example.test/">referencia</a>.</p>',
    'excerpt'=>'Resumen editorial','alt'=>'Imagen editorial',
    'image'=>['filename'=>'editorial.webp','mime'=>'image/webp','sha256'=>hash('sha256',$bytes),
        'bytes'=>max(1,strlen($bytes)),'width'=>8,'height'=>6]];
$b=base64_encode($bytes);
$assert($pf->prepare($m,$b)===null,'no grant denied');
$set($g);
foreach ([
    ['post_id'=>42],['status'=>'publish'],['language'=>'en'],['slug'=>'../bad'],
    ['content'=>'<h2>Title</h2><p>[shortcode]</p>'],['content'=>'<h2>Title</h2><p><script>bad</script></p>'],
    ['content'=>'<h2>Title</h2><p><a href="/relative">link</a></p>'],
    ['alt'=>'<b>ALT</b>'],['excerpt'=>'<b>excerpt</b>'],
] as $patch) { $assert($pf->prepare(array_replace($m,$patch),$b)===null,'invalid manifest '.json_encode($patch)); }
$GLOBALS['pf_available']=false;
$assert($pf->prepare($m,$b)===null,'existing slug denied');
$GLOBALS['pf_available']=true;
if($bytes!==''){
    $p=$pf->prepare($m,$b);
    $assert(is_array($p)&&$p['preview']['post_status']==='draft'&&$p['preview']['category_id']===11,'native preview derived from grant');
    $assert($pf->stillAuthorized($p),'fresh grant authorized');
    $changed=$p;$changed['preview']['title']='other';
    $assert(!$pf->stillAuthorized($changed),'changed preview digest rejected');
    $changed=$p;$changed['reservation']['local_day']='2000-01-01';
    $assert(!$pf->stillAuthorized($changed),'stale local date rejected');
    $assert($pf->prepare($m,$b.' ')===null,'invalid image bytes rejected');
    $set(array_replace($g,['enabled'=>false,'revision'=>2]));
    $assert(!$pf->stillAuthorized($p),'revoked grant rejected');
    $set($g);
    $GLOBALS['pf_options'][RemoteConnectionStore::OPTION]['generation']=5;
    $assert(!$pf->stillAuthorized($p),'rotated connection rejected');
    $GLOBALS['pf_options'][RemoteConnectionStore::OPTION]['generation']=4;
    $GLOBALS['pf_allowed']=false;
    $assert(!$pf->stillAuthorized($p),'native permission loss rejected');
}else{
    $assert($pf->prepare($m,$b)===null,'missing raster decoder fails closed');
    echo "NOTE: positive WebP case needs GD/WebP\n";
}
echo "PASS: native editorial preflight contract (WordPress function doubles)\n";
