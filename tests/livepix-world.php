<?php
// Standalone regression test; uses a fresh in-memory DB, never the deployed campaign.
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{DB,Artisan};
use App\Services\Christmas\{DonationOutbox,SnapshotSigner};
use App\Services\ChristmasGameService;
config([
 'database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:',
 'app.key'=>'base64:'.base64_encode(random_bytes(32)),
 'christmas.signing_seed'=>base64_encode(random_bytes(32)),
 'christmas.enabled'=>true,'christmas.central_snapshot_enabled'=>true,
 'christmas.shared_scene_enabled'=>true,'christmas.shared_scene_equivalence_verified'=>true,
 'christmas.shared_physics_enabled'=>false,
]);
DB::purge('sqlite');
if (DB::connection()->getDatabaseName()!==':memory:') throw new RuntimeException('Unsafe database');
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
check(Artisan::call('migrate',['--force'=>true])===0,'migration failed');
function gift(string $id,bool $approved,string $source='livepix'): int {
 return DB::table('gifts')->insertGetId(['source'=>$source,'external_id'=>$id,'donor'=>'Private test name','message'=>'Private test message','amount'=>1500,'tier'=>1,'approved'=>$approved,'received_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
}
$a=gift('one',true);$b=gift('two',false);$c=gift('tiktok',true,'tiktok');
DB::transaction(function()use($a,$b,$c){DonationOutbox::enqueue($a);DonationOutbox::enqueue($a);DonationOutbox::enqueue($b);DonationOutbox::enqueue($c);});
check(DB::table('christmas_donation_commands')->count()===1,'duplicate, unapproved or foreign source enqueued');
$game=app(ChristmasGameService::class);
$snapshot=$game->advanceSnapshot();
check($snapshot['version']===1,'first gift not applied');
$firstSnapshot=$snapshot;
check($game->advanceSnapshot()['version']===1,'reward duplicated');
check($snapshot['view']['scene']['schema']>=13,'invalid shared scene schema');
check(isset($snapshot['view']['tree_effects']),'missing tree effects');
DB::transaction(function()use($b){DB::table('gifts')->where('id',$b)->update(['approved'=>true]);DonationOutbox::enqueue($b);DB::table('gifts')->where('id',$b)->update(['approved'=>false]);});
check($game->advanceSnapshot()['version']===1,'hidden gift applied');
DB::transaction(function()use($b){DB::table('gifts')->where('id',$b)->update(['approved'=>true]);DonationOutbox::enqueue($b);});
$snapshot=$game->advanceSnapshot();
check($snapshot['version']===2,'approved gift not applied');
check($game->advanceSnapshot()['version']===2,'reapproval duplicated reward');
$signer=app(SnapshotSigner::class);
$envelope=$signer->envelope($snapshot);
$payload=base64_decode($envelope['payload'],true);
$signature=base64_decode($envelope['signature'],true);
$key=base64_decode($signer->publicKey(),true);
check(sodium_crypto_sign_verify_detached($signature,SnapshotSigner::DOMAIN.$payload,$key),'invalid signature');
check(!sodium_crypto_sign_verify_detached($signature,"mundo-azul/christmas/snapshot/v1\n".$payload,$key),'cross-platform signature accepted');
check(!str_contains($payload,'Private test'),'private donor data exposed');
echo "LivePix world regression checks passed\n";

// Optional cross-runtime fixture. The key is randomly generated for this test only.
if ($export=getenv('LIVEPIX_TEST_FIXTURE')) {
 $fixture=['public_key'=>$signer->publicKey(),'wall_ms'=>now()->getTimestampMs(),'envelope'=>$envelope,'initial_envelope'=>$signer->envelope($firstSnapshot)];
 check(file_put_contents($export,json_encode($fixture,JSON_THROW_ON_ERROR))!==false,'could not export test fixture');
}
