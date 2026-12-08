<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Services\Christmas\SnapshotPublisher;
use App\Services\ChristmasGameService;
final class ChristmasPublish extends Command {
 protected $signature='christmas:publish';
 protected $description='Advance and publish the shared Christmas world';
 public function handle(ChristmasGameService $game,SnapshotPublisher $publisher): int {
  if($game->enabled())$publisher->publish();
  return self::SUCCESS;
 }
}
