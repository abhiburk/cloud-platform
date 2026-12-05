<?php

declare(strict_types=1);

namespace Modules\Site\Application;

use App\Models\AdminAuditLog;
use App\Models\Staff;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Reads and changes platform settings (docs/PLATFORM_SETTINGS_PLAN.md §1). Unchanged settings use the registry's
 * default. Secrets are stored encrypted (also in the cache) and never written to the audit log. Internal values the
 * page doesn't show (e.g. which mail settings passed a test) use keys outside the registry, via remember()/recall().
 */
final class Settings
{
    private const string CACHE = 'platform.settings';

    /** @return array<string, mixed> every registry setting: the saved value or its default */
    public function all(): array
    {
        $stored = $this->stored();
        $values = [];
        foreach (SettingsRegistry::all() as $key => $setting) {
            $values[$key] = array_key_exists($key, $stored) ? $this->decode($key, $stored[$key]) : $setting['default'];
        }

        return $values;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? throw new \InvalidArgumentException("Unknown setting {$key}.");
    }

    /** @return list<string> keys whose value differs from the default */
    public function changed(): array
    {
        $all = $this->all();

        return array_values(array_filter(array_keys($all), static fn (string $k): bool => $all[$k] != SettingsRegistry::find($k)['default']));
    }

    /**
     * Validates and saves changed settings (a value equal to its default removes the row), audited as one entry.
     *
     * @param  array<string, mixed>  $changes  key => new value
     */
    public function set(array $changes, ?Staff $staff): void
    {
        $rules = [];
        $data = [];
        foreach ($changes as $key => $value) {
            $rules[str_replace('.', '__', $key)] = SettingsRegistry::find($key)['rules'];
            $data[str_replace('.', '__', $key)] = $value;
        }
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            $messages = [];
            foreach ($validator->errors()->messages() as $field => $errors) {
                $messages[str_replace('__', '.', $field)] = $errors;
            }
            throw ValidationException::withMessages($messages);
        }

        $before = $this->all();
        DB::transaction(function () use ($changes, $staff): void {
            foreach ($changes as $key => $value) {
                if ($value == SettingsRegistry::find($key)['default']) {
                    DB::table('platform_settings')->where('key', $key)->delete();

                    continue;
                }
                $this->write($key, $this->encode($key, $value), $staff);
            }
        });
        Cache::forget(self::CACHE);
        SiteInfo::forget();   // the portal's screens read some (the captcha in use)

        if ($staff !== null) {
            $log = [];
            foreach ($changes as $key => $value) {
                $log[$key] = (SettingsRegistry::find($key)['secret'] ?? false) ? ['(hidden)', '(changed)'] : [$before[$key], $value];
            }
            AdminAuditLog::query()->create(['staff_id' => $staff->id, 'staff_name' => $staff->name, 'action' => 'updated', 'subject_type' => 'Settings',
                'subject_id' => 'platform', 'subject_label' => 'Settings', 'changes' => $log]);
        }
    }

    /** An internal value (not a registry setting), e.g. the fingerprint of mail settings that passed a test. */
    public function remember(string $key, string $value): void
    {
        $this->write($key, $value, null);
        Cache::forget(self::CACHE);
    }

    public function recall(string $key): ?string
    {
        $value = $this->stored()[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private function write(string $key, mixed $value, ?Staff $staff): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_by' => $staff?->id, 'updated_at' => now()]);
    }

    /** @return array<string, mixed> saved values as stored (secrets still encrypted) */
    private function stored(): array
    {
        try {
            /** @var array<string, mixed> */
            return Cache::rememberForever(self::CACHE, static fn (): array => DB::table('platform_settings')->pluck('value', 'key')
                ->map(static fn (mixed $v): mixed => json_decode((string) $v, true))->all());
        } catch (QueryException) {
            return [];   // before the migration ran (installing): the defaults
        }
    }

    private function encode(string $key, mixed $value): mixed
    {
        return (SettingsRegistry::find($key)['secret'] ?? false) && is_string($value) && $value !== '' ? Crypt::encryptString($value) : $value;
    }

    private function decode(string $key, mixed $value): mixed
    {
        if ((SettingsRegistry::find($key)['secret'] ?? false) && is_string($value) && $value !== '') {
            try {
                return Crypt::decryptString($value);
            } catch (\Throwable) {
                return '';   // encrypted with another key (APP_KEY changed): treated as not set
            }
        }

        return $value;
    }
}
