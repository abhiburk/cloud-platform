<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The staff side (docs/SUPPORT.md §2): who a ticket is assigned to, which staff member wrote a message, saved replies. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->foreignUuid('assigned_to')->nullable()->constrained('staff')->nullOnDelete();
            $table->index(['status', 'assigned_to']);
        });
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
        });
        Schema::create('support_saved_replies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title', 100);
            $table->text('body');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_saved_replies');
        Schema::table('support_messages', fn (Blueprint $table) => $table->dropConstrainedForeignId('staff_id'));
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropIndex(['status', 'assigned_to']);
            $table->dropConstrainedForeignId('assigned_to');
        });
    }
};
