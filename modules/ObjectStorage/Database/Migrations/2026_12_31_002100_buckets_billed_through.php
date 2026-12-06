<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The hour a bucket's storage is billed up to (exclusive): each hour is sent once (docs/OBJECT_STORAGE.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buckets', fn (Blueprint $t) => $t->timestampTz('billed_through')->nullable());
    }

    public function down(): void
    {
        Schema::table('buckets', fn (Blueprint $t) => $t->dropColumn('billed_through'));
    }
};
