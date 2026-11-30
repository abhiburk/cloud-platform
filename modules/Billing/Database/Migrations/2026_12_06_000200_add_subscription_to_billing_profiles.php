<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The CloudBill subscription that machines, IPs and volumes attach to (auto_attach_resources, ADR-0049 in CloudBill). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_profiles', function (Blueprint $table): void {
            $table->string('cloudbill_subscription_id', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('billing_profiles', function (Blueprint $table): void {
            $table->dropColumn('cloudbill_subscription_id');
        });
    }
};
