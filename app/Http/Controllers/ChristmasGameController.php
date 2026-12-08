<?php
namespace App\Http\Controllers;
use App\Services\Christmas\{SnapshotRepository,SnapshotStream};
use App\Services\ChristmasGameService;
use Illuminate\Http\Request;
final class ChristmasGameController {
 private function requireReady(Request $request, ChristmasGameService $game): void {
  abort_unless($game->enabled(),503);
  abort_unless($request->isSecure() || (app()->environment('local','testing') && config('christmas.allow_insecure_http')),403);
 }
 public function show(Request $request, ChristmasGameService $game) {
  $this->requireReady($request,$game);
  return view('christmas-game');
 }
 public function state(Request $request, ChristmasGameService $game, SnapshotRepository $repository) {
  $this->requireReady($request,$game);
  try {
   $record=$repository->latest();
   abort_unless($record,503);
   return response($record['envelope'],200,['Content-Type'=>'application/json','Cache-Control'=>'no-store']);
  } finally {$repository->disconnect();}
 }
 public function events(Request $request, ChristmasGameService $game, SnapshotStream $stream) {
  $this->requireReady($request,$game);
  return $stream->response();
 }
}
