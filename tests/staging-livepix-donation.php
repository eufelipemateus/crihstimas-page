<?php
// Explicit local staging fixture. No LivePix HTTP call, no real financial operation.
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Services\LivePixDonationService;
if(!app()->environment('testing')||getenv('CHRISTMAS_STAGING_FIXTURES')!=='true'
 ||DB::connection()->getDatabaseName()!=='natal_livepix_staging'||config('database.connections.mysql.host')!=='mysql'){
 fwrite(STDERR,"Refusing fixture outside isolated Docker staging.\n");exit(1);
}
if(($argv[1]??'')!=='--apply'){fwrite(STDERR,"Explicit --apply required.\n");exit(1);}
config(['campaign.start'=>now()->subDay()->toIso8601String(),'campaign.end'=>now()->addDay()->toIso8601String(),'campaign.livepix_auto_publish'=>true]);
foreach(config('campaign.tiers') as $amount=>$tier){
 $id='staging-fixture-tier-'.$tier;
 $result=app(LivePixDonationService::class)->ingest($id,[
  'id'=>$id,'proof'=>'synthetic-local-test','amount'=>$amount,'currency'=>'BRL',
  'createdAt'=>now()->toIso8601String(),'username'=>'Apoiador de teste','flagged'=>false,
  'message'=>'Simulação local, não é pagamento',
 ]);
 echo 'Tier '.$tier.': '.$result.PHP_EOL;
}
