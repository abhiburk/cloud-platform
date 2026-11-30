<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Contracts\Cache\Repository as Cache;
use Modules\Billing\CloudBill\CloudBillClient;

/**
 * What the billing-details form must ask and which steps follow (docs/ONBOARDING_JOURNEY.md §1), straight from
 * CloudBill: countries with their states and tax ID types, payment models, currencies and the tenant's settings.
 * Cached for an hour; nothing here is hard-coded.
 */
final readonly class BillingRequirements
{
    private const string CACHE_KEY = 'billing.requirements.v1';

    private const array SETTINGS = [
        'customers.verification_required', 'billing_accounts.postpaid_requires_approval', 'billing_accounts.postpaid_requires_payment_method',
        'billing_accounts.postpaid_default_credit_limit', 'billing_accounts.ready_minimum_balance', 'wallet.top_up_minimums',
    ];

    public function __construct(private CloudBillClient $cloudBill, private Cache $cache) {}

    /** @return array{countries: list<array<string, mixed>>, payment_models: list<string>, currencies: list<string>, default_legal_entity: bool, settings: array<string, mixed>} */
    public function get(): array
    {
        /** @var array{countries: list<array<string, mixed>>, payment_models: list<string>, currencies: list<string>, default_legal_entity: bool, settings: array<string, mixed>} */
        return $this->cache->remember(self::CACHE_KEY, 3600, function (): array {
            $options = $this->data($this->cloudBill->get('billing-setup/options'));
            $currencies = array_values(array_filter(array_map(
                static fn (mixed $c): ?string => is_array($c) && ($c['status'] ?? null) === 'active' && is_string($c['currency'] ?? null) ? $c['currency'] : null,
                $this->list($this->cloudBill->get('pricing/currencies')),
            )));
            $settings = $this->data($this->cloudBill->get('settings'))['settings'] ?? [];
            $offered = array_values(array_intersect(config()->array('cloudbill.payment_models_offered'), is_array($options['payment_models'] ?? null) ? $options['payment_models'] : []));

            return [
                'countries' => is_array($options['countries'] ?? null) ? array_values($options['countries']) : [],
                'payment_models' => $offered,
                'currencies' => $currencies,
                'default_legal_entity' => ($options['default_legal_entity'] ?? false) === true,
                'settings' => array_intersect_key(is_array($settings) ? $settings : [], array_flip(self::SETTINGS)),
            ];
        });
    }

    public function forget(): void
    {
        $this->cache->forget(self::CACHE_KEY);
    }

    public function setting(string $key): mixed
    {
        return $this->get()['settings'][$key] ?? null;
    }

    /** Does the tenant require an identity check for this customer? (`customers.verification_required`) */
    public function verificationApplies(?string $customerType, ?string $paymentModel): bool
    {
        return match ($this->setting('customers.verification_required')) {
            'all' => true,
            'postpaid' => $paymentModel === 'postpaid',
            'business' => $customerType === 'business',
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function data(array $body): array
    {
        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<mixed>
     */
    private function list(array $body): array
    {
        return is_array($body['data'] ?? null) ? array_values($body['data']) : [];
    }
}
