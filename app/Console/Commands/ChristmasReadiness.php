<?php
namespace App\Console\Commands;
use App\Services\Christmas\{SnapshotRepository,SnapshotSigner};
use App\Services\ChristmasGameService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Schema};
use Throwable;

final class ChristmasReadiness extends Command {
 protected $signature='christmas:readiness {--preflight : Check dependencies and bundle before activating game flags}';
 protected $description='Read-only game readiness check (no payment, migration or world advancement)';
 public function handle(SnapshotSigner $signer, SnapshotRepository $repository, ChristmasGameService $game): int {
  $preflight=(bool)$this->option('preflight');
  $failed=0;
  $check=function(string $name,callable $fn)use(&$failed){
   try{$ok=(bool)$fn();}catch(Throwable){$ok=false;}
   if($ok)$this->info('OK '.$name);else{$this->error('FAIL '.$name);++$failed;}
  };
  $check('PHP sodium',fn()=>extension_loaded('sodium'));
  $check('standalone Redis client',fn()=>extension_loaded('redis')||class_exists(\Predis\Client::class));
  $check('private signing key',fn()=>strlen(base64_decode($signer->publicKey(),true)?:'')===32);
  $check('HTTPS public URL',fn()=>parse_url((string)config('app.url'),PHP_URL_SCHEME)==='https'&&!config('christmas.allow_insecure_http'));
  $check('database world and outbox',fn()=>Schema::hasTable('christmas_donation_commands')&&DB::table('christmas_worlds')->where('id',1)->exists());
  $check('authoritative director remains disabled',fn()=>!config('christmas.shared_director_worker_enabled'));
  $check('artifact key and HTTPS mode',function()use($signer){
   $dir=public_path('christmas-game');
   foreach(['index.html','christmas.js','christmas_bg.wasm','SHA256SUMS','public-key.txt','allow-insecure-http.txt','source-revision.txt'] as $name){
    if(!is_file($dir.'/'.$name)||filesize($dir.'/'.$name)===0)return false;
   }
   return hash_equals($signer->publicKey(),trim(file_get_contents($dir.'/public-key.txt')))
    &&trim(file_get_contents($dir.'/allow-insecure-http.txt'))==='false';
  });
  $check('Redis connection',function(){
   $client=\Illuminate\Support\Facades\Redis::connection('christmas_sse');
   try{$ping=$client->ping();return $ping!==false&&$ping!==null;}finally{$client->disconnect();}
  });
  if(!$preflight){
   $check('game feature flags',fn()=>$game->enabled());
   $check('fresh signed snapshot / scheduler publication',function()use($repository,$signer){
    try {
     $record=$repository->latest();
     if(!$record)return false;
     $envelope=json_decode($record['envelope'],true,512,JSON_THROW_ON_ERROR);
     $payload=base64_decode($envelope['payload']??'',true);
     $signature=base64_decode($envelope['signature']??'',true);
     $key=base64_decode($signer->publicKey(),true);
     if($payload===false||$signature===false||$key===false||($envelope['protocol']??null)!==1)return false;
     if(!sodium_crypto_sign_verify_detached($signature,SnapshotSigner::DOMAIN.$payload,$key))return false;
     $snapshot=json_decode($payload,true,512,JSON_THROW_ON_ERROR);
     return ($snapshot['version']??null)===$record['version']
      &&($snapshot['view']['server_time_ms']??null)===$record['server_ms']
      &&($snapshot['view']['scene']['schema']??0)>=13;
    }finally{$repository->disconnect();}
   });
  }
  try{
   $pending=DB::table('christmas_donation_commands')->whereNull('applied_version')->count();
   $this->line('Unapplied donation commands: '.$pending.' (includes gifts waiting for capacity or moderation)');
  }catch(Throwable){}
  $this->warn('Verify trusted proxy headers, worker capacity, scheduler supervision and real payment separately.');
  return $failed===0?self::SUCCESS:self::FAILURE;
 }
}
