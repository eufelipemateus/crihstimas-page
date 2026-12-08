<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\{AdminAuthController,ModerationController};
Route::view('/natal-2026','tree');
Route::prefix('natal-2026/admin')->group(function(){
 Route::get('/login',[AdminAuthController::class,'show'])->name('login');
 Route::post('/login',[AdminAuthController::class,'login'])->middleware('throttle:5,1')->name('natal.admin.login');
 Route::middleware(['auth','auth.session'])->group(function(){
  Route::get('/',[AdminAuthController::class,'dashboard'])->name('natal.admin.dashboard');
  Route::post('/logout',[AdminAuthController::class,'logout'])->name('natal.admin.logout');
  Route::get('/gifts',[ModerationController::class,'index'])->middleware('throttle:30,1')->name('natal.admin.gifts');
  Route::patch('/gifts/{gift}',[ModerationController::class,'update'])->whereNumber('gift')->middleware('throttle:30,1');
 });
});

Route::get('/natal-2026/jogo',[\App\Http\Controllers\ChristmasGameController::class,'show']);
Route::get('/natal-2026/state',[\App\Http\Controllers\ChristmasGameController::class,'state'])->middleware('throttle:60,1');
Route::get('/natal-2026/events',[\App\Http\Controllers\ChristmasGameController::class,'events'])->middleware('throttle:60,1');
