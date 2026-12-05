<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Notifications\Domain\ChannelDelivery;
use Modules\Notifications\Domain\ChannelTemplate;
use Modules\Notifications\Domain\NotificationChannel;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Notifications\Messages\SendChannelMessage;
use Throwable;

/**
 * SMS, WhatsApp and push (as CloudBill's channels): a message someone gets by email also goes to each active text
 * channel for which staff wrote a template for that email (in their language, else English) — SMS and WhatsApp to their
 * mobile, push to their account id. The HTTP relay posts it signed (`Platform-Signature: t=…,v1=HMAC-SHA256(t.body)`)
 * to the operator's gateway; the log adapter only records it. Every message sent is kept (channel_deliveries).
 */
final class ChannelMessages
{
    public const array TEXT_CHANNELS = ['sms', 'whatsapp', 'push'];

    /** Queues the text versions of a message the person gets by email. */
    public function forUser(User $user, PortalMessage $message): void
    {
        foreach (self::TEXT_CHANNELS as $kind) {
            $channel = NotificationChannel::for($kind);
            $to = $kind === 'push' ? $user->id : (string) $user->mobile;
            if ($channel === null || $to === '') {
                continue;
            }
            $locale = $user->preferredLocale() ?? 'en';
            $template = ChannelTemplate::query()->where('key', $message->template)->where('channel', $kind)->whereIn('locale', array_unique([$locale, 'en']))
                ->orderByRaw('locale = ? desc', [$locale])->first();
            if ($template === null) {
                continue;   // staff didn't write this message for the channel
            }
            $text = EmailTemplates::fillText($template->body, EmailTemplates::values($message->template, [...$message->vars, 'subject' => $message->title, 'body' => $message->body,
                'name' => $user->name, 'link' => rtrim((string) config('app.frontend_url'), '/').($message->link ?? '/')]));
            SendChannelMessage::dispatch($channel->id, $user->id, $message->template, $to, $text);
        }
    }

    /** Sends one text through a channel and records how it went. */
    public function deliver(NotificationChannel $channel, ?string $userId, string $key, string $to, string $text): ChannelDelivery
    {
        [$status, $error, $providerId] = ['sent', null, null];
        try {
            if ($channel->adapter === 'log') {
                Log::info("Notification channel {$channel->code} ({$channel->channel}) to {$to}: {$text}");
            } else {
                [$status, $error, $providerId] = $this->relay($channel, $key, $to, $text);
            }
        } catch (Throwable $e) {
            [$status, $error] = ['failed', mb_substr($e->getMessage(), 0, 500)];
        }

        return ChannelDelivery::query()->create(['notification_channel_id' => $channel->id, 'user_id' => $userId, 'template_key' => $key, 'channel' => $channel->channel,
            'recipient' => $to, 'body' => $text, 'status' => $status, 'error' => $error, 'provider_message_id' => $providerId, 'created_at' => now()]);
    }

    /** @return array{0: 'sent'|'failed', 1: string|null, 2: string|null} */
    private function relay(NotificationChannel $channel, string $key, string $to, string $text): array
    {
        $settings = $channel->settings();
        if (($settings['url'] ?? '') === '' || ($settings['secret'] ?? '') === '') {
            return ['failed', 'The relay channel needs url and secret settings.', null];
        }
        $id = (string) Str::uuid7();
        $body = (string) json_encode(['id' => $id, 'channel' => $channel->channel, 'to' => $to, 'body' => $text, 'template' => $key, 'sender_id' => $settings['sender_id'] ?? null],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = time();
        $response = Http::timeout((int) ($settings['timeout_seconds'] ?? 10))->withHeaders([
            'Platform-Signature' => "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $settings['secret']), 'Content-Type' => 'application/json',
        ])->withBody($body, 'application/json')->post($settings['url']);
        if ($response->successful()) {
            $provider = $response->json('id');

            return ['sent', null, is_string($provider) ? mb_substr($provider, 0, 255) : null];
        }

        return ['failed', "The relay answered HTTP {$response->status()}.", null];
    }
}
