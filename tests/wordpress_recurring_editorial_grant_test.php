<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use SiteManager\Adapters\WordPress\RecurringEditorialGrantManager;
use SiteManager\Adapters\WordPress\RecurringEditorialGrantStore;
use SiteManager\Adapters\WordPress\RecurringEditorialPolicy;
use SiteManager\Adapters\WordPress\RemoteConnectionStore;

$GLOBALS['editorial_admin']=true;
$GLOBALS['editorial_category']=true;
$GLOBALS['editorial_user_permissions']=true;
$GLOBALS['editorial_site']='https://example.test/';
$GLOBALS['editorial_options']=[];
function get_current_user_id(): int { return 7; }
function current_user_can(string $cap): bool { return $GLOBALS['editorial_admin'] && $cap==='manage_options'; }
function wp_verify_nonce(string $nonce,string $action): int|false { return $nonce===$action ? 1:false; }
function home_url(string $path): string { return $GLOBALS['editorial_site']; }
function site_url(string $path): string { return $GLOBALS['editorial_site']; }
function get_current_blog_id(): int { return 1; }
function wp_timezone(): DateTimeZone { return new DateTimeZone('Europe/Madrid'); }
function user_can(int $id,string $cap): bool { return $id===7 && $GLOBALS['editorial_user_permissions']; }
function term_exists(int $id,string $type): int|false { return $GLOBALS['editorial_category'] && $id===11 && $type==='category' ? $id:false; }
function get_option(string $name,mixed $default=false): mixed { return $GLOBALS['editorial_options'][$name]??$default; }

$assert=static function(bool $ok,string $label): void { if (!$ok) { fwrite(STDERR,"FAIL: $label\n"); exit(1); } };
$db=new class {
    public array $rows=[];
    public string $last_error='';
    public bool $failRead=false;
    public bool $failWrite=false;
    public function prepare(string $sql,string $key): string { return $key; }
    public function get_row(string $key,string $format): ?array {
        $this->last_error=$this->failRead?'unavailable':'';
        return $this->failRead?null:($this->rows[$key]??null);
    }
    public function insert(string $table,array $row,array $formats): int|false {
        if ($this->failWrite || isset($this->rows[$row['site_key']])) { return false; }
        $this->rows[$row['site_key']]=$row; return 1;
    }
    public function update(string $table,array $row,array $where,array $formats,array $whereFormats): int|false {
        if ($this->failWrite) { return false; }
        $key=$where['site_key'];
        if (($this->rows[$key]['revision']??0)!==$where['revision']) { return 0; }
        $this->rows[$key]=array_replace($this->rows[$key],$row); return 1;
    }
};
$store=new RecurringEditorialGrantStore($db,'wp_sm_editorial_grants');
$manager=new RecurringEditorialGrantManager($store);
$key=RecurringEditorialGrantManager::siteKey();
$a=RecurringEditorialGrantManager::ACTIVATE_NONCE;
$r=RecurringEditorialGrantManager::REVOKE_NONCE;
$activate=static fn(int $rev=0,int $days=30,int $author=7,int $category=11,string $nonce=RecurringEditorialGrantManager::ACTIVATE_NONCE,bool $confirmed=true): string => $manager->activate($nonce,$rev,$days,$author,$category,'es',$confirmed);

$assert(str_contains($store->schema(),'PRIMARY KEY (site_key)'),'site uniqueness in schema');
$assert($store->read($key)['status']==='missing','default disabled');
$assert($activate()==='scope_or_permission_denied','no connection');
$GLOBALS['editorial_options'][RemoteConnectionStore::OPTION]=[
    'enabled'=>true,'connection_id'=>'smc_'.str_repeat('a',32),'generation'=>4,
    'token_hash'=>str_repeat('b',64),'write_principal_user_id'=>7,'scopes'=>['content.write'],
];
$assert($activate()==='scope_or_permission_denied','ordinary scope cannot activate');
$GLOBALS['editorial_options'][RemoteConnectionStore::OPTION]['scopes'][]=RecurringEditorialPolicy::SCOPE;
$assert($activate(0,30,7,11,'bad')==='authorization_denied','nonce checked');
$assert($activate(0,30,7,11,$a,false)==='authorization_denied','confirmation required');
$GLOBALS['editorial_admin']=false;
$assert($activate()==='authorization_denied','administrator required');
$GLOBALS['editorial_admin']=true;
$assert($activate(0,31)==='invalid_policy','duration bounded');
$assert($activate(0,30,9)==='scope_or_permission_denied','author delegation denied');
$assert($activate(0,30,7,12)==='scope_or_permission_denied','category verified');
$GLOBALS['editorial_user_permissions']=false;
$assert($activate()==='scope_or_permission_denied','native capabilities required');
$GLOBALS['editorial_user_permissions']=true;
$assert($db->rows===[],'denied requests never write grant');
$assert($activate()==='verified','explicit local activation');
$first=$store->read($key);
$assert($first['revision']===1 && $first['grant']['enabled']===true,'persisted exact state');
$assert($first['grant']['max_posts_per_day']===1 && $first['grant']['media_required']===true,'fixed limits');
$assert(!array_key_exists('token_hash',$first['grant']),'no credential persisted');
$assert($activate(0)==='conflict_or_unavailable','stale activation denied');
$assert($activate(1)==='revoke_active_grant_first','active grant cannot be silently replaced');
$assert($manager->revoke($a,1,true)==='authorization_denied','separate revoke nonce');
$assert($manager->revoke($r,1,false)==='authorization_denied','revoke confirmation');
$GLOBALS['editorial_options'][RemoteConnectionStore::OPTION]['enabled']=false;
$assert($manager->revoke($r,1,true)==='verified','revoke works with disabled remote connection');
$second=$store->read($key);
$assert($second['revision']===2 && $second['grant']['enabled']===false,'revocation persisted');
$assert($manager->revoke($r,1,true)==='conflict_or_unavailable','stale revoke denied');
$assert($manager->revoke($r,2,true)==='already_revoked','already revoked remains disabled');
$assert($store->replace($key,1,array_replace($first['grant'],['revision'=>2]))==='conflict_or_uncertain','CAS prevents stale overwrite');
$GLOBALS['editorial_options'][RemoteConnectionStore::OPTION]['enabled']=true;
$assert($activate(2)==='verified','explicit renewal after revocation');
$third=$store->read($key);
$assert($third['revision']===3 && $third['grant']['grant_id']!==$first['grant']['grant_id'],'new grant id and monotonic revision');
$GLOBALS['editorial_options'][RemoteConnectionStore::OPTION]['generation']=5;
$assert($third['grant']['generation']===4,'stored grant does not silently follow rotation');
$GLOBALS['editorial_site']='https://another.example.test/';
$assert($store->read(RecurringEditorialGrantManager::siteKey())['status']==='missing','different site not authorized');
$GLOBALS['editorial_site']='https://example.test/';
$db->failRead=true;
$assert($store->read($key)['status']==='unavailable','read error not treated as missing');
$assert($manager->revoke($r,3,true)==='conflict_or_unavailable','database failure closed');
$db->failRead=false;
$db->failWrite=true;
$assert($manager->revoke($r,3,true)==='conflict_or_uncertain','write failure not reported as successful');
$db->failWrite=false;
$db->rows[$key]['grant_json']='invalid-json';
$assert($store->read($key)['status']==='unavailable','corrupt row fails closed');
echo "PASS: local recurring editorial grant lifecycle (database contract double)\n";
