<?php
namespace App\Console\Commands;
use App\Services\{LivePixClient,LivePixDonationService};
use Illuminate\Console\Command;
use Throwable;
final class LivePixReconcile extends Command {
 protected $signature='natal:livepix-reconcile {--apply : Import missing payments as pending moderation} {--reference= : Restrict API results to a known campaign reference} {--all-account-messages : Explicitly accept account-wide campaign-window matching} {--pages=10 : Maximum pages (1 to 100)} {--start-page=1 : First page}';
 protected $description='Audit or reconcile missing confirmed LivePix messages without replaying existing gifts';
 public function handle(LivePixClient $client,LivePixDonationService $donations): int {
  $apply=(bool)$this->option('apply');
  $reference=(string)$this->option('reference');
  if($apply&&$reference===''&&!$this->option('all-account-messages')){
   $this->error('Import requires --reference or explicit --all-account-messages.');return self::FAILURE;
  }
  $pages=filter_var($this->option('pages'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
  $start=filter_var($this->option('start-page'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
  if($pages===false||$start===false){$this->error('Invalid page bounds');return self::FAILURE;}
  $counts=['candidate'=>0,'inserted'=>0,'duplicate'=>0,'ignored'=>0,'invalid'=>0];
  $complete=false;
  $page=$start;
  try {
   $account=$client->request('GET','account')->json('data');
   if(!is_array($account)||!is_string($account['id']??null)||$account['id']!==config('campaign.user_id')
     ||($account['username']??null)!=='eufelipemateus')throw new \RuntimeException('Unexpected account');
   for(;$page<$start+$pages;$page++){
    $query=['page'=>$page,'limit'=>100,'currency'=>'BRL'];
    if($reference!=='')$query['reference']=$reference;
    $rows=$client->request('GET','messages',$query)->json('data');
    if(!is_array($rows)||!array_is_list($rows)||count($rows)>100)throw new \RuntimeException('Invalid message list');
    foreach($rows as $m){
     if(!is_array($m)||!is_string($m['id']??null)||($reference!==''&&($m['reference']??null)!==$reference)){
      ++$counts['invalid'];continue;
     }
     // Invalid API records are counted; DB failures abort rather than being silently skipped.
     try {
      $result=$donations->ingest($m['id'],$m,false,false);
     }catch(\RuntimeException|\InvalidArgumentException $e){if($e instanceof \Illuminate\Database\QueryException)throw $e;++$counts['invalid'];continue;}
     if($apply&&$result==='candidate')$result=$donations->ingest($m['id'],$m,true,false);
     ++$counts[$result];
    }
    if(count($rows)<100){$complete=true;break;}
   }
  }catch(Throwable $e){$this->error('Reconciliation interrupted; safe to rerun. No private data displayed.');$this->line(json_encode($counts));return self::FAILURE;}
  $this->line(($apply?'IMPORT (pending moderation)':'DRY RUN').' '.json_encode($counts));
  if(!$complete)$this->warn('Page limit reached. Continue with --start-page='.$page.'; repeat scans because pagination can shift.');
  return $counts['invalid']===0&&$complete?self::SUCCESS:self::FAILURE;
 }
}
