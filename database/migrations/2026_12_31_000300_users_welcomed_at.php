<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** When the welcome email went out (docs/PLATFORM_SETTINGS_PLAN.md §2): once, after the first email confirmation. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('welcomed_at')->nullable();
        });
        DB::table('users')->whereNotNull('email_verified_at')->update(['welcomed_at' => DB::raw('email_verified_at')]);   // people already here aren't welcomed again
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('welcomed_at');
        });
    }
};
