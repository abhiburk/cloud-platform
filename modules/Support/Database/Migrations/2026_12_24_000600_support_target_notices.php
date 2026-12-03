<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff are told once when a ticket's answer is due soon, and once when it is overdue (docs/SUPPORT.md §5). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->timestampTz('due_soon_noticed_at')->nullable();
            $table->timestampTz('overdue_noticed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', fn (Blueprint $table) => $table->dropColumn(['due_soon_noticed_at', 'overdue_noticed_at']));
    }
};
