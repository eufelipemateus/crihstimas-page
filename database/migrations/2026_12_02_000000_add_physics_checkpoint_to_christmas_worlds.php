<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('christmas_worlds', function (Blueprint $table): void {
            $table->json('physics_checkpoint')->nullable();
            $table->unsignedBigInteger('physics_tick')->default(0);
            $table->unsignedBigInteger('physics_revision')->default(0);
            $table->string('physics_hash', 24)->nullable();
        });
    }
};
