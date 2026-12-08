<?php
// Integration test against a disposable Redis service (explicit opt-in).
if (getenv('LIVEPIX_TEST_REDIS') !== '1') {
 fwrite(STDERR, "Set LIVEPIX_TEST_REDIS=1 only for a disposable Redis instance.\n");
 exit(1);
}
require __DIR__.'/livepix-world.php';
use Illuminate\Support\Facades\{Redis,DB};
use App\Services\Christmas\{SnapshotRepository,SnapshotPublisher};
config([
 'database.redis.client'=>'phpredis',
 'database.redis.options.prefix'=>'test:livepix:'.bin2hex(random_bytes(8)).':',
 'database.redis.christmas_sse'=>[
  'host'=>getenv('REDIS_HOST')?:'127.0.0.1',
  'port'=>(int)(getenv('REDIS_PORT')?:6379),
  'database'=>0,'persistent'=>false,'read_timeout'=>3,
 ],
 'christmas.snapshot_max_age_seconds'=>10,
]);
$repo=app(SnapshotRepository::class);
$publisher=app(SnapshotPublisher::class);
$prefix=config('database.redis.options.prefix').'livepix:christmas:sse:';
$keys=[$prefix.'latest',$prefix.'notifications'];
try {
 check($repo->latest()===null,'empty Redis must fail closed');
 check($publisher->publish(),'first publish failed');
 $first=$repo->latest();
 check(is_array($first),'published record missing');
 check($first['version']===2,'wrong world version');
 check(!$repo->publish(1,$first['server_ms']+1,$first['envelope']),'regressing version accepted');
 check(!$repo->publish(2,$first['server_ms']-1,$first['envelope']),'regressing clock accepted');
 check(!$repo->publish(2,$first['server_ms'],$first['envelope']),'duplicate accepted');
 usleep(1100000);
 check($publisher->publish(),'second publish failed');
 $second=$repo->latest();
 check($second['id']!==$first['id'],'snapshot id did not advance');
 check($second['version']===2,'clock tick replayed reward');
 $start=hrtime(true);
 $repo->waitForUpdate($first['cursor'],1000);
 check(hrtime(true)-$start<900000000,'notification cursor missed update');
 $raw=Redis::connection('christmas_sse')->client();
 // Simulate lost Redis delivery cache, not lost durable DB.
 $raw->rawCommand('DEL',...$keys);
 check($repo->latest()===null,'cache deletion not detected');
 check($publisher->publish(),'recovery publish failed');
 $recovered=$repo->latest();
 check($recovered['version']===2,'recovery replayed reward');
 check(DB::table('christmas_donation_commands')->whereNotNull('applied_version')->count()===2,'applied ledger changed');
 $raw=Redis::connection('christmas_sse')->client();
 $raw->rawCommand('DEL',...$keys);
 check($repo->publish(2,now()->getTimestampMs()-11000,$first['envelope']),'stale test setup failed');
 check($repo->latest()===null,'stale cache accepted');
 echo "LivePix Redis integration checks passed\n";
} finally {
 Redis::connection('christmas_sse')->client()->rawCommand('DEL',...$keys);
 $repo->disconnect();
}
