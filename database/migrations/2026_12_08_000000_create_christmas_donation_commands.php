<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('christmas_donation_commands',function(Blueprint $t){
   $t->id(); $t->foreignId('gift_id')->unique()->constrained('gifts');
   $t->string('gift_code',64); $t->unsignedSmallInteger('catalog_version')->default(1);
   $t->unsignedBigInteger('applied_version')->nullable(); $t->timestamps();
   $t->index(['applied_version','id']);
  });
 }
 public function down(): void { Schema::dropIfExists('christmas_donation_commands'); }
};
