<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('christmas_director_observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('command_cursor')->unique();
            $table->unsignedBigInteger('first_command_id');
            $table->unsignedBigInteger('last_command_id');
            $table->unsignedBigInteger('revision');
            $table->string('state_hash', 24);
            $table->json('checkpoint');
            $table->string('comparison_status', 24)->default('not_compared')->index();
            $table->json('comparison')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('christmas_director_observations');
    }
};
