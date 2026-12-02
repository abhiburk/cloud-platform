<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulator's volume snapshots (CloudStack states: Creating, BackedUp, Error, Destroyed). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('volume_id')->constrained('sim_volumes');
            $table->string('name');
            $table->string('state', 20);
            $table->unsignedInteger('size_gb');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_snapshots');
    }
};
