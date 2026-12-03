<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff roles and the admin audit log (docs/ADMIN_PLAN.md §7.3): each staff member has a role deciding which parts of
 * the admin they see (existing staff are admins); every change staff make to products, prices, regions, connections,
 * customers and staff is logged with what changed (secrets never stored).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table): void {
            $table->string('role', 20)->default('admin');
        });
        DB::statement("ALTER TABLE staff ADD CONSTRAINT staff_role_chk CHECK (role IN ('admin','operations','support','finance'))");

        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('staff_name', 100)->nullable();   // kept if the staff member is removed
            $table->string('action', 20);                    // created | updated | deleted
            $table->string('subject_type', 60);
            $table->string('subject_id', 64);
            $table->string('subject_label', 200)->nullable();
            $table->jsonb('changes')->default('{}');         // attribute => [old, new]; secrets left out
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
        DB::statement('ALTER TABLE staff DROP CONSTRAINT staff_role_chk');
        Schema::table('staff', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }
};
