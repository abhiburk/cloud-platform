<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the cloud was first seen without a resource (platform:cloud:reconcile): still missing an hour later, it is
 * marked gone and its billing ends. Seen again, the mark is cleared.
 */
return new class extends Migration
{
    private const array TABLES = ['machines', 'volumes', 'networks', 'vpcs'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->timestampTz('missing_since')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('missing_since');
            });
        }
    }
};
