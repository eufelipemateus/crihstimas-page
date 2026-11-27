<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::table('gifts',function(Blueprint $t){$t->boolean('message_hidden')->default(false);});
  Schema::create('gift_reports',function(Blueprint $t){$t->id();$t->foreignId('gift_id')->constrained('gifts')->cascadeOnDelete();$t->string('reason',32);$t->string('reporter_hash',64);$t->string('status',16)->default('pending');$t->timestamps();$t->unique(['gift_id','reporter_hash']);$t->index(['status','gift_id']);});
 }
 public function down():void {Schema::dropIfExists('gift_reports');Schema::table('gifts',fn(Blueprint $t)=>$t->dropColumn('message_hidden'));}
};
