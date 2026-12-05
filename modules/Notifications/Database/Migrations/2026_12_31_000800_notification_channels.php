<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Notification channels and templates beyond email (as CloudBill's): SMS, WhatsApp and push go through a channel staff
 * set up (an HTTP relay to their gateway, or the log while trying it), with a text template per email, channel and
 * language; each message sent is recorded. Email is the built-in channel (Settings → Email delivery).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_channels', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 60)->unique();
            $table->string('name', 120);
            $table->string('channel', 20);                    // email, sms, whatsapp, push
            $table->string('adapter', 20);                    // mail (built-in), http_relay, log
            $table->text('settings_encrypted')->nullable();   // url, secret, sender_id, timeout_seconds (never shown again)
            $table->boolean('is_default')->default(false);
            $table->string('status', 20)->default('active');  // active, disabled
            $table->timestampsTz();
        });
        DB::table('notification_channels')->insert(['id' => (string) Str::uuid7(), 'code' => 'email', 'name' => 'Email', 'channel' => 'email', 'adapter' => 'mail',
            'is_default' => true, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('channel_templates', function (Blueprint $table): void {
            $table->string('key', 80);
            $table->string('channel', 20);
            $table->string('locale', 10);
            $table->text('body');
            $table->timestampTz('updated_at');
            $table->primary(['key', 'channel', 'locale']);
            $table->foreign('key')->references('key')->on('email_templates')->cascadeOnDelete();
        });

        Schema::create('channel_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('notification_channel_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('template_key', 80);
            $table->string('channel', 20);
            $table->string('recipient', 320);
            $table->text('body');
            $table->string('status', 20);                     // sent, failed
            $table->string('error', 500)->nullable();
            $table->string('provider_message_id')->nullable();
            $table->timestampTz('created_at');
            $table->index(['notification_channel_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_deliveries');
        Schema::dropIfExists('channel_templates');
        Schema::dropIfExists('notification_channels');
    }
};
