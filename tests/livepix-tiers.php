<?php
require __DIR__.'/livepix-world.php';
use Illuminate\Support\Facades\DB;
use App\Services\Christmas\DonationOutbox;
use App\Services\LivePixDonationService;
use Carbon\CarbonImmutable;
config(['campaign.start'=>now()->subDay()->toIso8601String(),'campaign.end'=>now()->addDay()->toIso8601String(),'campaign.livepix_auto_publish'=>true,'christmas.ambient_chance_per_mille'=>0]);
$clock=CarbonImmutable::now();
\Illuminate\Support\Carbon::setTestNow($clock);
$service=app(LivePixDonationService::class);
$tiers=config('campaign.tiers');
$codes=config('christmas.livepix_tiers');
foreach($tiers as $amount=>$tier){
 $id='tier-'.$tier;
 $m=['id'=>$id,'proof'=>'fixture','amount'=>$amount,'currency'=>'BRL','createdAt'=>$clock->toIso8601String(),'username'=>'Private test','flagged'=>false,'message'=>'Private test'];
 check($service->ingest($id,$m)==='inserted','tier not ingested');
 check($service->ingest($id,$m)==='duplicate','tier duplicated');
 $row=DB::table('gifts')->where('external_id',$id)->first();
 check((int)$row->tier===$tier,'wrong tier');
 check(DB::table('christmas_donation_commands')->where('gift_id',$row->id)->value('gift_code')===$codes[$tier],'wrong gift code');
}
$snapshot=$game->advanceSnapshot();
check($snapshot['version']===9,'not all seven tiers applied');
check(count($snapshot['catalog'])===7,'noncampaign gifts leaked in catalog');
$catalog=array_column($snapshot['catalog'],'price','id');
foreach($tiers as $amount=>$tier)check($catalog[$codes[$tier]]===$amount,'incorrect public price');
check($game->advanceSnapshot()['version']===9,'tier replay duplicated reward');
// Queue a large friendship backlog, then a light. The cooldown must not starve other tiers.
for($i=0;$i<105;$i++){
 $id=gift('cooldown-'.$i,true);
 DB::transaction(function()use($id){DB::table('gifts')->where('id',$id)->update(['tier'=>2,'amount'=>2500]);DonationOutbox::enqueue($id);});
}
$id=gift('unblocked-light',true);
DB::transaction(fn()=>DonationOutbox::enqueue($id));
check($game->advanceSnapshot()['version']===10,'cooldown starved other tiers');
check(DB::table('christmas_donation_commands')->whereNull('applied_version')->count()===105,'cooldown discarded paid gifts');
\Illuminate\Support\Carbon::setTestNow($clock->addHour()->addSecond());
check($game->advanceSnapshot()['version']===11,'friendship not released after cooldown');
check(DB::table('christmas_donation_commands')->whereNull('applied_version')->count()===104,'cooldown backlog corrupted');
\Illuminate\Support\Carbon::setTestNow();
echo "All seven LivePix tiers, catalog, deduplication and cooldown fairness passed\n";
