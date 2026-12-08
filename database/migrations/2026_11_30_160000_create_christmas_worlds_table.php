<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('christmas_worlds', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->json('world')->nullable();
            $table->unsignedBigInteger('version')->default(0);
        });

        DB::table('christmas_worlds')->insert(['id' => 1, 'world' => null, 'version' => 0]);
    }
};
