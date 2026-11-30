<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;

/* The CloudBill client: authentication, idempotency, safe retries and CloudBill's error format. */

beforeEach(function (): void {
    Sleep::fake();
    Http::preventStrayRequests();
});

function client(?string $key = 'cbk_test_abc'): CloudBillClient
{
    return new CloudBillClient(app('Illuminate\Http\Client\Factory'), 'http://cloud-bill.test', $key, 5, 3, 5);
}

it('calls /api/v1 with the bearer key and an Idempotency-Key on writes', function (): void {
    Http::fake(['cloud-bill.test/api/v1/billing-setups' => Http::response(['data' => ['object' => 'billing_setup']], 201)]);

    expect(client()->post('billing-setups', ['customer' => ['type' => 'business']], 'setup-org-1')['data']['object'])->toBe('billing_setup');

    Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer cbk_test_abc') && $r->hasHeader('Idempotency-Key', 'setup-org-1')
        && $r->method() === 'POST' && $r['customer']['type'] === 'business');
});

it('retries safe requests on 503 and 429 and stops on success', function (): void {
    Http::fake(['cloud-bill.test/api/v1/me' => Http::sequence()->push([], 503)->push([], 429, ['Retry-After' => '1'])->push(['data' => ['object' => 'me']])]);

    expect(client()->get('me')['data']['object'])->toBe('me');
    Http::assertSentCount(3);
});

it('never retries a write without an Idempotency-Key', function (): void {
    Http::fake(['cloud-bill.test/*' => Http::response([], 503)]);

    expect(fn () => client()->post('usage-events', ['quantity' => '1']))->toThrow(CloudBillException::class);
    Http::assertSentCount(1);
});

it('maps CloudBill problem details and field errors', function (): void {
    Http::fake(['cloud-bill.test/*' => Http::response(['title' => 'Validation failed', 'code' => 'validation_failed', 'detail' => 'Some fields are invalid.',
        'errors' => [['field' => 'tax_id.value', 'code' => 'invalid', 'message' => 'GSTIN state code does not match the address.'], ['field' => 'address.city', 'code' => 'required', 'message' => 'Required.']]], 422)]);

    try {
        client()->post('billing-setups', [], 'k1');
        $this->fail('Expected a CloudBillException.');
    } catch (CloudBillException $exception) {
        expect($exception->isValidation())->toBeTrue()->and($exception->isTransient())->toBeFalse()
            ->and($exception->errorCode)->toBe('validation_failed')->and($exception->getMessage())->toBe('Some fields are invalid.')
            ->and($exception->fieldErrors)->toBe(['tax_id.value' => ['GSTIN state code does not match the address.'], 'address.city' => ['Required.']]);
    }
});

it('fails clearly when no key is configured or CloudBill is unreachable', function (): void {
    expect(fn () => client(null)->get('me'))->toThrow(fn (CloudBillException $e) => expect($e->errorCode)->toBe('not_configured'));

    Http::fake(['cloud-bill.test/*' => fn () => throw new ConnectionException('Connection refused')]);
    expect(fn () => client()->get('me'))->toThrow(fn (CloudBillException $e) => expect([$e->status, $e->errorCode, $e->isTransient()])->toBe([0, 'unreachable', true]));
    Http::assertSentCount(0);
});

it('reports CloudBill as not configured without a key', function (): void {
    config(['cloudbill.key' => null]);
    app()->forgetInstance(CloudBillClient::class);
    $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('checks.database.status', 'ok')->assertJsonPath('checks.cloudbill.status', 'not_configured');
});

it('reports health per dependency without leaking the key', function (): void {
    config(['cloudbill.key' => 'cbk_test_secret']);
    app()->forgetInstance(CloudBillClient::class);
    Http::fake(['cloud-bill.test/api/v1/me' => Http::response(['data' => ['object' => 'me']])]);
    $this->artisan('platform:simulator:seed')->assertSuccessful();
    $response = $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('checks.infrastructure.status', 'ok');
    expect($response->getContent())->not->toContain('cbk_test_secret');
});
