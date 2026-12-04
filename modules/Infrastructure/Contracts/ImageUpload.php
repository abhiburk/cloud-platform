<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * Where the browser sends a template or ISO file (CloudStack getUploadParamsForTemplate / ForIso): a POST of the file
 * to $url with the X-signature, X-metadata and X-expires headers, straight to the cloud's storage.
 */
final readonly class ImageUpload
{
    public function __construct(public string $id, public string $url, public string $metadata, public string $signature, public string $expires) {}
}
