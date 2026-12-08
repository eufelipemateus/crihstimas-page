<?php
// Synthetic staging qualification, never writes to campaign data.
require __DIR__.'/livepix-world.php';
use App\Services\Christmas\{DirectorCoordinator,DirectorOutboxConsumer,DirectorCheckpointRepository,DirectorObservationRepository,SharedSceneDirector};
use Illuminate\Support\Facades\DB;
$binary=getenv('LIVEPIX_TEST_DIRECTOR');
if(!$binary||!is_executable($binary))throw new RuntimeException('Set LIVEPIX_TEST_DIRECTOR to the built private Rust worker');
config(['christmas.shared_director_shadow_enabled'=>true,'christmas.shared_director_worker_enabled'=>false,'christmas.director_worker_binary'=>$binary]);
$coordinator=app(DirectorCoordinator::class);
$fixture=json_decode(file_get_contents(__DIR__.'/fixtures/christmas/director-joint-combos.json'),true,512,JSON_THROW_ON_ERROR);
check($fixture['protocol_version']===1,'unknown fixture');
foreach($fixture['cases'] as $case){
 $php=SharedSceneDirector::initial();
 $commands=[];
 foreach($case['events'] as $i=>$event){
  $gift=match($event['signal']){'saci_heist'=>'saci_mischief','donut_heist'=>'donut','fairy_flight'=>'fairy_dust'};
  SharedSceneDirector::enqueue($php,$gift,$i+1,$event['at_ms'],$event['sender'],$event['quantity']);
  $commands[]=['op'=>'receive','command_id'=>$i+1,'gift'=>$event['signal'],'count'=>$event['quantity'],'now_ms'=>$event['at_ms'],'user'=>$event['sender']];
 }
 $joint=array_values(array_filter($php['pending'],fn($e)=>in_array($e['kind'],['saci_guard','saci_duel'],true)));
 $expected=$case['expected'];
 check(count($joint)===$expected['pending_count']&&($joint[0]['kind']??null)===$expected['php_kind'],$case['name'].' PHP parity');
 check(($php['active']['kind']??null)===$expected['active_kind'],$case['name'].' PHP active');
 $rust=$coordinator->run(null,$commands);
 $pending=array_values(array_filter($rust['state']['pending'],fn($e)=>in_array($e[0]??null,['guard','duel'],true)));
 check(count($pending)===$expected['pending_count']&&($pending[0][0]??null)===$expected['master_scene'],$case['name'].' Rust parity');
 check($rust['state']['active']===null,$case['name'].' Rust active');
 $retry=$coordinator->run($rust,$commands);
 check($retry===$rust,$case['name'].' restore/retry changed checkpoint');
}
$world=DB::table('christmas_worlds')->where('id',1)->value('world');
DB::transaction(function()use($coordinator){
 check($coordinator->recordPurchaseCommands(['saci_mischief'=>1],1000,'fixture','synthetic-1'),'first command not recorded');
 check(!$coordinator->recordPurchaseCommands(['saci_mischief'=>1],1000,'fixture','synthetic-1'),'duplicate recorded');
 check($coordinator->recordPurchaseCommands(['fairy_dust'=>1],1100,'fixture','synthetic-2'),'second command not recorded');
 check(!$coordinator->recordPurchaseCommands(['light_flash'=>1],1200,'fixture','unsupported'),'unsupported signal recorded');
});
$consumer=app(DirectorOutboxConsumer::class);
check($consumer->consume(1)===1,'first shadow batch failed');
check($consumer->consume(1)===1,'second shadow batch failed');
check($consumer->consume()===0,'processed command replayed');
check(app(DirectorObservationRepository::class)->latestCheckpoint()['command_cursor']===2,'shadow cursor not restored');
check(app(DirectorCheckpointRepository::class)->latest()===null,'shadow promoted itself');
check(DB::table('christmas_worlds')->where('id',1)->value('world')===$world,'shadow mutated world');
config(['christmas.shared_director_worker_enabled'=>true]);
check(!$coordinator->enabled(),'authoritative worker enabled prematurely');
try {$consumer->consume();throw new RuntimeException('authority not blocked');}catch(InvalidArgumentException $expected){}
echo "Private director: four normalized combos, restore, idempotent shadow outbox and authority guard passed\n";
