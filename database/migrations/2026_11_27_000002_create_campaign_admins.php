<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('campaign_admins',function(Blueprint $table){
   $table->id();
   $table->string('email',254)->unique();
   $table->string('password');
   $table->rememberToken();
   $table->timestamps();
  });
 }
 public function down():void {Schema::dropIfExists('campaign_admins');}
};
