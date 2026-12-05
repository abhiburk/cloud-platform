<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * How messages are delivered (as CloudBill's notification channels): Email is built in (Settings → Email delivery);
 * staff add SMS, WhatsApp and push channels through an HTTP relay to their gateway, or the log while trying it.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property 'email'|'sms'|'whatsapp'|'push' $channel
 * @property 'mail'|'http_relay'|'log' $adapter
 * @property string|null $settings_encrypted
 * @property bool $is_default
 * @property 'active'|'disabled' $status
 */
final class NotificationChannel extends Model
{
    use HasUuids;

    public const array CHANNELS = ['email' => 'Email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'push' => 'Push'];

    public const array ADAPTERS = ['http_relay' => 'HTTP relay (your SMS, WhatsApp or push gateway)', 'log' => 'Log (for trying it out)', 'mail' => 'Email delivery (Settings)'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /** @return array<string, string> the adapter's settings (decrypted) */
    public function settings(): array
    {
        if ($this->settings_encrypted === null) {
            return [];
        }
        $decoded = json_decode(Crypt::decryptString($this->settings_encrypted), true);

        return is_array($decoded) ? array_map(static fn (bool|float|int|string $v): string => (string) $v, array_filter($decoded, 'is_scalar')) : [];
    }

    /** @param  array<string, mixed>  $settings */
    public function storeSettings(array $settings): void
    {
        $clean = array_filter(array_map(static fn (mixed $v): string => trim(is_scalar($v) ? (string) $v : ''), $settings), static fn (string $v): bool => $v !== '');
        $this->settings_encrypted = $clean === [] ? null : Crypt::encryptString((string) json_encode($clean));
    }

    /** The channel in use for a kind of message (the default active one, else any active one). */
    public static function for(string $channel): ?self
    {
        return self::query()->where('channel', $channel)->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->first();
    }
}
