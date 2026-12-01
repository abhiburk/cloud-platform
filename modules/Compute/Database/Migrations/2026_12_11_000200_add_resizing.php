<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** D2: a machine moving to another size (while stopped), and volumes that grew (what CloudBill was last told). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table): void {
            $table->foreignUuid('resize_to_size_id')->nullable()->constrained('catalog_sizes');
        });
        Schema::table('volumes', function (Blueprint $table): void {
            $table->unsignedInteger('billed_size_gb')->nullable();
        });
        DB::table('volumes')->whereNotNull('billed_at')->update(['billed_size_gb' => DB::raw('size_gb')]);
    }

    public function down(): void
    {
        Schema::table('volumes', function (Blueprint $table): void {
            $table->dropColumn('billed_size_gb');
        });
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('resize_to_size_id');
        });
    }
};
