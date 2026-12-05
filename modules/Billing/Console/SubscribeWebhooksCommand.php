<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\Application\BillingAlerts;
use Modules\Billing\Application\Prices;
use Modules\Billing\CloudBill\CloudBillClient;

/**
 * Keeps the portal's CloudBill webhook endpoint subscribed to every event the portal acts on (BillingAlerts::EVENTS),
 * adding any that are missing and keeping the others. Run after a deploy that handles a new event.
 */
final class SubscribeWebhooksCommand extends Command
{
    protected $signature = 'platform:cloudbill:webhooks';

    protected $description = 'Subscribe the portal\'s CloudBill webhook endpoint to every event the portal handles';

    public function handle(CloudBillClient $cloudBill): int
    {
        $url = route('api.v1.webhooks.cloudbill');
        $endpoint = null;
        foreach (is_array($list = $cloudBill->get('webhook-endpoints')['data'] ?? null) ? $list : [] as $e) {
            $endpoint = is_array($e) && ($e['url'] ?? null) === $url ? $e : $endpoint;
        }
        if (! is_array($endpoint) || ! is_string($endpoint['id'] ?? null)) {
            $this->error("CloudBill has no webhook endpoint for {$url}. Create it in CloudBill first (its secret goes in CLOUDBILL_WEBHOOK_SECRET).");

            return self::FAILURE;
        }
        $current = array_values(array_filter(is_array($endpoint['event_types'] ?? null) ? $endpoint['event_types'] : [], 'is_string'));
        $missing = array_values(array_diff([...BillingAlerts::EVENTS, ...Prices::EVENTS], $current));
        if ($missing === []) {
            $this->info('Already subscribed to every event the portal handles.');

            return self::SUCCESS;
        }
        $cloudBill->patch("webhook-endpoints/{$endpoint['id']}", ['event_types' => array_values(array_unique([...$current, ...$missing]))]);
        $this->info('Subscribed to: '.implode(', ', $missing));

        return self::SUCCESS;
    }
}
