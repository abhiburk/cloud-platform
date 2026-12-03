<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Support tickets (docs/SUPPORT.md): a conversation between an organization and staff, about one thing (a machine, an
 * invoice) or nothing in particular, with files attached to messages. Internal notes are staff-only messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE support_ticket_number_seq START 1001');
        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->bigInteger('number')->unique();
            $table->string('subject', 150);
            $table->string('category', 20);
            $table->string('priority', 10);
            // open: our turn; waiting_on_customer: theirs; resolved.
            $table->string('status', 24);
            // What it is about: a machine (by id, its name kept), or a reference typed in (an invoice number).
            $table->string('resource_type', 20)->nullable();
            $table->string('resource_id', 64)->nullable();
            $table->string('resource_label', 120)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_message_at');
            $table->string('last_message_by', 10);
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status', 'last_message_at']);
        });
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_category_chk CHECK (category IN ('machines','network','storage','billing','account','other'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_priority_chk CHECK (priority IN ('low','normal','high','urgent'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_status_chk CHECK (status IN ('open','waiting_on_customer','resolved'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_last_by_chk CHECK (last_message_by IN ('customer','staff'))");

        Schema::create('support_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('author_type', 10);
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 120);
            $table->text('body');
            // A staff note the customer never sees.
            $table->boolean('internal')->default(false);
            $table->timestampTz('created_at');
            $table->index(['ticket_id', 'created_at']);
        });
        DB::statement("ALTER TABLE support_messages ADD CONSTRAINT support_messages_author_chk CHECK (author_type IN ('customer','staff'))");
        DB::statement("ALTER TABLE support_messages ADD CONSTRAINT support_messages_internal_chk CHECK (NOT internal OR author_type = 'staff')");

        Schema::create('support_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('message_id')->constrained('support_messages')->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('name', 200);
            $table->string('mime', 100);
            $table->integer('size');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_attachments');
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_tickets');
        DB::statement('DROP SEQUENCE IF EXISTS support_ticket_number_seq');
    }
};
