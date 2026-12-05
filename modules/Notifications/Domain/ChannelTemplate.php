<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

use Illuminate\Database\Eloquent\Model;

/**
 * Staff's text for an email sent also as SMS, WhatsApp or push, in a language (Notification templates → Channel).
 * Without one, that message isn't sent on that channel.
 *
 * @property string $key
 * @property string $channel
 * @property string $locale
 * @property string $body
 */
final class ChannelTemplate extends Model
{
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $guarded = [];
}
