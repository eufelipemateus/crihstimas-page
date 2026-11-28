<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CampaignController;
Route::prefix('natal-2026')->group(function(){
 Route::get('/gifts',[CampaignController::class,'index'])->middleware('throttle:120,1');
 Route::post('/tiktok',[CampaignController::class,'tiktok'])->middleware('throttle:120,1');
 Route::post('/livepix/{secret}',[CampaignController::class,'livepix'])->where('secret','[A-Za-z0-9_-]{32,128}')->middleware('throttle:240,1')->name('natal.livepix.webhook');
 Route::post('/gifts/{gift}/report',[\App\Http\Controllers\ModerationController::class,'report'])->whereNumber('gift')->middleware('throttle:8,1');
});
