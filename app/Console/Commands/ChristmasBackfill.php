<?php
namespace App\Console\Commands;
use App\Services\Christmas\DonationOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;
final class ChristmasBackfill extends Command {
 protected $signature='christmas:backfill-approved {--apply : Queue existing approved LivePix gifts} {--limit=100 : Maximum gifts per invocation}';
 protected $description='Audit historical approved LivePix gifts missing a game command';
 public function handle(): int {
  $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000]]);
  if($limit===false)return self::FAILURE;
  $start=CarbonImmutable::parse(config('campaign.start'))->utc()->format('Y-m-d H:i:s');
  $end=CarbonImmutable::parse(config('campaign.end'))->utc()->format('Y-m-d H:i:s');
  $query=DB::table('gifts')->where('source','livepix')->where('approved',true)->where('amount','>=',1500)
    ->where('received_at','>=',$start)->where('received_at','<',$end)
    ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('christmas_donation_commands')->whereColumn('gift_id','gifts.id'));
  $count=(clone $query)->count();
  $this->info('Eligible historical gifts: '.$count);
  if(!$this->option('apply'))return self::SUCCESS;
  $queued=0;
  foreach($query->orderBy('id')->limit($limit)->pluck('id') as $id){
   DB::transaction(function()use($id,&$queued){
    $gift=DB::table('gifts')->where('id',$id)->lockForUpdate()->first();
    if(!$gift||!$gift->approved||$gift->source!=='livepix')return;
    DonationOutbox::enqueue((int)$id);++$queued;
   },3);
  }
  $this->info('Reviewed/queued: '.$queued.'; normal publisher applies rewards, not this command.');
  return self::SUCCESS;
 }
}
