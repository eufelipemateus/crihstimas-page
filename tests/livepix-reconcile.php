<?php
// Isolated SQLite + fake HTTP: no real LivePix account or transaction.
require __DIR__.'/livepix-world.php';
use Illuminate\Support\Facades\{DB,Artisan,Http};
use App\Services\LivePixDonationService;
use App\Http\Controllers\CampaignController;
use App\Services\LivePixClient;
use Illuminate\Http\Request;
config([
 'cache.default'=>'array','campaign.start'=>now()->subDay()->toIso8601String(),
 'campaign.end'=>now()->addDay()->toIso8601String(),
 'campaign.client_id'=>'fake-client','campaign.client_secret'=>'fake-secret',
 'campaign.user_id'=>'fake-account','campaign.livepix_auto_publish'=>true,
 'campaign.webhook_secret'=>str_repeat('x',32),
]);
function message(string $id, array $overrides=[]): array {
 return array_replace(['id'=>$id,'proof'=>'test-confirmed','username'=>'Test donor','message'=>'test message',
  'reference'=>'campaign-ref','amount'=>2500,'currency'=>'BRL','flagged'=>false,'createdAt'=>now()->toIso8601String()],$overrides);
}
Http::preventStrayRequests();
Http::fake([
 'https://oauth.livepix.gg/oauth2/token'=>Http::response(['access_token'=>'fake-token','expires_in'=>3600]),
 'https://api.livepix.gg/v2/account'=>Http::response(['data'=>['id'=>'fake-account','username'=>'eufelipemateus']]),
 'https://api.livepix.gg/v2/messages?*'=>Http::response(['data'=>[message('missing'),message('low',['amount'=>100]),message('outside',['createdAt'=>now()->subDays(3)->toIso8601String()])]]),
 'https://api.livepix.gg/v2/messages/webhook'=>Http::response(['data'=>message('webhook',['amount'=>1500])]),
]);
$count=DB::table('gifts')->count();
check(Artisan::call('natal:livepix-reconcile')===0,'dry-run reconciliation failed');
check(DB::table('gifts')->count()===$count,'dry-run inserted gifts');
check(Artisan::call('natal:livepix-reconcile',['--apply'=>true])!==0,'unscoped apply accepted');
check(Artisan::call('natal:livepix-reconcile',['--apply'=>true,'--reference'=>'campaign-ref'])===0,'scoped import failed');
check(DB::table('gifts')->count()===$count+1,'unexpected imported count');
$gift=DB::table('gifts')->where('external_id','missing')->first();
check(!$gift->approved&&(int)$gift->tier===2,'reconciliation must require moderation');
check(!DB::table('christmas_donation_commands')->where('gift_id',$gift->id)->exists(),'pending import queued');
check(Artisan::call('natal:livepix-reconcile',['--apply'=>true,'--reference'=>'campaign-ref'])===0,'repeat import failed');
check(DB::table('gifts')->count()===$count+1,'repeat import duplicated payment');
$controller=app(CampaignController::class);
$request=Request::create('/','POST',['userId'=>'fake-account','clientId'=>'fake-client','event'=>'new','resource'=>['id'=>'webhook','type'=>'message']]);
$response=$controller->livepix($request,str_repeat('x',32),app(LivePixClient::class));
check($response->getStatusCode()===200&&$response->getData(true)['accepted'],'webhook failed');
$webhook=DB::table('gifts')->where('external_id','webhook')->first();
check($webhook->approved&&DB::table('christmas_donation_commands')->where('gift_id',$webhook->id)->count()===1,'approved webhook not queued');
$response=$controller->livepix($request,str_repeat('x',32),app(LivePixClient::class));
check($response->getData(true)['duplicate'],'duplicate webhook not recognized');
$historical=gift('historical',true);
check(Artisan::call('christmas:backfill-approved')===0,'dry backfill failed');
check(!DB::table('christmas_donation_commands')->where('gift_id',$historical)->exists(),'dry backfill changed DB');
check(Artisan::call('christmas:backfill-approved',['--apply'=>true])===0,'backfill failed');
check(Artisan::call('christmas:backfill-approved',['--apply'=>true])===0,'repeat backfill failed');
check(DB::table('christmas_donation_commands')->where('gift_id',$historical)->count()===1,'backfill duplicated command');
echo "LivePix reconciliation and webhook regression checks passed\n";
