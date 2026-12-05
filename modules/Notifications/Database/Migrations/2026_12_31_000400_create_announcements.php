<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Announcements (docs/PLATFORM_SETTINGS_PLAN.md §7): planned maintenance, incidents and news staff schedule for
 * customers, with the emails each person got (one per announcement and step: sending twice sends nothing twice).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 20);                       // maintenance, incident, info
            $table->string('title', 160);
            $table->text('message');                          // rich text (sanitised when shown)
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('show_from');                 // the banner shows from here until ends_at
            $table->string('audience', 20)->default('all');   // all, regions, organizations
            $table->jsonb('region_ids')->default('[]');
            $table->jsonb('organization_ids')->default('[]');
            $table->boolean('banner')->default(true);
            $table->boolean('inbox')->default(true);
            $table->boolean('email')->default(true);
            $table->unsignedSmallInteger('remind_hours')->nullable();   // a reminder email this many hours before it starts
            $table->string('status', 20)->default('draft');   // draft, published, cancelled (in progress / ended follow the times)
            $table->unsignedInteger('version')->default(1);   // raised when a published one changes: "updated" emails
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('staff')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['status', 'ends_at']);
        });
        Schema::create('announcement_deliveries', function (Blueprint $table): void {
            $table->foreignUuid('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('step', 30);                       // published, reminder, updated:N, cancelled
            $table->timestampTz('sent_at');
            $table->primary(['announcement_id', 'user_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_deliveries');
        Schema::dropIfExists('announcements');
    }
};
