<?php
namespace App\Services;
use App\Services\Christmas\DonationOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LivePixDonationService {
 // Only call with a message obtained via the authenticated LivePix API.
 public function ingest(string $id, mixed $m, bool $apply=true, bool $allowAutoPublish=true): string {
  if(!preg_match('/^[A-Za-z0-9_-]{1,191}$/D',$id)||!is_array($m)||($m['id']??null)!==$id
    ||!is_string($m['proof']??null)||trim($m['proof'])===''||!is_int($m['amount']??null)
    ||!is_string($m['currency']??null)||!is_string($m['createdAt']??null)||!is_string($m['username']??null)){
   throw new RuntimeException('Incomplete or unconfirmed message');
  }
  $date=CarbonImmutable::parse($m['createdAt']);
  $amount=$m['amount'];
  if($date->gt(now()->addMinutes(5)))throw new RuntimeException('Future payment date');
  if($m['currency']!=='BRL'||$amount<1500||$date->lt(CarbonImmutable::parse(config('campaign.start')))
    ||$date->gte(CarbonImmutable::parse(config('campaign.end'))))return 'ignored';
  $tier=1;
  foreach(config('campaign.tiers') as $minimum=>$level)if($amount>=$minimum)$tier=$level;
  if(!$apply)return DB::table('gifts')->where('source','livepix')->where('external_id',$id)->exists()?'duplicate':'candidate';
  $safe=($m['flagged']??true)===false;
  $approved=$allowAutoPublish&&$safe&&(bool)config('campaign.livepix_auto_publish');
  $message=$safe&&is_string($m['message']??null)?mb_substr(strip_tags($m['message']),0,500):null;
  return DB::transaction(function()use($id,$m,$message,$amount,$tier,$date,$approved){
   $inserted=DB::table('gifts')->insertOrIgnore([
    'source'=>'livepix','external_id'=>$id,'donor'=>mb_substr(strip_tags($m['username']),0,100),
    'message'=>$message,'amount'=>$amount,'tier'=>$tier,'approved'=>$approved,
    'received_at'=>$date->utc()->format('Y-m-d H:i:s'),'created_at'=>now(),'updated_at'=>now(),
   ]);
   if(!$inserted)return 'duplicate';
   if($approved){
    $giftId=DB::table('gifts')->where('source','livepix')->where('external_id',$id)->value('id');
    DonationOutbox::enqueue((int)$giftId);
   }
   return 'inserted';
  },3);
 }
}
