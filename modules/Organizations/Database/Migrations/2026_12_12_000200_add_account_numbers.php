<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Organizations\Application\AccountNumbers;

/**
 * Every organization's account number (docs/CUSTOMER_PLAN.md §2): shown to customers and staff, never reused.
 * Existing organizations get one now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('account_number', 20)->nullable()->unique();
        });
        foreach (DB::table('organizations')->whereNull('account_number')->orderBy('created_at')->pluck('id') as $id) {
            DB::table('organizations')->where('id', $id)->update(['account_number' => app(AccountNumbers::class)->next()]);
        }
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn('account_number');
        });
    }
};
