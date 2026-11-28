<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use SiteManager\Adapters\WordPress\RecurringEditorialPolicy;
use SiteManager\Adapters\WordPress\RecurringEditorialReservationStore;

$assert = static function (bool $ok, string $msg): void {
    if (!$ok) { fwrite(STDERR,"FAIL: $msg\n"); exit(1); }
};
$tz = new DateTimeZone('Europe/Madrid');
$start = new DateTimeImmutable('2026-10-24 23:30:00', $tz);
$now = new DateTimeImmutable('2026-10-25 00:01:00', $tz);
$grant = [
    'enabled'=>true,'grant_id'=>'grant-test','revision'=>2,'site_identity'=>'site-test',
    'connection_id'=>'smc_'.str_repeat('a',32),'generation'=>4,'principal_id'=>7,'owner_id'=>7,
    'author_id'=>9,'category_id'=>11,'timezone'=>'Europe/Madrid','language'=>'es',
    'activated_epoch'=>$start->getTimestamp(),'expires_epoch'=>$start->modify('+30 days')->getTimestamp(),
    'max_posts_per_day'=>1,'media_required'=>true,
];
$ctx = [
    'connection_enabled'=>true,'native_permissions_verified'=>true,'scopes'=>[RecurringEditorialPolicy::SCOPE],
    'site_identity'=>$grant['site_identity'],'connection_id'=>$grant['connection_id'],'generation'=>4,
    'principal_id'=>7,'timezone'=>'Europe/Madrid','grant_id'=>'grant-test','revision'=>2,
    'operation'=>'editorial.daily','post_type'=>'post','language'=>'es','author_id'=>9,'category_id'=>11,
    'new_article_only'=>true,
];
$policy = new RecurringEditorialPolicy();
$ok=$policy->decide($grant,$ctx,$now);
$assert($ok['allowed'] && $ok['local_day']==='2026-10-25','local day at UTC date boundary');
$assert(!$policy->decide(null,$ctx,$now)['allowed'],'default denied');
foreach ([
    ['enabled'=>false],['enabled'=>1],['max_posts_per_day'=>2],['media_required'=>false],
    ['expires_epoch'=>$start->modify('+31 days')->getTimestamp()],['timezone'=>'invalid/tz'],
    ['activated_epoch'=>$now->getTimestamp()+1],['revision'=>'2'],
] as $patch) {
    $assert(!$policy->decide(array_replace($grant,$patch),$ctx,$now)['allowed'],'invalid grant '.json_encode($patch));
}
foreach ([
    ['connection_enabled'=>false],['native_permissions_verified'=>false],['scopes'=>['content.write']],
    ['site_identity'=>'other'],['connection_id'=>'smc_'.str_repeat('b',32)],['generation'=>5],
    ['principal_id'=>8],['timezone'=>'UTC'],['revision'=>3],['grant_id'=>'other'],
    ['operation'=>'content.update'],['post_type'=>'page'],['new_article_only'=>false],
    ['language'=>'en'],['category_id'=>10],['author_id'=>8],['reserved_day'=>'2026-10-24'],
] as $patch) {
    $assert(!$policy->decide($grant,array_replace($ctx,$patch),$now)['allowed'],'out-of-scope context '.json_encode($patch));
}
$assert(!$policy->decide($grant,$ctx,$start->modify('+30 days'))['allowed'],'expiry boundary denied');
$assert($policy->decide($grant,$ctx,$start->modify('+30 days')->modify('-1 second'))['allowed'],'calendar expiry respects DST');

// Deterministic database contract double. This is not a real concurrency test.
$db = new class {
    public int $insert_id=0;
    public array $rows=[];
    public bool $failRead=false;
    public bool $throwInsert=false;
    public function insert(string $table,array $row,array $formats): int|false {
        $this->insert_id=0;
        if ($this->throwInsert) { throw new RuntimeException('database unavailable'); }
        foreach ($this->rows as $stored) {
            if ($stored['site_key']===$row['site_key'] && ($stored['local_day']===$row['local_day'] || $stored['run_key']===$row['run_key'] || $stored['article_key']===$row['article_key'])) { return false; }
        }
        $this->insert_id=count($this->rows)+1;
        $this->rows[]=['id'=>$this->insert_id]+$row;
        return 1;
    }
    public function prepare(string $sql,string $site,string $run): array { return [$site,$run]; }
    public function get_row(array $key,string $format): ?array {
        if ($this->failRead) { return null; }
        foreach ($this->rows as $row) {
            if ($row['site_key']===$key[0] && $row['run_key']===$key[1]) { return $row; }
        }
        return null;
    }
};
$store=new RecurringEditorialReservationStore($db,'wp_sm_editorial');
$schema=$store->schema();
foreach (['UNIQUE KEY site_day (site_key, local_day)','UNIQUE KEY site_run (site_key, run_key)','UNIQUE KEY site_article (site_key, article_key)','ENGINE=InnoDB'] as $needle) {
    $assert(str_contains($schema,$needle),'required schema key '.$needle);
}
$d=static fn(string $s):string=>hash('sha256',$s);
$r=['site_key'=>$d('site'),'local_day'=>'2026-10-25','run_key'=>$d('run'),'article_key'=>$d('slug'),'plan_digest'=>$d('plan'),'grant_key'=>$d('grant'),'grant_revision'=>2,'created_epoch'=>$now->getTimestamp()];
$assert($store->reserve($r)['status']==='reserved','initial reservation');
$assert($store->reserve(array_replace($r,['created_epoch'=>$r['created_epoch']+1]))['status']==='readback_only','same run never resumes mutation');
$assert($store->reserve(array_replace($r,['plan_digest'=>$d('different')]))['status']==='reservation_conflict','same run different plan');
$assert($store->reserve(array_replace($r,['grant_revision'=>3]))['status']==='reservation_conflict','grant revision mismatch');
$assert($store->reserve(array_replace($r,['run_key'=>$d('other run'),'article_key'=>$d('other slug')]))['status']==='reservation_denied_or_uncertain','daily quota across grants');
$assert($store->reserve(array_replace($r,['local_day'=>'2026-10-26','run_key'=>$d('tomorrow')]))['status']==='reservation_denied_or_uncertain','same article on another day');
$assert($store->reserve(array_replace($r,['local_day'=>'2026-02-31']))['status']==='invalid_reservation','invalid date');
$assert($store->reserve($r+['post_id'=>1])['status']==='invalid_reservation','arbitrary target rejected');
$assert(count($db->rows)===1,'rejected calls never create another row');
$db->failRead=true;
$next=array_replace($r,['local_day'=>'2026-10-26','run_key'=>$d('next'),'article_key'=>$d('next article')]);
$assert($store->reserve($next)['status']==='reservation_denied_or_uncertain','ambiguous readback fails closed');
$db->failRead=false;
$assert($store->reserve($next)['status']==='readback_only','ambiguous reservation cannot execute again');
$db->throwInsert=true;
$assert($store->reserve($r)['status']==='reservation_denied_or_uncertain','storage exceptions fail closed');
try { new RecurringEditorialReservationStore($db,'bad;table'); $assert(false,'unsafe table accepted'); } catch (InvalidArgumentException) {}
echo "PASS: isolated recurring editorial policy and reservation contract (no live database)\n";
