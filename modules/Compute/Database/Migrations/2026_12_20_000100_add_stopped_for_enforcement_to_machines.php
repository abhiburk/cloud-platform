<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Machines a suspension stopped, so a resume starts exactly those again. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', fn (Blueprint $t) => $t->boolean('stopped_for_enforcement')->default(false));
    }

    public function down(): void
    {
        Schema::table('machines', fn (Blueprint $t) => $t->dropColumn('stopped_for_enforcement'));
    }
};
