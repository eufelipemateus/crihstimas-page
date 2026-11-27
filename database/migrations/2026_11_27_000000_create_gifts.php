<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {Schema::create('gifts',function(Blueprint $t){$t->id();$t->string('source',16);$t->string('external_id',191);$t->string('donor',100);$t->text('message')->nullable();$t->unsignedBigInteger('amount');$t->unsignedTinyInteger('tier');$t->boolean('approved')->default(false);$t->dateTime('received_at');$t->timestamps();$t->unique(['source','external_id']);$t->index(['approved','id']);});}
 public function down():void {Schema::dropIfExists('gifts');}
};
