<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Log};
use App\Services\LivePixClient;
use Throwable;
use Carbon\CarbonImmutable;
class CampaignController {
 private function matchSecret($expected,$actual):bool {return is_string($expected)&&strlen($expected)>=32&&is_string($actual)&&hash_equals($expected,$actual);}
 private function active($date):bool {return $date->gte(CarbonImmutable::parse(config('campaign.start')))&&$date->lt(CarbonImmutable::parse(config('campaign.end')));}
 private function store($source,$id,$donor,$message,$amount,$tier,$date,bool $approved=false):int {
 return DB::table('gifts')->insertOrIgnore(['source'=>$source,'external_id'=>$id,'donor'=>mb_substr(strip_tags($donor),0,100),'message'=>$message===null?null:mb_substr(strip_tags($message),0,500),'amount'=>$amount,'tier'=>$tier,'approved'=>$approved,'received_at'=>$date->utc()->format('Y-m-d H:i:s'),'created_at'=>now(),'updated_at'=>now()]);
 }
 public function index(Request $r){
 $after=$r->validate(['after'=>'nullable|integer|min:0'])['after']??0;
 $q=DB::table('gifts')->where('approved',true);
 $items=(clone $q)->where('id','>',$after)->orderBy('id')->limit(200)->get(['id','source','donor','message','amount','tier','message_hidden']);
 foreach($items as $item){if($item->message_hidden||now()->gte(CarbonImmutable::parse(config('campaign.end'))))$item->message=null;unset($item->message_hidden);}
 return response()->json(['gifts'=>$items,'count'=>(clone $q)->count(),'brl_cents'=>(clone $q)->where('source','livepix')->sum('amount'),'coins'=>(clone $q)->where('source','tiktok')->sum('amount')])->header('Cache-Control','no-store');
 }
 public function tiktok(Request $r){
 abort_unless($this->matchSecret(config('campaign.game_token'),$r->bearerToken()),401);
 $d=$r->validate(['event_id'=>'required|string|max:191','donor'=>'required|string|max:100','coins'=>'required|integer|min:1|max:100000000','occurred_at'=>'required|date']);
 $date=CarbonImmutable::parse($d['occurred_at']); abort_if($date->gt(now()->addMinutes(5)),422);
 if(!$this->active($date)||$d['coins']<=10000)return response()->json(['accepted'=>false]);
 $tier=match(true){$d['coins']>=50000=>10,$d['coins']>=30000=>9,$d['coins']>=20000=>8,default=>7};
 $this->store('tiktok',$d['event_id'],$d['donor'],null,$d['coins'],$tier,$date);
 return response()->json(['accepted'=>true]);
 }
 public function livepix(Request $r,string $secret,LivePixClient $client){
 abort_unless($this->matchSecret(config('campaign.webhook_secret'),$secret),404);
 $d=$r->validate(['userId'=>'required|string|max:191','clientId'=>'required|string|max:191','event'=>'required|string|max:32','resource.type'=>'required|string|max:32','resource.id'=>'required|string|max:191']);
 abort_unless(config('campaign.user_id')&&$d['userId']===config('campaign.user_id')&&$d['clientId']===config('campaign.client_id'),403);
 if($d['event']!=='new'||$d['resource']['type']!=='message')return response()->json(['received'=>true,'ignored'=>true]);
 $id=$d['resource']['id'];
 abort_unless(preg_match('/^[A-Za-z0-9_-]+$/D',$id),422);
 if(DB::table('gifts')->where('source','livepix')->where('external_id',$id)->exists())return response()->json(['received'=>true,'duplicate'=>true]);
 try {
  $m=$client->request('GET','messages/'.rawurlencode($id))->json('data');
  if(!is_array($m)||($m['id']??null)!==$id||!is_string($m['proof']??null)||trim($m['proof'])===''||!is_int($m['amount']??null)||!is_string($m['currency']??null)||!is_string($m['createdAt']??null)||!is_string($m['username']??null)){
   throw new \RuntimeException('Mensagem incompleta ou ainda não confirmada.');
  }
  $date=CarbonImmutable::parse($m['createdAt']); $amount=$m['amount'];
  if($date->gt(now()->addMinutes(5)))throw new \RuntimeException('Data futura.');
  if($m['currency']!=='BRL'||$amount<1500||!$this->active($date))return response()->json(['received'=>true,'ignored'=>true]);
  $tier=1;foreach(config('campaign.tiers') as $minimum=>$level)if($amount>=$minimum)$tier=$level;
  $safe=($m['flagged']??true)===false;
  $message=$safe&&is_string($m['message']??null)?$m['message']:null;
  $approved=$safe&&(bool)config('campaign.livepix_auto_publish');
  $inserted=DB::transaction(function()use($id,$m,$message,$amount,$tier,$date,$approved){
    $inserted=$this->store('livepix',$id,$m['username'],$message,$amount,$tier,$date,$approved);
    if($approved){
     $giftId=DB::table('gifts')->where('source','livepix')->where('external_id',$id)->lockForUpdate()->first();
     if($giftId)\App\Services\Christmas\DonationOutbox::enqueue((int)$giftId->id);
    }
    return $inserted;
   });
  return response()->json(['received'=>true,'accepted'=>true,'duplicate'=>!$inserted]);
 }catch(Throwable $e){
  // Sem corpo da requisição, comprovantes, tokens ou URL secreta nos logs.
  Log::warning('LivePix: falha temporária no processamento do webhook',['event_hash'=>hash('sha256',$id)]);
  return response()->json(['received'=>false,'retry'=>true],503);
 }
 }
}
