<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulator's buckets (development and tests only): CloudStack's object storage, as the connector sees it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_buckets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('account')->nullable();
            $t->string('project_id')->nullable();
            $t->string('name');
            $t->string('object_store_id');
            $t->unsignedInteger('quota_gb')->nullable();
            $t->string('policy', 10)->default('private');
            $t->boolean('versioning')->default(false);
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->string('state', 20);
            $t->timestampsTz();
            $t->unique('name');   // bucket names are global in an object store
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_buckets');
    }
};
