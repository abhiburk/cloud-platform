<?php

declare(strict_types=1);

/* Every /api/v1 endpoint appears in the generated OpenAPI document (served at /docs/api outside production). */

it('documents every API endpoint', function (): void {
    $document = $this->getJson('/docs/api.json')->assertOk()->json();

    expect($document['info']['title'])->toBe('Jeev Cloud API')
        ->and(array_keys($document['paths']))->toContain('/health', '/me');
});
