<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closing an organization: asked for (by whom, when), closes after a grace period, closed (members gone), and its
 * CloudBill billing account closed once any wallet balance has been refunded by staff (the final refund's result kept).
 * Deleting an account: the user row stays, anonymised, so activity keeps pointing at "a deleted user".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->timestampTz('close_requested_at')->nullable();
            $table->foreignUuid('close_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('close_after')->nullable()->index();
            $table->timestampTz('closed_at')->nullable()->index();
            $table->timestampTz('billing_closed_at')->nullable();
            $table->jsonb('final_refund')->nullable();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('close_requested_by');
            $table->dropColumn(['close_requested_at', 'close_after', 'closed_at', 'billing_closed_at', 'final_refund']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('deleted_at'));
    }
};
