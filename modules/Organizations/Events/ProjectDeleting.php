<?php

declare(strict_types=1);

namespace Modules\Organizations\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** An empty project is about to be deleted; clouds that keep a project of their own for it delete theirs. */
final class ProjectDeleting
{
    use Dispatchable;

    public function __construct(public readonly string $projectId) {}
}
