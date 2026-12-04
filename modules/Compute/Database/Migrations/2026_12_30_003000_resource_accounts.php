<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cloud account that owns each machine and volume (null: the connection's own, made before per-organization
 * accounts). CloudStack only puts a machine on its account's networks and a volume on its account's machines, so what
 * is made later follows its parent's account.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['machines', 'volumes'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('provider_account', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['machines', 'volumes'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('provider_account');
            });
        }
    }
};
