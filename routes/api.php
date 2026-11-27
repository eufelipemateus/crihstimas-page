<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CampaignController;
Route::prefix('natal-2026')->group(function(){
 Route::get('/gifts',[CampaignController::class,'index'])->middleware('throttle:120,1');
 Route::post('/tiktok',[CampaignController::class,'tiktok'])->middleware('throttle:120,1');
 Route::post('/livepix/{secret}',[CampaignController::class,'livepix'])->middleware('throttle:120,1');
 Route::post('/gifts/{gift}/report',[\App\Http\Controllers\ModerationController::class,'report'])->whereNumber('gift')->middleware('throttle:8,1');
 Route::get('/admin/gifts',[\App\Http\Controllers\ModerationController::class,'index'])->middleware('throttle:30,1');
 Route::patch('/admin/gifts/{gift}',[\App\Http\Controllers\ModerationController::class,'update'])->whereNumber('gift')->middleware('throttle:30,1');
});
