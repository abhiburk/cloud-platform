<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Response targets (docs/SUPPORT.md §3): how soon staff answer, by the organization's support plan and the ticket's
 * priority, counted in support hours or around the clock. The clock runs from the customer's message to staff's
 * answer, so it waits while the ticket waits on the customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Support hours: one row. The time zone defaults to the application's; staff set theirs in admin.
        Schema::create('support_settings', function (Blueprint $table): void {
            $table->smallInteger('id')->primary();
            $table->string('timezone', 64);
            $table->jsonb('open_days');
            $table->string('opens_at', 5);
            $table->string('closes_at', 5);
            $table->timestampsTz();
        });
        DB::table('support_settings')->insert(['id' => 1, 'timezone' => config('app.timezone'), 'open_days' => json_encode([1, 2, 3, 4, 5, 6]),
            'opens_at' => '09:00', 'closes_at' => '18:00', 'created_at' => now(), 'updated_at' => now()]);

        // One row per support plan (a support service, catalog_extras), and one without a plan: the standard targets.
        Schema::create('support_targets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('extra_id')->nullable()->unique()->constrained('catalog_extras')->cascadeOnDelete();
            $table->integer('normal_minutes');
            $table->integer('high_minutes');
            $table->integer('urgent_minutes');
            $table->boolean('around_the_clock')->default(false);
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX support_targets_one_standard ON support_targets ((extra_id IS NULL)) WHERE extra_id IS NULL');
        DB::statement('ALTER TABLE support_targets ADD CONSTRAINT support_targets_minutes_chk CHECK (normal_minutes > 0 AND high_minutes > 0 AND urgent_minutes > 0)');
        DB::table('support_targets')->insert(['id' => (string) Str::uuid7(), 'extra_id' => null, 'normal_minutes' => 24 * 60, 'high_minutes' => 8 * 60,
            'urgent_minutes' => 4 * 60, 'around_the_clock' => false, 'created_at' => now(), 'updated_at' => now()]);

        Schema::table('support_tickets', function (Blueprint $table): void {
            // When staff should answer the customer's latest message (null: not our turn), and against which target.
            $table->timestampTz('respond_by')->nullable();
            $table->string('target_plan', 100)->nullable();
            $table->integer('target_minutes')->nullable();
            $table->boolean('target_around_the_clock')->default(false);
            $table->timestampTz('first_response_at')->nullable();
            $table->index(['status', 'respond_by']);
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropIndex(['status', 'respond_by']);
            $table->dropColumn(['respond_by', 'target_plan', 'target_minutes', 'target_around_the_clock', 'first_response_at']);
        });
        Schema::dropIfExists('support_targets');
        Schema::dropIfExists('support_settings');
    }
};
