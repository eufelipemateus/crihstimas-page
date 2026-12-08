<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('christmas_worlds', function (Blueprint $table): void {
            $table->json('director_checkpoint')->nullable();
            $table->unsignedBigInteger('director_time_ms')->nullable();
            $table->unsignedBigInteger('director_revision')->default(0);
            $table->string('director_hash', 24)->nullable();
        });
    }
};
