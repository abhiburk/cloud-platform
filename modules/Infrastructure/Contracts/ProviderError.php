<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

use RuntimeException;

/** The provider refused an operation (unknown resource, wrong state, no capacity…). */
final class ProviderError extends RuntimeException {}
