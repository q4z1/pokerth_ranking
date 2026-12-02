<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permanent co-table pair aggregates of archived (finished, immutable)
 * seasons for the collusion detector. Built once per season on first use;
 * only the seasons the ring list reads are kept (App\Services\CollusionDetector).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collusion_pair_archive', function (Blueprint $table) {
            $table->string('season', 16);
            $table->unsignedInteger('p1');
            $table->unsignedInteger('p2');
            $table->unsignedInteger('tables');
            $table->dateTime('last_seen')->nullable();
            $table->primary(['season', 'p1', 'p2']);
        });

        Schema::create('collusion_archive_season', function (Blueprint $table) {
            $table->string('season', 16)->primary();
            $table->unsignedInteger('pairs');
            $table->dateTime('built_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collusion_pair_archive');
        Schema::dropIfExists('collusion_archive_season');
    }
};
