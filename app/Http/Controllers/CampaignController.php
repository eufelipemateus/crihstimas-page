<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Http,Cache};
use Carbon\CarbonImmutable;
class CampaignController {
 private function matchSecret($expected,$actual):bool {return is_string($expected)&&strlen($expected)>=32&&is_string($actual)&&hash_equals($expected,$actual);}
 private function active($date):bool {return $date->gte(CarbonImmutable::parse(config('campaign.start')))&&$date->lt(CarbonImmutable::parse(config('campaign.end')));}
 private function store($source,$id,$donor,$message,$amount,$tier,$date):void {
 DB::table('gifts')->insertOrIgnore(['source'=>$source,'external_id'=>$id,'donor'=>mb_substr(strip_tags($donor),0,100),'message'=>$message===null?null:mb_substr(strip_tags($message),0,500),'amount'=>$amount,'tier'=>$tier,'approved'=>false,'received_at'=>$date->utc()->format('Y-m-d H:i:s'),'created_at'=>now(),'updated_at'=>now()]);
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
 private function token():string {
 return Cache::lock('livepix-token-lock',20)->block(10,function(){
 if($token=Cache::get('livepix-token'))return $token;
 $token=Http::asForm()->timeout(10)->post('https://oauth.livepix.gg/oauth2/token',['grant_type'=>'client_credentials','client_id'=>config('campaign.client_id'),'client_secret'=>config('campaign.client_secret'),'scope'=>config('campaign.scope')])->throw()->json();
 Cache::put('livepix-token',$token['access_token'],max(1,(int)$token['expires_in']-60));return $token['access_token'];});
 }
 public function livepix(Request $r,string $secret){
 abort_unless($this->matchSecret(config('campaign.webhook_secret'),$secret),404);
 abort_unless(config('campaign.user_id')&&$r->input('userId')===config('campaign.user_id')&&$r->input('clientId')===config('campaign.client_id'),403);
 if($r->input('event')!=='new'||$r->input('resource.type')!=='message')return response()->json(['ignored'=>true]);
 $id=$r->validate(['resource.id'=>'required|string|max:191'])['resource']['id'];
 abort_unless(preg_match('/^[A-Za-z0-9_-]+$/D',$id),422);
 $d=Http::withToken($this->token())->timeout(10)->get('https://api.livepix.gg/v2/messages/'.rawurlencode($id))->throw()->json('data');
 abort_unless(is_array($d)&&($d['id']??null)===$id&&isset($d['createdAt'],$d['amount'],$d['currency'],$d['username'])&&!empty($d['proof']),502);
 $date=CarbonImmutable::parse($d['createdAt']);$amount=(int)$d['amount'];
 if($d['currency']!=='BRL'||$amount<1500||!$this->active($date))return response()->json(['ignored'=>true]);
 $tier=1;foreach(config('campaign.tiers') as $minimum=>$level)if($amount>=$minimum)$tier=$level;
 $this->store('livepix',$id,$d['username'],($d['flagged']??true)?null:($d['message']??null),$amount,$tier,$date);
 return response()->json(['accepted'=>true]);
 }
}
