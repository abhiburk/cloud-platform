<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One SMS, WhatsApp or push message sent through a channel, and how it went.
 *
 * @property string $id
 * @property string $notification_channel_id
 * @property string|null $user_id
 * @property string $template_key
 * @property string $channel
 * @property string $recipient
 * @property string $body
 * @property 'sent'|'failed' $status
 * @property string|null $error
 * @property string|null $provider_message_id
 * @property CarbonImmutable $created_at
 */
final class ChannelDelivery extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
