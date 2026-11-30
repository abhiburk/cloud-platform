<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A pending identity check (manual review) is decided by staff: who decided and when. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kyc_checks', function (Blueprint $table): void {
            $table->foreignUuid('reviewed_by')->nullable()->constrained('staff')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kyc_checks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn('reviewed_at');
        });
    }
};
