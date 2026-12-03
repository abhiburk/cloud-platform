<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The ticket number sequence belongs to its column, so it goes with the table (a fresh migrate starts it again). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER SEQUENCE support_ticket_number_seq OWNED BY support_tickets.number');
    }

    public function down(): void
    {
        DB::statement('ALTER SEQUENCE support_ticket_number_seq OWNED BY NONE');
    }
};
