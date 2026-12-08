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

// Exercise the actual public Laravel HTTP routes in a separate local process.
// Readers use only the Redis cache: the child has no persistent database.
function checkHttpReaders(SnapshotRepository $repo, array $record): void {
 $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
 check(is_resource($socket),'could not allocate local HTTP port');
 $address=stream_socket_get_name($socket,false);
 fclose($socket);
 $env=array_replace(getenv(),[
  'APP_ENV'=>'testing','APP_DEBUG'=>'false','APP_KEY'=>'base64:'.base64_encode(random_bytes(32)),
  'APP_URL'=>'http://'.$address,'DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:',
  'SESSION_DRIVER'=>'array','CACHE_STORE'=>'array','LOG_CHANNEL'=>'stderr',
  'CHRISTMAS_ENABLED'=>'true','CHRISTMAS_CENTRAL_SNAPSHOT_ENABLED'=>'true',
  'CHRISTMAS_SHARED_SCENE_ENABLED'=>'true','CHRISTMAS_SHARED_SCENE_EQUIVALENCE_VERIFIED'=>'true',
  'CHRISTMAS_ALLOW_INSECURE_HTTP'=>'true','CHRISTMAS_SSE_SECONDS'=>'0',
  'CHRISTMAS_SNAPSHOT_MAX_AGE_SECONDS'=>'60',
  'REDIS_CLIENT'=>'phpredis','REDIS_PREFIX'=>config('database.redis.options.prefix'),
  'REDIS_HOST'=>getenv('REDIS_HOST')?:'127.0.0.1',
  'REDIS_PORT'=>getenv('REDIS_PORT')?:'6379','REDIS_DB'=>'0',
 ]);
 unset($env['REDIS_URL'],$env['REDIS_PASSWORD'],$env['APP_CONFIG_CACHE'],$env['PHP_CLI_SERVER_WORKERS']);
 $log=tempnam(sys_get_temp_dir(),'livepix-http-');
 $process=proc_open([PHP_BINARY,'-S',$address,'-t','public','public/index.php'],
  [0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__),$env);
 check(is_resource($process),'HTTP test server failed to start');
 fclose($pipes[0]);
 try {
  $ready=false;
  for($i=0;$i<100;$i++){
   $conn=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
   if($conn){fclose($conn);$ready=true;break;}
   if(!proc_get_status($process)['running'])break;
   usleep(50000);
  }
  check($ready,'HTTP test server not ready');
  $get=function(string $path)use($address): array {
   $context=stream_context_create(['http'=>['timeout'=>4,'ignore_errors'=>true,'header'=>"Accept: */*\r\nConnection: close\r\n"]]);
   $body=file_get_contents('http://'.$address.$path,false,$context);
   return [$body,$http_response_header??[]];
  };
  [$state,$headers]=$get('/natal-2026/state');
  check(str_contains($headers[0]??'','200'),'state HTTP failed');
  check($state===$record['envelope'],'state route changed signed payload');
  [$one,$headers]=$get('/natal-2026/events');
  [$two,$headers2]=$get('/natal-2026/events');
  check(str_contains($headers[0]??'','200')&&str_contains($headers2[0]??'','200'),'SSE HTTP failed');
  check(str_contains(strtolower(implode("\n",$headers)),'content-type: text/event-stream'),'wrong SSE content type');
  $event="id: ".$record['id']."\nevent: state\ndata: ".$record['envelope']."\n\n";
  check(str_contains($one,$event)&&str_contains($two,$event),'readers received different or invalid state');
  check(str_contains($one,"event: reconnect\n"),'bounded SSE did not reconnect');
  // Bounded local burst: exercise ten concurrent HTTP readers without changing production throttle settings.
  $cmd=['python3',dirname(__DIR__).'/scripts/livepix-sse-load.py','http://'.$address,'--clients','10','--hold-seconds','0','--same-id','--expected-version',(string)$record['version']];
  $probe=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$probePipes);
  check(is_resource($probe),'capacity probe not started');
  fclose($probePipes[0]);
  $out=stream_get_contents($probePipes[1]);$err=stream_get_contents($probePipes[2]);
  fclose($probePipes[1]);fclose($probePipes[2]);
  $exit=proc_close($probe);
  echo $out;
  check($exit===0,'local ten-reader probe failed: '.$err);
  check($repo->latest()['id']===$record['id'],'HTTP readers advanced the world');
  echo "LivePix HTTP state and SSE reader checks passed\n";
 } finally {
  proc_terminate($process);
  proc_close($process);
  @unlink($log);
 }
}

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
 checkHttpReaders($repo,$recovered);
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
