<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotificationChannels\Pages;

use App\Filament\Resources\DetailRecordPage;
use App\Filament\Resources\NotificationChannels\NotificationChannelResource;
use Filament\Actions\ActionGroup;
use LogicException;
use Modules\Notifications\Domain\ChannelDelivery;
use Modules\Notifications\Domain\NotificationChannel;

/** One channel (as CloudBill's channel page): what it delivers and how, and every message sent through it. */
class ViewNotificationChannel extends DetailRecordPage
{
    protected static string $resource = NotificationChannelResource::class;

    public function getTitle(): string
    {
        return $this->channel()->name;
    }

    protected function summary(): array
    {
        $c = $this->channel();
        $sent = ChannelDelivery::query()->where('notification_channel_id', $c->id);

        return [
            'icon' => 'heroicon-o-megaphone',
            'chips' => [[NotificationChannel::CHANNELS[$c->channel], null], [$c->is_default ? 'Default' : 'Not default', $c->is_default ? 'success' : null],
                [ucfirst($c->status), $c->status === 'active' ? 'success' : null]],
            'description' => NotificationChannel::ADAPTERS[$c->adapter],
            'stats' => [[(clone $sent)->count(), 'Sent'], [(clone $sent)->where('status', 'failed')->count(), 'Failed']],
            'details' => [['Code', $c->code], ['Settings', $c->adapter === 'mail' ? 'Settings → Email delivery' : ($c->settings_encrypted === null ? 'None' : 'Stored encrypted (not shown)')]],
        ];
    }

    protected function sections(): array
    {
        return $this->channel()->adapter === 'mail' ? [] : [['scope' => 'notification_channel.deliveries', 'title' => 'Messages sent', 'icon' => 'heroicon-o-paper-airplane',
            'description' => 'Every message sent through this channel, newest first.']];
    }

    protected function getHeaderActions(): array
    {
        return [NotificationChannelResource::editAction(), ActionGroup::make(NotificationChannelResource::moreActions())->icon('heroicon-m-ellipsis-vertical')->color('gray')->tooltip('More')];
    }

    private function channel(): NotificationChannel
    {
        $record = $this->getRecord();

        return $record instanceof NotificationChannel ? $record : throw new LogicException('Not a notification channel.');
    }
}
