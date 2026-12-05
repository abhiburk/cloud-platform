<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\BillingAlerts;
use Modules\Billing\Application\Enforcement;
use Modules\Billing\Application\Prices;
use Modules\Billing\Application\Readiness;
use Modules\Billing\Domain\CloudBillEvent;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * CloudBill webhooks (contract §7): the signature is checked over the raw body, timestamps older than the tolerance are
 * refused, each event is stored once by id (deliveries repeat) and handled at once. Unknown types are acknowledged.
 */
final readonly class CloudBillWebhookController
{
    public function __construct(private Readiness $readiness, private BillingAlerts $alerts, private Enforcement $enforcement) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->verify($request);
        $event = json_decode($request->getContent(), true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return new JsonResponse(['received' => false, 'reason' => 'not an event'], 422);
        }

        // Stored once per event id; a repeated delivery inserts nothing and is only acknowledged.
        $inserted = CloudBillEvent::query()->insertOrIgnore([
            'id' => $event['id'], 'type' => $event['type'], 'payload' => json_encode($event, JSON_THROW_ON_ERROR), 'received_at' => now(),
        ]);
        if ($inserted === 0) {
            return new JsonResponse(['received' => true, 'duplicate' => true]);
        }

        $object = $event['data']['object'] ?? null;
        if ($event['type'] === 'billing_account.readiness_changed' && is_array($object)) {
            $this->readiness->apply($object);
        }
        if (in_array($event['type'], Prices::EVENTS, true)) {
            Prices::forget(is_array($object) && is_string($object['customer_id'] ?? null) ? $object['customer_id'] : null);
        }
        if ($event['type'] === 'enforcement.action_requested' && is_array($object)) {
            $this->enforcement->receive($object);
        }
        if (is_array($object) && $event['type'] !== 'enforcement.action_requested') {   // announced when carried out
            $this->alerts->handle($event['type'], $object);
        }
        CloudBillEvent::query()->whereKey($event['id'])->update(['processed_at' => now()]);

        return new JsonResponse(['received' => true]);
    }

    private function verify(Request $request): void
    {
        $secret = config('cloudbill.webhook_secret');
        $header = (string) $request->header('CloudBill-Signature', '');
        if (! is_string($secret) || $secret === '' || ! preg_match('/(?:^|,)t=(\d+)/', $header, $t)) {
            throw new UnauthorizedHttpException('CloudBill-Signature', 'Missing or unreadable signature.');
        }
        if (abs(time() - (int) $t[1]) > config()->integer('cloudbill.webhook_tolerance_seconds')) {
            throw new UnauthorizedHttpException('CloudBill-Signature', 'Signature timestamp is too old.');
        }
        $expected = hash_hmac('sha256', $t[1].'.'.$request->getContent(), $secret);
        preg_match_all('/(?:^|,)v1=([0-9a-f]{64})/', $header, $signatures);
        foreach ($signatures[1] as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }
        throw new UnauthorizedHttpException('CloudBill-Signature', 'Signature does not match.');
    }
}
