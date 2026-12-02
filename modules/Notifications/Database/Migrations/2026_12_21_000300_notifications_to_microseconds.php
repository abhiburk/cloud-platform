<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The inbox keeps time to the microsecond, so entries of the same second list in the order they were made (InboxNotification). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table notifications alter column created_at type timestamp(6) with time zone, alter column updated_at type timestamp(6) with time zone');
    }

    public function down(): void
    {
        DB::statement('alter table notifications alter column created_at type timestamp(0) with time zone, alter column updated_at type timestamp(0) with time zone');
    }
};
