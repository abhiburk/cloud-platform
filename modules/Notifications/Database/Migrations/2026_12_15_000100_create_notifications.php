<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The inbox (Laravel's notifications table: `data` holds organization_id, category, title, body, link, level),
 * per-organization notification settings on the membership, and the devices a user has signed in from (to tell a new
 * one).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->jsonb('data');
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();
        });
        // The inbox lists one organization's entries (plus the person's own, e.g. security) newest first.
        DB::statement("create index notifications_inbox on notifications (notifiable_id, (data->>'organization_id'), created_at desc)");

        Schema::table('organization_members', function (Blueprint $table): void {
            $table->jsonb('notification_preferences')->nullable();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->jsonb('sign_in_devices')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::table('organization_members', fn (Blueprint $table) => $table->dropColumn('notification_preferences'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('sign_in_devices'));
    }
};
