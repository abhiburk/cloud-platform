<?php

declare(strict_types=1);

namespace Modules\Notifications\Messages;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Notifications\Application\ChannelMessages;
use Modules\Notifications\Domain\NotificationChannel;

/** Sends one SMS, WhatsApp or push message off the request (a slow gateway never slows the portal). */
final class SendChannelMessage implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(public string $channelId, public ?string $userId, public string $key, public string $to, public string $text) {}

    public function handle(ChannelMessages $messages): void
    {
        $channel = NotificationChannel::query()->find($this->channelId);
        if ($channel !== null && $channel->status === 'active') {
            $messages->deliver($channel, $this->userId, $this->key, $this->to, $this->text);
        }
    }
}
