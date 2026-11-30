<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Staff;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Adds, re-activates or deactivates an admin-panel staff member. New accounts get a one-time password, printed once. */
#[Signature('platform:staff {email} {--name= : Display name for a new staff member} {--deactivate : Block this staff member from the admin panel}')]
#[Description('Add, re-activate or deactivate a staff member of the admin panel')]
final class StaffCommand extends Command
{
    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('That is not a valid email address.');

            return self::INVALID;
        }
        $staff = Staff::query()->where('email', $email)->first();

        if ($this->option('deactivate')) {
            if ($staff === null) {
                $this->error("No staff member {$email}.");

                return self::FAILURE;
            }
            $staff->forceFill(['is_active' => false])->save();
            $this->info("{$email} can no longer sign in to the admin panel.");

            return self::SUCCESS;
        }

        if ($staff !== null) {
            $staff->forceFill(['is_active' => true])->save();
            $this->info("{$email} is active.");

            return self::SUCCESS;
        }

        $password = Str::password(20);
        Staff::query()->create(['name' => (string) ($this->option('name') ?: Str::before($email, '@')), 'email' => $email, 'password' => $password, 'is_active' => true]);
        $this->info("Staff member {$email} created. Sign in at ".url('/admin').' with this one-time password and change it:');
        $this->line($password);

        return self::SUCCESS;
    }
}
