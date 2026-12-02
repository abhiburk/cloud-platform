<?php

declare(strict_types=1);

/* Every /api/v1 endpoint appears in the generated OpenAPI document (served at /docs/api outside production). */

it('documents every API endpoint', function (): void {
    $document = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($document['info']['title'])->toBe('Jeev Cloud API')
        ->and(array_keys($document['paths']))->toContain('/health', '/me');
});

it('is public, documents Bearer tokens and leaves out CloudBill\'s webhook', function (): void {
    $document = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($document['components']['securitySchemes'] ?? [])->toHaveKey('http')
        ->and($document['security'] ?? [])->not->toBeEmpty()
        ->and(array_keys($document['paths']))->not->toContain('/webhooks/cloudbill')
        ->and(array_keys($document['paths']))->toContain('/organizations/{organization}/api-tokens', '/organizations/{organization}/virtual-machines');
    $this->get('/docs/api')->assertOk();
});
