<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Help guides (docs/SUPPORT.md §4): articles staff write (Markdown), grouped in topics, searched from Support and
 * suggested on New ticket. A topic can point at a ticket category, so its guides are suggested for that category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_topics', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->string('ticket_category', 20)->nullable();
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        Schema::create('help_articles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('topic_id')->constrained('help_topics')->restrictOnDelete();
            $table->string('slug', 120)->unique();
            $table->string('title', 150);
            $table->string('summary', 255);
            $table->text('body');
            $table->boolean('is_published')->default(false);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
            $table->index(['topic_id', 'is_published', 'sort']);
        });
        // Topics to start with (staff rename, add or remove them in admin).
        foreach ([['virtual-machines', 'Virtual machines', 'machines'], ['networking', 'Networking', 'network'], ['storage', 'Storage & snapshots', 'storage'],
            ['billing', 'Billing & wallet', 'billing'], ['marketplace', 'Marketplace apps', null], ['account', 'Account & team', 'account']] as $i => [$slug, $name, $category]) {
            DB::table('help_topics')->insert(['id' => (string) Str::uuid7(), 'slug' => $slug, 'name' => $name, 'ticket_category' => $category, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('help_articles');
        Schema::dropIfExists('help_topics');
    }
};
