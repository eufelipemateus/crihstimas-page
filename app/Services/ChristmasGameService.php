<?php
namespace App\Services;
use App\Services\Christmas\{WorldRules,SharedSceneDirector,PhysicsCoordinator,SnapshotSigner};
use Illuminate\Support\Facades\DB;
final class ChristmasGameService {
 public function __construct(private readonly WorldRules $rules) {}
 public function enabled(): bool {
  return (bool)config('christmas.enabled') && (bool)config('christmas.central_snapshot_enabled')
    && (bool)config('christmas.shared_scene_equivalence_verified') && SharedSceneDirector::enabled();
 }
 public function advanceSnapshot(): array {
  abort_unless($this->enabled(),503);
  app(SnapshotSigner::class)->publicKey();
  return DB::transaction(function(){
   $row=DB::table('christmas_worlds')->where('id',1)->lockForUpdate()->first()
    ?? throw new \RuntimeException('Christmas world missing');
   $now=now()->getTimestampMs();
   $world=$this->rules->load($row->world,$now);
   $this->rules->advance($world,$now);
   $version=(int)$row->version;
   // Single world writer. Lock gifts before commands, matching moderation's order.
   $commands=DB::table('christmas_donation_commands')->whereNull('applied_version')
    ->whereExists(function($q){$q->selectRaw('1')->from('gifts')->whereColumn('gifts.id','christmas_donation_commands.gift_id')->where('approved',true);})
    ->when($world['friendship_ready_at_ms']>$now,fn($q)=>$q->where('gift_code','<>','friendship_bond'))
    ->orderBy('id')->limit(100)->get();
   $applied=0;
   foreach($commands as $candidate){
    if($applied>=20) break;
    $gift=DB::table('gifts')->where('id',$candidate->gift_id)->lockForUpdate()->first();
    if (!$gift || !$gift->approved || $gift->source!=='livepix') continue;
    $command=DB::table('christmas_donation_commands')->where('id',$candidate->id)->lockForUpdate()->first();
    if (!$command || $command->applied_version!==null) continue;
    $code=$command->gift_code;
    if (!$this->rules->available($code)) throw new \RuntimeException('Unsupported gift: '.$code);
    if ($code==='friendship_bond' && $world['friendship_ready_at_ms']>$now) continue;
    if (!$this->rules->acceptsPresentation($world,$code,1)) continue;
    // Per-contribution pseudonym: no donor name, message, receipt or payment ID in public snapshots.
    $sender='livepix-'.substr(hash_hmac('sha256',(string)$gift->id,(string)config('app.key')),0,16);
    $this->rules->gift($world,$code,$now,++$version,$sender,1,deferPresentation:true);
    // Only signals explicitly supported by the shared worker are recorded; no I/O here.
    app(\App\Services\Christmas\DirectorCoordinator::class)->recordPurchaseCommands([$code=>1],$now,$sender,'livepix:'.$command->id);
    DB::table('christmas_donation_commands')->where('id',$command->id)->update(['applied_version'=>$version,'updated_at'=>now()]);
    ++$applied;
   }
   DB::table('christmas_worlds')->where('id',1)->update(['world'=>json_encode($world,JSON_THROW_ON_ERROR),'version'=>$version]);
   $snapshot=$this->rules->snapshot($world,$version);
   // Publish only the actual campaign's seven financial tiers; other IDs remain internal scene rules.
   $codes=array_values(config('christmas.livepix_tiers'));
   $snapshot['catalog']=array_values(array_filter($snapshot['catalog'],fn($item)=>in_array($item['id'],$codes,true)));
   $prices=array_flip(config('christmas.livepix_tiers'));
   $thresholds=array_flip(config('campaign.tiers'));
   foreach($snapshot['catalog'] as &$item){$item['price']=$thresholds[$prices[$item['id']]];}
   unset($item);
   $physical=app(PhysicsCoordinator::class)->latest();
   if($physical!==null)$snapshot['view']['physical']=$physical;
   return $snapshot;
  },3);
 }
}
