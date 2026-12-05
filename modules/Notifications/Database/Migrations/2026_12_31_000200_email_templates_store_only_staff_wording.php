<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\Application\EmailCatalog;

/**
 * Email templates keep only staff's own wording (docs/PLATFORM_SETTINGS_PLAN.md §2): empty subject or body = the
 * default, so improved defaults reach every install. Rows still holding the defaults they were created with (the
 * snapshot next to this file, or today's on a fresh install) are emptied; wording staff changed is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_templates', function (Blueprint $table): void {
            $table->string('subject', 200)->nullable()->change();
            $table->text('body')->nullable()->change();
        });
        /** @var array<string, array{0: string, 1: string}> $before */
        $before = json_decode((string) file_get_contents(__DIR__.'/data/2026_12_31_email_defaults_before.json'), true, flags: JSON_THROW_ON_ERROR);
        // A fresh install seeded today's defaults (the column was required then): those are emptied too.
        foreach (EmailCatalog::all() as $key => $e) {
            $before[$key.'#now'] = [$e['subject'], $e['body']];
        }
        foreach ($before as $key => [$subject, $body]) {
            $key = explode('#', $key)[0];
            DB::table('email_templates')->where('key', $key)->where('subject', $subject)->update(['subject' => null]);
            DB::table('email_templates')->where('key', $key)->where('body', $body)->update(['body' => null]);
        }
    }

    public function down(): void
    {
        // Not reversible: emptied rows use the defaults, which is what they held.
    }
};
