<?php
namespace App\Services\Christmas;
use Illuminate\Support\Facades\DB;
final class DonationOutbox {
 // Caller holds gift lock / transaction. Unique gift_id prevents reapproval or retry from repeating a reward.
 public static function enqueue(int $giftId): void {
  $gift=DB::table('gifts')->where('id',$giftId)->first();
  if (!$gift || !$gift->approved || $gift->source!=='livepix') return;
  $code=config('christmas.livepix_tiers')[(int)$gift->tier]??null;
  if (!$code) throw new \RuntimeException('Unknown LivePix tier');
  DB::table('christmas_donation_commands')->insertOrIgnore([
   'gift_id'=>$giftId,'gift_code'=>$code,'catalog_version'=>1,
   'created_at'=>now(),'updated_at'=>now(),
  ]);
 }
}
