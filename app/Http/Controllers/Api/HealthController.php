<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Infrastructure\Contracts\CloudProvider;
use Throwable;

/**
 * Readiness of what the portal depends on: the database, CloudBill (`GET /me` with our integration key) and the cloud
 * provider (it answers and offers at least one zone). Statuses
 * only, never credentials. 200 when everything is up, 503 otherwise.
 */
final readonly class HealthController
{
    public function __construct(private CloudBillClient $cloudBill, private CloudProvider $cloud) {}

    public function __invoke(): JsonResponse
    {
        $checks = ['database' => $this->database(), 'cloudbill' => $this->cloudBill(), 'infrastructure' => $this->infrastructure()];
        $ok = ! in_array(false, array_map(static fn (array $c): bool => $c['status'] === 'ok', $checks), true);

        return new JsonResponse(['object' => 'health', 'status' => $ok ? 'ok' : 'degraded', 'checks' => $checks], $ok ? 200 : 503);
    }

    /** @return array{status: string} */
    private function database(): array
    {
        try {
            DB::select('select 1');

            return ['status' => 'ok'];
        } catch (Throwable) {
            return ['status' => 'down'];
        }
    }

    /** @return array{status: string} */
    private function infrastructure(): array
    {
        try {
            return ['status' => $this->cloud->zones() === [] ? 'no_zones' : 'ok'];
        } catch (Throwable) {
            return ['status' => 'down'];
        }
    }

    /** @return array{status: string, code?: string} */
    private function cloudBill(): array
    {
        if (! $this->cloudBill->isConfigured()) {
            return ['status' => 'not_configured'];
        }
        try {
            $this->cloudBill->get('me');

            return ['status' => 'ok'];
        } catch (CloudBillException $exception) {
            return ['status' => 'down', 'code' => $exception->errorCode];
        }
    }
}
